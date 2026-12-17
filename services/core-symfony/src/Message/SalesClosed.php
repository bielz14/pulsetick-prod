<?php

declare(strict_types=1);

namespace App\Message;

/**
 * SalesClosed, published by this service when a concert stops selling: it
 * started, or it was closed / cancelled. Mirrors docs/api-contracts/events.json:
 *
 *   eventId   uuid               unique message id (idempotency key), NOT the concert
 *   concertId string             App\Entity\Event id
 *   closedAt  iso8601 with offset
 *
 * booking-node drops every Redis key of the concert (locks, sold markers,
 * waiting room) and refuses new reservations for it.
 */
final readonly class SalesClosed
{
    public const TYPE = 'SalesClosed';

    public function __construct(
        public string $eventId,
        public string $concertId,
        public \DateTimeImmutable $closedAt,
    ) {
    }
}
