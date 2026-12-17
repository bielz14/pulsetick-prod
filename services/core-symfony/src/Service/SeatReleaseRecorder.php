<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\OrderStatus;
use App\Enum\ReleaseOutcome;
use App\Enum\SeatReleaseReason;
use App\Message\SeatReleased;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * Applies a SeatReleased event in one transaction, atomic SQL only:
 *
 *   1. Dedup by eventId (processed_messages).
 *   2. Free the seat — only if PostgreSQL still shows THE hold the event is
 *      about: held by that user, with an expiry that this release can explain.
 *        expired   -> releasedAt IS the hold's expiry, so reserved_until <= releasedAt.
 *        cancelled / payment_failed -> the hold was alive at releasedAt and began
 *                     before it, so reserved_until <= releasedAt + lock TTL.
 *      A hold the same user took again afterwards ends later than that bound
 *      and survives. One second of slack covers TIMESTAMP(0) rounding.
 *   3. Cancel the seat's reserved ticket and re-derive its order.
 *
 * Lock order seat -> tickets -> order, the same as SeatReservationRecorder.
 */
class SeatReleaseRecorder
{
    private const ROUNDING_SLACK_SECONDS = 1;

    public function __construct(
        private readonly Connection $db,
        private readonly PendingOrderSync $orders,
        /** Must equal booking-node SEAT_LOCK_TTL_SEC (Redis hold TTL). */
        #[Autowire('%env(int:SEAT_LOCK_TTL_SEC)%')]
        private readonly int $seatLockTtlSec,
    ) {
    }

    public function record(SeatReleased $message): ReleaseOutcome
    {
        // Not a seat of this service, or a userId that can never be a holder here.
        if (!Uuid::isValid($message->concertId) || !Uuid::isValid($message->seatId)
            || mb_strlen($message->userId) > SeatReservationRecorder::MAX_USER_ID_LENGTH) {
            return ReleaseOutcome::Ignored;
        }

        $seatId = Uuid::fromString($message->seatId)->toRfc4122();
        $concertId = Uuid::fromString($message->concertId)->toRfc4122();

        $boundSeconds = self::ROUNDING_SLACK_SECONDS
            + (SeatReleaseReason::Expired === $message->reason ? 0 : $this->seatLockTtlSec);
        $holdEndsNoLaterThan = $message->releasedAt
            ->modify(sprintf('+%d seconds', $boundSeconds))
            ->format('Y-m-d H:i:s.uP');

        return $this->db->transactional(function (Connection $db) use ($message, $seatId, $concertId, $holdEndsNoLaterThan): ReleaseOutcome {
            $firstDelivery = $db->executeStatement(
                'INSERT INTO processed_messages (message_id, message_type, processed_at)
                 VALUES (:id, :type, now())
                 ON CONFLICT (message_id) DO NOTHING',
                ['id' => $message->eventId, 'type' => SeatReleased::TYPE],
            );
            if (0 === $firstDelivery) {
                return ReleaseOutcome::Duplicate;
            }

            $released = $db->fetchOne(
                "UPDATE seats
                    SET status = 'available', reserved_by = NULL, reserved_until = NULL
                  WHERE id = :seat
                    AND event_id = :event
                    AND status = 'reserved'
                    AND reserved_by = :user
                    AND reserved_until <= CAST(:bound AS timestamptz)
                 RETURNING id",
                [
                    'seat' => $seatId,
                    'event' => $concertId,
                    'user' => $message->userId,
                    'bound' => $holdEndsNoLaterThan,
                ],
            );
            if (false === $released) {
                return ReleaseOutcome::Ignored;
            }

            $orderIds = $db->fetchFirstColumn(
                "UPDATE tickets SET status = 'cancelled'
                  WHERE seat_id = :seat AND status = 'reserved'
                 RETURNING order_id",
                ['seat' => $seatId],
            );

            $whenEmpty = SeatReleaseReason::Expired === $message->reason ? OrderStatus::Expired : OrderStatus::Cancelled;
            foreach (array_unique($orderIds) as $orderId) {
                $this->orders->refresh($db, (string) $orderId, $whenEmpty);
            }

            return ReleaseOutcome::Released;
        });
    }
}
