<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\OrderStatus;
use App\Enum\SeatReleaseReason;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The buyer gives seats back: one seat, or the whole order. PostgreSQL decides
 * (seat rows locked, then order), and the release is announced through the
 * outbox as SeatReleased "cancelled" — booking-node then drops the Redis locks.
 * A cancel and a payment for the same seat serialise on the seat row lock, so
 * a seat is never both sold and released.
 */
class OrderCancellation
{
    public const CANCELLED = 'cancelled';
    public const NOT_FOUND = 'not_found';
    /** Order is not awaiting payment (paid, expired, cancelled) or the seat is not held in it. */
    public const NOT_CANCELLABLE = 'not_cancellable';

    public function __construct(
        private readonly Connection $db,
        private readonly HeldSeatRelease $release,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @return array{outcome: string, releasedSeatIds: list<string>, orderStatus: ?string} */
    public function cancelOrder(string $orderId, string $userId): array
    {
        return $this->cancel($orderId, $userId, null);
    }

    /** @return array{outcome: string, releasedSeatIds: list<string>, orderStatus: ?string} */
    public function cancelSeat(string $orderId, string $seatId, string $userId): array
    {
        if (!Uuid::isValid($seatId)) {
            return ['outcome' => self::NOT_CANCELLABLE, 'releasedSeatIds' => [], 'orderStatus' => null];
        }

        return $this->cancel($orderId, $userId, Uuid::fromString($seatId)->toRfc4122());
    }

    /** @return array{outcome: string, releasedSeatIds: list<string>, orderStatus: ?string} */
    private function cancel(string $orderId, string $userId, ?string $seatId): array
    {
        if (!Uuid::isValid($orderId)) {
            return ['outcome' => self::NOT_FOUND, 'releasedSeatIds' => [], 'orderStatus' => null];
        }
        $orderId = Uuid::fromString($orderId)->toRfc4122();

        return $this->db->transactional(function (Connection $db) use ($orderId, $userId, $seatId): array {
            $owner = $db->fetchOne('SELECT user_id FROM orders WHERE id = :order', ['order' => $orderId]);
            if ($owner !== $userId) {
                return ['outcome' => self::NOT_FOUND, 'releasedSeatIds' => [], 'orderStatus' => null];
            }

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
                           AND (CAST(:seat AS uuid) IS NULL OR s2.id = CAST(:seat AS uuid))
                         ORDER BY s2.id
                           FOR UPDATE OF s2
                        ) held
                  WHERE s.id = held.id
                 RETURNING s.id, s.event_id, held.reserved_by, held.reserved_until",
                ['order' => $orderId, 'user' => $userId, 'seat' => $seatId],
            );
            if ([] === $freed) {
                return ['outcome' => self::NOT_CANCELLABLE, 'releasedSeatIds' => [], 'orderStatus' => null];
            }

            $this->release->afterFree($db, $freed, SeatReleaseReason::Cancelled, OrderStatus::Cancelled, $this->clock->now());

            return [
                'outcome' => self::CANCELLED,
                'releasedSeatIds' => array_values(array_map(static fn (array $s): string => (string) $s['id'], $freed)),
                'orderStatus' => (string) $db->fetchOne('SELECT status FROM orders WHERE id = :order', ['order' => $orderId]),
            ];
        });
    }
}
