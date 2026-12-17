<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\OrderStatus;
use App\Enum\SeatReleaseReason;
use App\Message\SeatReleased;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The part every PostgreSQL-side release shares (expiry, cancel, failed payment).
 * Callers free the seat rows themselves — inside their own transaction, with the
 * rows locked — and pass what they freed; this then:
 *
 *   1. cancels the seats' reserved tickets and re-derives their orders;
 *   2. queues one SeatReleased per seat in the transactional outbox, so the
 *      event exists exactly when the release committed. booking-node drops the
 *      Redis lock on it, realtime-node shows the seat as available.
 *
 * Lock order seat -> tickets -> order, as everywhere else.
 */
class HeldSeatRelease
{
    public function __construct(
        private readonly PendingOrderSync $orders,
        private readonly MessageBusInterface $bus,
    ) {
    }

    /**
     * @param list<array{id: string, event_id: string, reserved_by: string, reserved_until: string}> $freed
     *        seats this transaction just switched from reserved to available, with their former hold
     * @param \DateTimeImmutable $now release time for cancelled / payment_failed; an expired
     *        hold is released at its own expiry (the contract's meaning of releasedAt)
     */
    public function afterFree(Connection $db, array $freed, SeatReleaseReason $reason, OrderStatus $whenEmpty, \DateTimeImmutable $now): void
    {
        if ([] === $freed) {
            return;
        }

        $orderIds = $db->fetchFirstColumn(
            "UPDATE tickets SET status = 'cancelled'
              WHERE seat_id IN (:seats) AND status = 'reserved'
             RETURNING order_id",
            ['seats' => array_column($freed, 'id')],
            ['seats' => ArrayParameterType::STRING],
        );
        foreach (array_unique($orderIds) as $orderId) {
            $this->orders->refresh($db, (string) $orderId, $whenEmpty);
        }

        foreach ($freed as $seat) {
            $this->bus->dispatch(new SeatReleased(
                eventId: Uuid::v4()->toRfc4122(),
                concertId: (string) $seat['event_id'],
                seatId: (string) $seat['id'],
                userId: (string) $seat['reserved_by'],
                reason: $reason,
                releasedAt: SeatReleaseReason::Expired === $reason ? new \DateTimeImmutable((string) $seat['reserved_until']) : $now,
            ));
        }
    }
}
