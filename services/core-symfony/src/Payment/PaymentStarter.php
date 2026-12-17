<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\Model\PaymentProviderException;
use App\Payment\Model\PaymentView;
use App\Payment\Model\ProviderPaymentRequest;
use App\Payment\Model\StartPaymentResult;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * POST /api/orders/{id}/payments: opens a payment attempt at the active PSP.
 *
 * No seat or order row is locked here — the attempt only records the amount the
 * buyer is asked for. Whether the order can still be paid is decided once, by
 * PaymentSettlement, when the PSP reports the money (PostgreSQL is the arbiter).
 * There is no "time left" margin: the PSP is told to accept money only until
 * the holds end, and money that arrives too late is refunded automatically.
 *
 * Idempotency: (user, Idempotency-Key) is unique; and at most one pending
 * attempt per order exists (partial unique index), so a double click never
 * opens two charges.
 */
class PaymentStarter
{
    public function __construct(
        private readonly Connection $db,
        private readonly PaymentProviders $providers,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function start(string $orderId, string $userId, string $idempotencyKey): StartPaymentResult
    {
        if (!Uuid::isValid($orderId)) {
            return StartPaymentResult::of(StartPaymentResult::NOT_FOUND);
        }
        $orderId = Uuid::fromString($orderId)->toRfc4122();

        $byKey = $this->db->fetchAssociative(
            'SELECT * FROM payments WHERE user_id = :user AND idempotency_key = :key',
            ['user' => $userId, 'key' => $idempotencyKey],
        );
        if (false !== $byKey) {
            return $byKey['order_id'] === $orderId
                ? StartPaymentResult::of(StartPaymentResult::EXISTING, PaymentView::fromRow($byKey))
                : StartPaymentResult::of(StartPaymentResult::KEY_REUSED);
        }

        $order = $this->db->fetchAssociative(
            "SELECT id, total_cents, currency, expires_at, status, expires_at > now() AS live
               FROM orders WHERE id = :order AND user_id = :user",
            ['order' => $orderId, 'user' => $userId],
        );
        if (false === $order) {
            return StartPaymentResult::of(StartPaymentResult::NOT_FOUND);
        }
        if ('awaiting_payment' !== $order['status'] || !$order['live'] || (int) $order['total_cents'] <= 0) {
            return StartPaymentResult::of(StartPaymentResult::NOT_PAYABLE);
        }

        $provider = $this->providers->active();
        $paymentId = Uuid::v7()->toRfc4122();
        $inserted = $this->db->executeStatement(
            "INSERT INTO payments (id, order_id, user_id, idempotency_key, provider, amount_cents, currency, status, created_at, updated_at)
             VALUES (:id, :order, :user, :key, :provider, :amount, :currency, 'pending', now(), now())
             ON CONFLICT DO NOTHING",
            [
                'id' => $paymentId,
                'order' => $orderId,
                'user' => $userId,
                'key' => $idempotencyKey,
                'provider' => $provider->name(),
                'amount' => (int) $order['total_cents'],
                'currency' => (string) $order['currency'],
            ],
        );
        if (0 === $inserted) {
            // Lost a race: same key (concurrent retry) or another open attempt for this order.
            return $this->existing($orderId, $userId, $idempotencyKey);
        }

        try {
            $created = $provider->createPayment(new ProviderPaymentRequest(
                paymentId: $paymentId,
                orderId: $orderId,
                amountCents: (int) $order['total_cents'],
                currency: (string) $order['currency'],
                description: 'PulseTick order '.$orderId,
                payBefore: new \DateTimeImmutable((string) $order['expires_at']),
            ));
        } catch (PaymentProviderException $e) {
            $this->logger->error('PSP refused to create a payment.', ['paymentId' => $paymentId, 'exception' => $e]);
            $this->db->executeStatement(
                "UPDATE payments SET status = 'failed', failure_reason = :reason, updated_at = now()
                  WHERE id = :id AND status = 'pending'",
                ['id' => $paymentId, 'reason' => mb_substr('provider: '.$e->getMessage(), 0, 255)],
            );

            return StartPaymentResult::of(StartPaymentResult::PROVIDER_ERROR);
        }

        $row = $this->db->fetchAssociative(
            'UPDATE payments SET provider_payment_id = :pid, confirmation_url = :url, updated_at = now()
              WHERE id = :id
             RETURNING *',
            ['id' => $paymentId, 'pid' => $created->providerPaymentId, 'url' => $created->confirmationUrl],
        );

        return StartPaymentResult::of(StartPaymentResult::CREATED, PaymentView::fromRow($row));
    }

    private function existing(string $orderId, string $userId, string $idempotencyKey): StartPaymentResult
    {
        $row = $this->db->fetchAssociative(
            "SELECT * FROM payments
              WHERE (user_id = :user AND idempotency_key = :key)
                 OR (order_id = :order AND status = 'pending')
              ORDER BY (idempotency_key = :key) DESC
              LIMIT 1",
            ['user' => $userId, 'key' => $idempotencyKey, 'order' => $orderId],
        );
        if (false === $row) {
            // The conflicting row vanished meanwhile (failed + new attempt allowed): let the client retry.
            return StartPaymentResult::of(StartPaymentResult::NOT_PAYABLE);
        }
        if ($row['order_id'] !== $orderId) {
            return StartPaymentResult::of(StartPaymentResult::KEY_REUSED);
        }

        return StartPaymentResult::of(StartPaymentResult::EXISTING, PaymentView::fromRow($row));
    }
}
