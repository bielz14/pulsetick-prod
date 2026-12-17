<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Event;
use App\Entity\Seat;
use App\Enum\EventStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Static hall plan of an event for GET /api/events/{id}/hall
 * (frontend/src/types/seat.ts: HallLayout / HallSeat).
 *
 * The plan does not change during a sale, while every buyer loads it at the
 * same moment the sale opens. So it is built once per CACHE_TTL_SECONDS and
 * served as a ready JSON string: two plain SELECTs with scalar results
 * (getArrayResult(), no entity hydration of thousands of seats), and Symfony
 * Cache lets concurrent misses wait for one computation instead of all hitting
 * PostgreSQL. Live seat statuses are NOT here — they come from realtime-node.
 */
class HallLayoutProvider
{
    /**
     * Space around the outermost seat centres. Seats are drawn as circles of
     * radius 6 around (x, y) (frontend HallMap/Seat.tsx) and the viewBox starts
     * at 0 0, so this must exceed that radius; the rest is visual margin.
     */
    public const PADDING = 20;

    public const CACHE_TTL_SECONDS = 300;
    /** Unknown ids are remembered briefly so they cannot be used to hammer the DB. */
    public const MISSING_CACHE_TTL_SECONDS = 5;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CacheInterface $cache,
    ) {
    }

    /** @return array{json: string, etag: string}|null null when the event does not exist or is a draft */
    public function get(string $concertId): ?array
    {
        $id = Uuid::fromString($concertId);

        return $this->cache->get('hall_layout.'.$id->toRfc4122(), function (ItemInterface $item) use ($id): ?array {
            $layout = $this->build($id);
            $item->expiresAfter(null === $layout ? self::MISSING_CACHE_TTL_SECONDS : self::CACHE_TTL_SECONDS);

            if (null === $layout) {
                return null;
            }

            $json = json_encode($layout, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

            return ['json' => $json, 'etag' => hash('xxh128', $json)];
        });
    }

    /**
     * @return array{concertId: string, currency: string, width: int, height: int, seats: list<array{id: string, section: string, row: string, number: int, priceCents: int, x: int, y: int}>}|null
     */
    public function build(Uuid $concertId): ?array
    {
        // A draft is not published yet: its plan and prices must not leak through
        // this public, publicly cacheable endpoint. It is reported exactly like an
        // unknown id (404), so the endpoint does not reveal that the draft exists.
        // Publishing becomes visible within MISSING_CACHE_TTL_SECONDS.
        $event = $this->em->createQuery(
            'SELECT e.currency FROM '.Event::class.' e WHERE e.id = :id AND e.status <> :draft',
        )
            ->setParameter('id', $concertId, UuidType::NAME)
            ->setParameter('draft', EventStatus::Draft->value)
            ->getOneOrNullResult();

        if (null === $event) {
            return null;
        }

        // Ordered by uniq_seats_event_position (event_id, section, row_label, number): index scan, no sort.
        $rows = $this->em->createQuery(
            'SELECT s.id, s.section, s.row, s.number, s.priceCents, s.x, s.y
               FROM '.Seat::class.' s
              WHERE s.event = :event
              ORDER BY s.section ASC, s.row ASC, s.number ASC',
        )->setParameter('event', $concertId, UuidType::NAME)->getArrayResult();

        $seats = [];
        $maxX = 0;
        $maxY = 0;
        foreach ($rows as $row) {
            $seats[] = [
                'id' => $row['id'] instanceof Uuid ? $row['id']->toRfc4122() : (string) $row['id'],
                'section' => (string) $row['section'],
                'row' => (string) $row['row'],
                'number' => (int) $row['number'],
                'priceCents' => (int) $row['priceCents'],
                'x' => (int) $row['x'],
                'y' => (int) $row['y'],
            ];
            $maxX = max($maxX, (int) $row['x']);
            $maxY = max($maxY, (int) $row['y']);
        }

        return [
            'concertId' => $concertId->toRfc4122(),
            'currency' => (string) $event['currency'],
            'width' => $maxX + self::PADDING,
            'height' => $maxY + self::PADDING,
            'seats' => $seats,
        ];
    }
}
