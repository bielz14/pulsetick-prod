<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Last-resort safety net. Lapsed holds are ended — and announced — by
 * HoldExpirer (app:holds:expire, every 200 ms); this sweep only catches what is
 * still overdue after the grace period (expirer not running) and trims the
 * idempotency inbox and expired refresh tokens.
 *
 * Every step runs in short batches, each its own transaction, and claims rows
 * with FOR UPDATE SKIP LOCKED: it never waits for (or blocks) the consumers and
 * payments working on the same rows, and several schedulers may run at once.
 */
class ReservationJanitor
{
    /** Leave booking-node's SeatReleased time to arrive before stepping in. */
    public const GRACE_SECONDS = 300;
    /** Must exceed the longest redelivery window (retries + failure-transport replays). */
    public const PROCESSED_MESSAGES_RETENTION_DAYS = 7;
    public const BATCH_SIZE = 500;
    /** Bounds one run; leftovers are picked up by the next tick. */
    public const MAX_BATCHES_PER_STEP = 20;

    public function __construct(
        private readonly Connection $db,
        private readonly PendingOrderSync $orders,
    ) {
    }

    public function run(): JanitorReport
    {
        return new JanitorReport(
            expiredOrders: $this->expireOverdueOrders(),
            releasedSeats: $this->releaseOverdueSeats(),
            purgedProcessedMessages: $this->purgeProcessedMessages(),
            purgedRefreshTokens: $this->purgeExpiredRefreshTokens(),
        );
    }

    /** Expired refresh tokens can never be used again (idx_refresh_tokens_valid). */
    public function purgeExpiredRefreshTokens(): int
    {
        return $this->inBatches(fn (Connection $db): int => $db->executeStatement(
            'DELETE FROM refresh_tokens
              WHERE id IN (
                    SELECT id FROM refresh_tokens
                     WHERE valid < now()
                     ORDER BY valid
                     LIMIT :batch
              )',
            ['batch' => self::BATCH_SIZE],
            ['batch' => ParameterType::INTEGER],
        ));
    }

    /** awaiting_payment orders past expiry + grace: tickets cancelled, order expired. */
    public function expireOverdueOrders(): int
    {
        return $this->inBatches(fn (Connection $db): int => (int) $db->fetchOne(
            "WITH due AS (
                 SELECT id FROM orders
                  WHERE status = 'awaiting_payment'
                    AND expires_at < now() - :grace * interval '1 second'
                  ORDER BY expires_at
                  LIMIT :batch
                    FOR UPDATE SKIP LOCKED
             ), cancelled AS (
                 UPDATE tickets t SET status = 'cancelled'
                   FROM due
                  WHERE t.order_id = due.id AND t.status = 'reserved'
                 RETURNING t.id
             ), expired AS (
                 UPDATE orders o SET status = 'expired', updated_at = now()
                   FROM due
                  WHERE o.id = due.id
                 RETURNING o.id
             )
             SELECT COUNT(*) FROM expired",
            ['grace' => self::GRACE_SECONDS, 'batch' => self::BATCH_SIZE],
            ['grace' => ParameterType::INTEGER, 'batch' => ParameterType::INTEGER],
        ));
    }

    /**
     * Seats still 'reserved' past hold expiry + grace go back on sale; a
     * leftover reserved ticket is cancelled and its order re-derived.
     * Uses idx_seats_reserved_until (partial, status = 'reserved').
     */
    public function releaseOverdueSeats(): int
    {
        return $this->inBatches(function (Connection $db): int {
            $orderIds = $db->fetchFirstColumn(
                "WITH due AS (
                     SELECT id FROM seats
                      WHERE status = 'reserved'
                        AND reserved_until < now() - :grace * interval '1 second'
                      ORDER BY reserved_until
                      LIMIT :batch
                        FOR UPDATE SKIP LOCKED
                 ), freed AS (
                     UPDATE seats s
                        SET status = 'available', reserved_by = NULL, reserved_until = NULL
                       FROM due
                      WHERE s.id = due.id
                     RETURNING s.id
                 ), cancelled AS (
                     UPDATE tickets t SET status = 'cancelled'
                       FROM freed
                      WHERE t.seat_id = freed.id AND t.status = 'reserved'
                     RETURNING t.order_id
                 )
                 SELECT NULL AS order_id FROM freed
                 UNION ALL
                 SELECT order_id FROM cancelled",
                ['grace' => self::GRACE_SECONDS, 'batch' => self::BATCH_SIZE],
                ['grace' => ParameterType::INTEGER, 'batch' => ParameterType::INTEGER],
            );

            $affectedOrders = array_unique(array_filter($orderIds, static fn ($id): bool => null !== $id));
            foreach ($affectedOrders as $orderId) {
                $this->orders->refresh($db, (string) $orderId);
            }

            // One NULL row per freed seat.
            return \count($orderIds) - \count(array_filter($orderIds, static fn ($id): bool => null !== $id));
        });
    }

    /** Dedup rows older than the redelivery window are no longer needed. */
    public function purgeProcessedMessages(): int
    {
        return $this->inBatches(fn (Connection $db): int => $db->executeStatement(
            "DELETE FROM processed_messages
              WHERE message_id IN (
                    SELECT message_id FROM processed_messages
                     WHERE processed_at < now() - :days * interval '1 day'
                     ORDER BY processed_at
                     LIMIT :batch
              )",
            ['days' => self::PROCESSED_MESSAGES_RETENTION_DAYS, 'batch' => self::BATCH_SIZE],
            ['days' => ParameterType::INTEGER, 'batch' => ParameterType::INTEGER],
        ));
    }

    /** @param \Closure(Connection): int $batch rows affected by one batch */
    private function inBatches(\Closure $batch): int
    {
        $total = 0;
        for ($i = 0; $i < self::MAX_BATCHES_PER_STEP; ++$i) {
            $affected = (int) $this->db->transactional($batch);
            $total += $affected;
            if ($affected < self::BATCH_SIZE) {
                break;
            }
        }

        return $total;
    }
}
