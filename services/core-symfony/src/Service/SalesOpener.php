<?php

declare(strict_types=1);

namespace App\Service;

use App\Message\SalesOpened;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Puts a concert on sale and announces it with SalesOpened, carrying the seats
 * PostgreSQL already counts as sold (presale, comps). Without it booking-node
 * would let buyers hold those seats and realtime-node's hall snapshot would
 * show them as free until someone tried.
 *
 *   draft    -> on_sale, SalesOpened                          OPENED
 *   on_sale  -> unchanged, SalesOpened again (backfill/resync) REANNOUNCED
 *   closed / cancelled / already announced closed / started   NOT_OPENABLE
 *
 * Status change and event are one transaction (outbox), under a row lock on
 * the event, so it cannot interleave with HoldExpirer::closeSales(). A seat
 * paid concurrently that the snapshot below misses gets its own OrderPaid —
 * "sold" is final, so the two events never contradict each other.
 */
class SalesOpener
{
    public const OPENED = 'opened';
    public const REANNOUNCED = 'reannounced';
    public const NOT_FOUND = 'not_found';
    public const NOT_OPENABLE = 'not_openable';

    public function __construct(
        private readonly Connection $db,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array{outcome: string, status: string|null, soldSeats: int}
     */
    public function open(string $concertId): array
    {
        if (!Uuid::isValid($concertId)) {
            return ['outcome' => self::NOT_FOUND, 'status' => null, 'soldSeats' => 0];
        }

        return $this->db->transactional(function (Connection $db) use ($concertId): array {
            /** @var array{status: string, closed: bool, started: bool}|false $event */
            $event = $db->fetchAssociative(
                'SELECT status, sales_closed_at IS NOT NULL AS closed, starts_at <= now() AS started
                   FROM events WHERE id = :id FOR UPDATE',
                ['id' => $concertId],
            );
            if (false === $event) {
                return ['outcome' => self::NOT_FOUND, 'status' => null, 'soldSeats' => 0];
            }

            $status = (string) $event['status'];
            if ($event['closed'] || $event['started'] || !\in_array($status, ['draft', 'on_sale'], true)) {
                return ['outcome' => self::NOT_OPENABLE, 'status' => $status, 'soldSeats' => 0];
            }

            $outcome = self::REANNOUNCED;
            if ('draft' === $status) {
                $db->executeStatement("UPDATE events SET status = 'on_sale' WHERE id = :id", ['id' => $concertId]);
                $outcome = self::OPENED;
            }

            // idx_seats_event_status (event_id, status).
            /** @var list<string> $sold */
            $sold = array_map('strval', $db->fetchFirstColumn(
                "SELECT id FROM seats WHERE event_id = :id AND status = 'sold' ORDER BY id",
                ['id' => $concertId],
            ));

            $this->bus->dispatch(new SalesOpened(
                eventId: Uuid::v4()->toRfc4122(),
                concertId: $concertId,
                soldSeatIds: $sold,
                openedAt: $this->clock->now(),
            ));

            return ['outcome' => $outcome, 'status' => 'on_sale', 'soldSeats' => \count($sold)];
        });
    }

    /**
     * Concerts selling right now (backfill of halls that went on sale before
     * SalesOpened existed, or a resync after Redis lost its data).
     *
     * @return list<string>
     */
    public function onSaleConcertIds(): array
    {
        return array_map('strval', $this->db->fetchFirstColumn(
            "SELECT id FROM events WHERE status = 'on_sale' AND sales_closed_at IS NULL AND starts_at > now() ORDER BY starts_at",
        ));
    }
}
