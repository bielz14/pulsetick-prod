<?php

declare(strict_types=1);

namespace App\Payment;

use App\Enum\OrderStatus;
use App\Enum\SeatReleaseReason;
use App\Message\OrderPaid;
use App\Payment\Model\WebhookNotification;
use App\Service\HeldSeatRelease;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Applies the PSP's final word on a payment — the one place where an order is
 * paid. One transaction, atomic SQL, lock order payment -> seats -> order
 * (seats before order, like SeatReservationRecorder and HoldExpirer):
 *
 * succeeded:
 *   - the order is still awaiting payment, its holds are live (expires_at > now(),
 *     each seat reserved by the buyer with reserved_until > now()) and the amount
 *     matches -> order paid, tickets issued, seats sold, OrderPaid in the outbox;
 *   - otherwise (expired / cancelled meanwhile, amount changed) -> refund_pending;
 *     RefundProcessor returns the money right after the commit.
 *   HoldExpirer skips locked seats, so the hold cannot lapse while this runs:
 *   exactly one of "paid" and "expired" wins, no time margin needed.
 *
 * failed:
 *   - the attempt becomes failed and the order's seats go back on sale
 *     (SeatReleased "payment_failed"), the order becomes cancelled.
 *
 * Idempotent: only a pending attempt is ever settled; PSP retries of the same
 * webhook find it final and change nothing.
 */
class PaymentSettlement
{
    public const PAID = 'paid';
    public const REFUND_REQUIRED = 'refund_required';
    public const FAILED = 'failed';
    public const ALREADY_SETTLED = 'already_settled';
    /** No payment with this provider id (yet): the PSP should retry later. */
    public const UNKNOWN_PAYMENT = 'unknown_payment';

