<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\OrderStatus;
use Doctrine\DBAL\Connection;

/**
 * Re-derives an awaiting_payment order from its reserved tickets after any of
 * them changed (reservation, release, takeover, sweep). Atomic SQL only.
 *
 * Callers run it inside their own transaction after they have locked the seat
 * rows they touched, so the lock order stays seat -> tickets -> order.
 */
class PendingOrderSync
{
    /**
     * 1. Cancels reserved tickets whose seat is no longer held by the buyer
     *    (taken over, released, or the hold lapsed).
     * 2. Recomputes total and expiry (earliest seat hold) from what is left.
     * 3. An order left without tickets becomes $whenEmpty.
     *
     * Seats rows are only read here, never locked.
     */
    public function refresh(Connection $db, string $orderId, OrderStatus $whenEmpty = OrderStatus::Expired): void
    {
        $db->executeStatement(
            "UPDATE tickets t
                SET status = 'cancelled'
               FROM orders o, seats s
              WHERE t.order_id = :order
                AND t.status = 'reserved'
                AND o.id = t.order_id
                AND o.status = 'awaiting_payment'
                AND s.id = t.seat_id
                AND (s.status <> 'reserved' OR s.reserved_until <= now() OR s.reserved_by IS DISTINCT FROM o.user_id)",
            ['order' => $orderId],
        );

        $db->executeStatement(
            "UPDATE orders o
                SET total_cents = COALESCE(agg.total, 0),
                    expires_at  = COALESCE(agg.min_expires_at, o.expires_at),
                    status      = CASE WHEN agg.cnt = 0 THEN :when_empty ELSE o.status END,
                    updated_at  = now()
               FROM (
                    SELECT COUNT(*) AS cnt, SUM(t.price_cents) AS total, MIN(s.reserved_until) AS min_expires_at
                      FROM tickets t
                      JOIN seats s ON s.id = t.seat_id
                     WHERE t.order_id = :order AND t.status = 'reserved'
                    ) agg
              WHERE o.id = :order
                AND o.status = 'awaiting_payment'",
            ['order' => $orderId, 'when_empty' => $whenEmpty->value],
        );
    }
}
