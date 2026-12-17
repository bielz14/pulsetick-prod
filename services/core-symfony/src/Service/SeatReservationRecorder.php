<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ReservationOutcome;
use App\Exception\SeatNotClaimableException;
use App\Exception\UnprocessableMessageException;
use App\Message\SeatReserved;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Persists a SeatReserved event in one transaction using atomic SQL only
 * (no ORM hydration, no read-then-write on seats):
 *
 *   1. Dedup: INSERT into processed_messages ON CONFLICT DO NOTHING.
 *   2. Claim the seat with a guarded UPDATE. Redis (booking-node) is the lock
 *      authority, so the newer hold wins: the seat is taken when it is free,
 *      already held by the same user, or held by someone whose hold ends no
 *      later than this one (it was locked in Redis before, so it has been
 *      released there even if that SeatReleased is not processed yet).
 *      The row lock serialises all handlers of a seat.
 *   3. Upsert the user's single awaiting_payment order for the event.
 *   4. Cancel a stale active ticket left on the seat by another order.
 *   5. Insert the ticket, then re-derive the orders (PendingOrderSync).
 *
 * Lock order is seat -> own order -> previous owner's order. A deadlock is
 * possible only when two users swap seats at the same instant; PostgreSQL
 * aborts one transaction and Messenger retries it (DBAL's DeadlockException
 * is a RetryableException).
 */
class SeatReservationRecorder
{
    /** Width of seats.reserved_by / orders.user_id. */
    public const MAX_USER_ID_LENGTH = 64;

    public function __construct(
        private readonly Connection $db,
        private readonly PendingOrderSync $orders,
    ) {
    }

    /**
     * @throws SeatNotClaimableException     seat cannot be held (sold, unknown)
     * @throws UnprocessableMessageException contract-valid values this schema cannot store
     */
    public function record(SeatReserved $message): ReservationOutcome
    {
        // The contract types concertId / seatId as plain strings; this service
        // keys events and seats by UUID, so any other string names no seat.
        if (!Uuid::isValid($message->concertId) || !Uuid::isValid($message->seatId)) {
            throw SeatNotClaimableException::forSeat($message->seatId, $message->concertId, $message->userId);
        }
        if (mb_strlen($message->userId) > self::MAX_USER_ID_LENGTH) {
            throw UnprocessableMessageException::userIdTooLong(SeatReserved::TYPE, $message->eventId, self::MAX_USER_ID_LENGTH);
        }

        $seatId = Uuid::fromString($message->seatId)->toRfc4122();
        $concertId = Uuid::fromString($message->concertId)->toRfc4122();

        return $this->db->transactional(function (Connection $db) use ($message, $seatId, $concertId): ReservationOutcome {
            // Full precision; columns are TIMESTAMP(0), so comparisons cast to (0) on both sides.
            $expiresAt = $message->expiresAt->format('Y-m-d H:i:s.uP');

            $firstDelivery = $db->executeStatement(
                'INSERT INTO processed_messages (message_id, message_type, processed_at)
                 VALUES (:id, :type, now())
                 ON CONFLICT (message_id) DO NOTHING',
                ['id' => $message->eventId, 'type' => SeatReserved::TYPE],
            );
            if (0 === $firstDelivery) {
                return ReservationOutcome::Duplicate;
            }

            $priceCents = $db->fetchOne(
                "UPDATE seats
                    SET status = 'reserved', reserved_by = :user, reserved_until = :expires_at
                  WHERE id = :seat
                    AND event_id = :event
                    AND (
                          status = 'available'
                       OR (status = 'reserved' AND (
                                reserved_by = :user
                             OR reserved_until <= CAST(:expires_at AS timestamp(0) with time zone)
                          ))
                    )
                 RETURNING price_cents",
                [
                    'user' => $message->userId,
                    'expires_at' => $expiresAt,
                    'seat' => $seatId,
                    'event' => $concertId,
                ],
            );
            if (false === $priceCents) {
                return $this->rejectClaim($db, $message, $seatId, $concertId);
            }

            $orderId = (string) $db->fetchOne(
                "INSERT INTO orders (id, event_id, user_id, status, total_cents, currency, expires_at, created_at, updated_at)
                 SELECT CAST(:id AS uuid), e.id, CAST(:user AS varchar), 'awaiting_payment', 0, e.currency, CAST(:expires_at AS timestamptz), now(), now()
                   FROM events e
                  WHERE e.id = :event
                 ON CONFLICT (user_id, event_id) WHERE status = 'awaiting_payment'
                 DO UPDATE SET updated_at = now()
                 RETURNING id",
                [
                    'id' => Uuid::v7()->toRfc4122(),
                    'user' => $message->userId,
                    'expires_at' => $expiresAt,
                    'event' => $concertId,
                ],
            );

            // Seat row is locked by the UPDATE above, so this read is stable.
            $activeTicket = $db->fetchAssociative(
                "SELECT id, order_id FROM tickets WHERE seat_id = :seat AND status = 'reserved'",
                ['seat' => $seatId],
            );

            if (false !== $activeTicket && $activeTicket['order_id'] === $orderId) {
                // Same user re-locked a seat already in their basket.
                $this->orders->refresh($db, $orderId);

                return ReservationOutcome::Extended;
            }

            if (false !== $activeTicket) {
                // Previous holder lost the seat in Redis; release their ticket.
                $db->executeStatement(
                    "UPDATE tickets SET status = 'cancelled' WHERE id = :id",
                    ['id' => $activeTicket['id']],
                );
                $this->orders->refresh($db, (string) $activeTicket['order_id']);
            }

            $db->executeStatement(
                "INSERT INTO tickets (id, order_id, seat_id, price_cents, status, created_at)
                 VALUES (:id, :order, :seat, :price, 'reserved', now())",
                [
                    'id' => Uuid::v7()->toRfc4122(),
                    'order' => $orderId,
                    'seat' => $seatId,
                    'price' => (int) $priceCents,
                ],
            );

            $this->orders->refresh($db, $orderId);

            return ReservationOutcome::Recorded;
        });
    }

    /**
     * The guarded UPDATE matched nothing: tell a stale message (a newer hold
     * exists) from a real conflict (unknown or sold seat).
     */
    private function rejectClaim(Connection $db, SeatReserved $message, string $seatId, string $concertId): ReservationOutcome
    {
        $status = $db->fetchOne(
            'SELECT status FROM seats WHERE id = :seat AND event_id = :event',
            ['seat' => $seatId, 'event' => $concertId],
        );

        if ('reserved' === $status) {
            // Held by someone else until later than this hold: this event is older.
            // Returning (not throwing) keeps the processed_messages row: acked once.
            return ReservationOutcome::Superseded;
        }

        // Unknown seat or sold seat: Redis and PostgreSQL disagree. Throwing rolls
        // back the processed_messages row; the message goes to the failure transport.
        throw SeatNotClaimableException::forSeat($message->seatId, $message->concertId, $message->userId);
    }
}
