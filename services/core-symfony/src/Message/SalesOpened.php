<?php

declare(strict_types=1);

namespace App\Message;

/**
 * SalesOpened, published by this service when a concert goes on sale
 * (App\Service\SalesOpener, console app:sales:open). Mirrors
 * docs/api-contracts/events.json:
 *
 *   eventId     uuid                unique message id (idempotency key), NOT the concert
 *   concertId   string              App\Entity\Event id
 *   soldSeatIds string[]            seats already sold in PostgreSQL (presale, comps); may be empty
 *   openedAt    iso8601 with offset
 *
 * booking-node makes those seats permanent locks (nobody can hold them) and
 * realtime-node writes them as "sold" into the hall snapshot, so the very
 * first subscriber already sees them. Re-running app:sales:open on a concert
 * that is on sale publishes it again (backfill): consumers apply it idempotently.
 */
final readonly class SalesOpened
{
    public const TYPE = 'SalesOpened';

    /**
     * @param list<string> $soldSeatIds
     */
    public function __construct(
        public string $eventId,
        public string $concertId,
        public array $soldSeatIds,
        public \DateTimeImmutable $openedAt,
    ) {
    }
}
