<?php

declare(strict_types=1);

namespace App\Message;

/**
 * SeatReserved, published by booking-node after a successful Redis seat lock.
 * Mirrors docs/api-contracts/events.json field-for-field:
 *
 *   eventId   uuid     unique message id (idempotency key), NOT the concert
 *   concertId string   App\Entity\Event id
 *   seatId    string   App\Entity\Seat id
 *   userId    string
 *   expiresAt iso8601 with offset
 */
final readonly class SeatReserved
{
    public const TYPE = 'SeatReserved';

    public function __construct(
        /** uuid, canonical lowercase RFC 4122 form */
        public string $eventId,
        public string $concertId,
        public string $seatId,
        public string $userId,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
