<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Message\SalesOpened;
use App\Service\HoldExpirer;
use App\Service\SalesOpener;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/**
 * Opening sales announces the seats PostgreSQL already counts as sold, so
 * booking-node blocks them and realtime-node shows them before anyone tries.
 */
final class SalesOpenerTest extends DatabaseTestCase
{
    private InMemoryTransport $outbox;
    private SalesOpener $opener;

    protected function setUp(): void
    {
        parent::setUp();
        $this->outbox = static::getContainer()->get('messenger.transport.outbox');
        $this->opener = static::getContainer()->get(SalesOpener::class);
        $this->db->executeStatement("UPDATE events SET status = 'draft' WHERE id = ?", [$this->concertId]);
    }

    public function testOpeningDraftPutsItOnSaleAndAnnouncesOnlySoldSeats(): void
    {
        [$sold1, $sold2, $free, $held] = [$this->seat(), $this->seat(), $this->seat(), $this->seat()];
        $this->db->executeStatement("UPDATE seats SET status = 'sold' WHERE id IN (?, ?)", [$sold1, $sold2]);
        $this->db->executeStatement(
            "UPDATE seats SET status = 'reserved', reserved_by = 'u', reserved_until = now() + interval '5 minutes' WHERE id = ?",
            [$held],
        );

        $result = $this->opener->open($this->concertId);

        self::assertSame(['outcome' => SalesOpener::OPENED, 'status' => 'on_sale', 'soldSeats' => 2], $result);
        self::assertSame('on_sale', $this->db->fetchOne('SELECT status FROM events WHERE id = ?', [$this->concertId]));
        $event = $this->onlyOpened();
        self::assertTrue(Uuid::isValid($event->eventId));
        self::assertEqualsCanonicalizing([$sold1, $sold2], $event->soldSeatIds);
        self::assertNotContains($free, $event->soldSeatIds);
    }

    public function testNothingSoldStillAnnouncesWithEmptyList(): void
    {
        $this->seat();

        self::assertSame(SalesOpener::OPENED, $this->opener->open($this->concertId)['outcome']);
        self::assertSame([], $this->onlyOpened()->soldSeatIds);
    }

    public function testReRunOnSaleReannouncesWithFreshEventId(): void
    {
        $seat = $this->seat();
        $this->db->executeStatement("UPDATE seats SET status = 'sold' WHERE id = ?", [$seat]);
        $first = $this->opener->open($this->concertId);
        $firstEvent = $this->onlyOpened();
        $this->outbox->reset();

        $second = $this->opener->open($this->concertId);

        self::assertSame(SalesOpener::OPENED, $first['outcome']);
        self::assertSame(SalesOpener::REANNOUNCED, $second['outcome']);
        $event = $this->onlyOpened();
        self::assertSame([$seat], $event->soldSeatIds);
        self::assertNotSame($firstEvent->eventId, $event->eventId);
        self::assertContains($this->concertId, $this->opener->onSaleConcertIds());
    }

    public function testClosedCancelledStartedOrUnknownConcertsAreNotOpened(): void
    {
        foreach (['closed', 'cancelled'] as $status) {
            $this->db->executeStatement('UPDATE events SET status = ? WHERE id = ?', [$status, $this->concertId]);
            self::assertSame(SalesOpener::NOT_OPENABLE, $this->opener->open($this->concertId)['outcome'], $status);
        }

        $this->db->executeStatement("UPDATE events SET status = 'draft', starts_at = now() - interval '1 minute' WHERE id = ?", [$this->concertId]);
        self::assertSame(SalesOpener::NOT_OPENABLE, $this->opener->open($this->concertId)['outcome'], 'started');

        self::assertSame(SalesOpener::NOT_FOUND, $this->opener->open(Uuid::v7()->toRfc4122())['outcome']);
        self::assertSame(SalesOpener::NOT_FOUND, $this->opener->open('not-a-uuid')['outcome']);
        self::assertCount(0, $this->outbox->getSent());
        self::assertSame('draft', $this->db->fetchOne('SELECT status FROM events WHERE id = ?', [$this->concertId]));
    }

    public function testSalesAlreadyAnnouncedClosedAreNotReopened(): void
    {
        $this->db->executeStatement("UPDATE events SET status = 'cancelled' WHERE id = ?", [$this->concertId]);
        static::getContainer()->get(HoldExpirer::class)->closeSales();
        $this->db->executeStatement("UPDATE events SET status = 'on_sale' WHERE id = ?", [$this->concertId]);
        $this->outbox->reset();

        self::assertSame(SalesOpener::NOT_OPENABLE, $this->opener->open($this->concertId)['outcome']);
        self::assertNotContains($this->concertId, $this->opener->onSaleConcertIds());
        self::assertCount(0, $this->outbox->getSent());
    }

    private function onlyOpened(): SalesOpened
    {
        $opened = array_values(array_filter(
            array_map(static fn ($e) => $e->getMessage(), $this->outbox->getSent()),
            fn ($m): bool => $m instanceof SalesOpened && $m->concertId === $this->concertId,
        ));
        self::assertCount(1, $opened);

        return $opened[0];
    }
}
