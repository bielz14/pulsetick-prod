<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\OrderStatus;
use App\Enum\SeatReleaseReason;
use App\Message\SalesClosed;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * PostgreSQL is the single arbiter of a seat hold's end. This service ends
 * lapsed holds right at their expiry (run in a tight loop by app:holds:expire),
 * and a payment settles only while the hold is live — both decide on the same
 * locked seat row, so "paid" and "expired" can never both win.
 *
 * booking-node keeps its Redis lock for the hold TTL + a grace period and drops
 * it when SeatReleased arrives, so the seat is never free in Redis while
 * PostgreSQL still counts it as held.
 *
 * Batches are separate transactions and claim rows with FOR UPDATE SKIP LOCKED:
 * several expirers may run, and a payment holding a seat row is never waited for
 * (its seats are simply skipped this tick and re-checked on the next).
 */
class HoldExpirer
{
    public const BATCH_SIZE = 500;
    public const MAX_BATCHES = 20;

    public function __construct(
        private readonly Connection $db,
        private readonly HeldSeatRelease $release,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
    ) {
    }

    /** Releases every hold whose expiry has passed. Returns the number of seats released. */
    public function expireDue(): int
    {
        $total = 0;
        for ($i = 0; $i < self::MAX_BATCHES; ++$i) {
            $released = $this->db->transactional(fn (Connection $db): int => $this->expireBatch($db));
            $total += $released;
            if ($released < self::BATCH_SIZE) {
                break;
            }
        }

        return $total;
    }

    public function expireBatch(Connection $db): int
    {
        /** @var list<array{id: string, event_id: string, reserved_by: string, reserved_until: string}> $freed */
        $freed = $db->fetchAllAssociative(
            "UPDATE seats s
                SET status = 'available', reserved_by = NULL, reserved_until = NULL
               FROM (
                    SELECT id, reserved_by, reserved_until
                      FROM seats
                     WHERE status = 'reserved' AND reserved_until <= now()
                     ORDER BY reserved_until
                     LIMIT :batch
                       FOR UPDATE SKIP LOCKED
                    ) due
              WHERE s.id = due.id
             RETURNING s.id, s.event_id, due.reserved_by, due.reserved_until",
            ['batch' => self::BATCH_SIZE],
            ['batch' => ParameterType::INTEGER],
        );

        $this->release->afterFree($db, $freed, SeatReleaseReason::Expired, OrderStatus::Expired, $this->clock->now());

        return \count($freed);
    }

    /**
     * Concerts that stopped selling — started, closed or cancelled — and were not
     * announced yet: on_sale ones past their start become closed; each gets
     * SalesClosed (outbox, same transaction as the marker). Returns how many.
     */
    public function closeSales(): int
    {
        return $this->db->transactional(function (Connection $db): int {
            $closed = $db->fetchAllAssociative(
                "UPDATE events e
                    SET status = CASE WHEN e.status = 'on_sale' THEN 'closed' ELSE e.status END,
                        sales_closed_at = now()
                   FROM (
                        SELECT id FROM events
                         WHERE sales_closed_at IS NULL
                           AND (status IN ('closed', 'cancelled') OR (status = 'on_sale' AND starts_at <= now()))
                         LIMIT 100
                           FOR UPDATE SKIP LOCKED
                        ) due
                  WHERE e.id = due.id
                 RETURNING e.id, e.sales_closed_at",
            );

            foreach ($closed as $event) {
                $this->bus->dispatch(new SalesClosed(
                    eventId: Uuid::v4()->toRfc4122(),
                    concertId: (string) $event['id'],
                    closedAt: new \DateTimeImmutable((string) $event['sales_closed_at']),
                ));
            }

            return \count($closed);
        });
    }
}