    public function __construct(
        private readonly Connection $db,
        private readonly HeldSeatRelease $release,
        private readonly RefundProcessor $refunds,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function apply(string $provider, WebhookNotification $notification): string
    {
        [$outcome, $paymentId] = $this->db->transactional(function (Connection $db) use ($provider, $notification): array {
            $payment = $db->fetchAssociative(
                'SELECT * FROM payments WHERE provider = :provider AND provider_payment_id = :pid FOR UPDATE',
                ['provider' => $provider, 'pid' => $notification->providerPaymentId],
            );
            if (false === $payment) {
                return [self::UNKNOWN_PAYMENT, null];
            }
            if ('pending' !== $payment['status']) {
                return [self::ALREADY_SETTLED, (string) $payment['id']];
            }

            return [
                $notification->succeeded ? $this->succeed($db, $payment, $notification) : $this->fail($db, $payment, $notification),
                (string) $payment['id'],
            ];
        });

        $this->logger->info('Payment webhook applied.', ['provider' => $provider, 'providerPaymentId' => $notification->providerPaymentId, 'outcome' => $outcome]);

        if (self::REFUND_REQUIRED === $outcome && null !== $paymentId) {
            // Outside the transaction: a PSP call must never hold row locks.
            $this->refunds->refund($paymentId);
        }

        return $outcome;
    }

    /** @param array<string, mixed> $payment locked pending payments row */
    private function succeed(Connection $db, array $payment, WebhookNotification $notification): string
    {
        $orderId = (string) $payment['order_id'];
        $userId = (string) $payment['user_id'];

        if ($notification->amountCents !== (int) $payment['amount_cents'] || $notification->currency !== $payment['currency']) {
            return $this->refundRequired($db, $payment, 'captured amount differs from the requested amount');
        }

        // Seats first (same order as recorder / expirer), sorted to keep concurrent payers deadlock-free.
        $seats = $db->fetchAllAssociative(
            "SELECT s.id, s.status, s.reserved_by, s.reserved_until > now() AS live
               FROM seats s
               JOIN tickets t ON t.seat_id = s.id
              WHERE t.order_id = :order AND t.status = 'reserved'
              ORDER BY s.id
                FOR UPDATE OF s",
            ['order' => $orderId],
        );
        $order = $db->fetchAssociative(
            'SELECT event_id, status, user_id, total_cents, currency, expires_at > now() AS live
               FROM orders WHERE id = :order FOR UPDATE',
            ['order' => $orderId],
        );

        $reason = match (true) {
            false === $order || $order['user_id'] !== $userId => 'order not found',
            'awaiting_payment' !== $order['status'] => sprintf('order is %s', $order['status']),
            !$order['live'] => 'seat holds ended before the money arrived',
            (int) $order['total_cents'] !== (int) $payment['amount_cents'] || $order['currency'] !== $payment['currency'] => 'order total changed after the payment was started',
            [] === $seats => 'order has no reserved seats',
            default => null,
        };
        foreach ($seats as $seat) {
            if (null === $reason && ('reserved' !== $seat['status'] || $seat['reserved_by'] !== $userId || !$seat['live'])) {
                $reason = 'a seat is no longer held by the buyer';
            }
        }
        if (null !== $reason) {
            return $this->refundRequired($db, $payment, $reason);
        }

        $db->executeStatement(
            "UPDATE orders
                SET status = 'paid', paid_at = now(), payment_idempotency_key = :payment, updated_at = now()
              WHERE id = :order",
            ['order' => $orderId, 'payment' => $payment['id']],
        );
        $seatIds = $db->fetchFirstColumn(
            "UPDATE tickets
                SET status = 'issued', code = upper(replace(gen_random_uuid()::text, '-', '')), issued_at = now()
              WHERE order_id = :order AND status = 'reserved'
             RETURNING seat_id",
            ['order' => $orderId],
        );
        $db->executeStatement(
            "UPDATE seats s
                SET status = 'sold', reserved_until = NULL
               FROM tickets t
              WHERE t.order_id = :order AND t.status = 'issued' AND s.id = t.seat_id",
            ['order' => $orderId],
        );
        $db->executeStatement(
            "UPDATE payments SET status = 'succeeded', updated_at = now() WHERE id = :id",
            ['id' => $payment['id']],
        );

        $this->bus->dispatch(new OrderPaid(
            eventId: Uuid::v4()->toRfc4122(),
            orderId: $orderId,
            concertId: (string) $order['event_id'],
            seatIds: array_values(array_map('strval', $seatIds)),
            userId: $userId,
        ));

        return self::PAID;
    }

    /** @param array<string, mixed> $payment locked pending payments row */
    private function fail(Connection $db, array $payment, WebhookNotification $notification): string
    {
        $db->executeStatement(
            "UPDATE payments SET status = 'failed', failure_reason = :reason, updated_at = now() WHERE id = :id",
            ['id' => $payment['id'], 'reason' => mb_substr($notification->failureReason ?? 'declined by the payment provider', 0, 255)],
        );

        // Release the order's held seats (only while it still awaits payment).
        $freed = $db->fetchAllAssociative(
            "UPDATE seats s
                SET status = 'available', reserved_by = NULL, reserved_until = NULL
               FROM (
                    SELECT s2.id, s2.reserved_by, s2.reserved_until
                      FROM seats s2
                      JOIN tickets t ON t.seat_id = s2.id
                      JOIN orders o ON o.id = t.order_id
                     WHERE t.order_id = :order AND t.status = 'reserved'
                       AND o.status = 'awaiting_payment'
                       AND s2.status = 'reserved' AND s2.reserved_by = :user
                     ORDER BY s2.id
                       FOR UPDATE OF s2
                    ) held
              WHERE s.id = held.id
             RETURNING s.id, s.event_id, held.reserved_by, held.reserved_until",
            ['order' => $payment['order_id'], 'user' => $payment['user_id']],
        );
        $this->release->afterFree($db, $freed, SeatReleaseReason::PaymentFailed, OrderStatus::Cancelled, $this->clock->now());

        return self::FAILED;
    }

    /** @param array<string, mixed> $payment */
    private function refundRequired(Connection $db, array $payment, string $reason): string
    {
        $this->logger->warning('Captured payment cannot pay its order; refunding.', ['paymentId' => $payment['id'], 'reason' => $reason]);
        $db->executeStatement(
            "UPDATE payments SET status = 'refund_pending', failure_reason = :reason, updated_at = now() WHERE id = :id",
            ['id' => $payment['id'], 'reason' => $reason],
        );

        return self::REFUND_REQUIRED;
    }
}
