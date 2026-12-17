<?php

declare(strict_types=1);

namespace App\Message;

use App\Enum\SeatReleaseReason;

/**
 * SeatReleased, published by booking-node when a seat hold ends without a sale.
 * Mirrors docs/api-contracts/events.json field-for-field:
 *
 *   eventId    uuid                 unique message id (idempotency key), NOT the concert
 *   concertId  string               App\Entity\Event id
 *   seatId     string               App\Entity\Seat id
 *   userId     string               user who held the seat
 *   reason     expired | cancelled | payment_failed
 *   releasedAt iso8601 with offset
 */
final readonly class SeatReleased
{
    public const TYPE = 'SeatReleased';

    public function __construct(
        /** uuid, canonical lowercase RFC 4122 form */
        public string $eventId,
        public string $concertId,
        public string $seatId,
        public string $userId,
        public SeatReleaseReason $reason,
        public \DateTimeImmutable $releasedAt,
    ) {
    }
}
