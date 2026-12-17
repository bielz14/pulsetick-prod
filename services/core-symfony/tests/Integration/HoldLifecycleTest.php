<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\SeatReleaseReason;
use App\Message\SalesClosed;
use App\Message\SeatReleased;
use App\Service\HoldExpirer;
use App\Service\OrderCancellation;
use App\Service\SeatReservationRecorder;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * PostgreSQL as the arbiter of seat holds: expiry, cancellation and closing
 * sales, each queuing its event in the (in-memory) outbox.
 * Remember: now() is fixed at the start of the test's outer transaction.
 */
final class HoldLifecycleTest extends DatabaseTestCase
{
    private InMemoryTransport $outbox;
    private SeatReservationRecorder $recorder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->outbox = static::getContainer()->get('messenger.transport.outbox');
        $this->recorder = static::getContainer()->get(SeatReservationRecorder::class);
    }

    public function testExpirerReleasesLapsedHoldAtItsExpiryAndExpiresTheOrder(): void
    {
        $seat = $this->seat();
        $this->recorder->record($this->reserved($seat, 'alice'));
        $this->db->executeStatement("UPDATE seats SET reserved_until = now() - interval '1 second' WHERE id = ?", [$seat]);
        $until = (string) $this->db->fetchOne('SELECT reserved_until FROM seats WHERE id = ?', [$seat]);

        $released = $this->expirer()->expireBatch($this->db);

        self::assertSame(1, $released);
        self::assertSame(['status' => 'available', 'reserved_by' => null], $this->seatRow($seat));
        self::assertSame('expired', $this->orderStatus('alice'));

        $event = $this->onlyEvent(SeatReleased::class);
        self::assertSame(SeatReleaseReason::Expired, $event->reason);
        self::assertSame($seat, $event->seatId);
        self::assertSame('alice', $event->userId);
        self::assertSame($this->concertId, $event->concertId);
        // releasedAt of an expired hold IS the hold's expiry (contract + booking-node guard).
        self::assertEquals(new \DateTimeImmutable($until), $event->releasedAt);
    }

    public function testExpirerLeavesLiveHoldsAlone(): void
    {
        $seat = $this->seat();
        $this->recorder->record($this->reserved($seat, 'alice'));

        self::assertSame(0, $this->expirer()->expireBatch($this->db));
        self::assertSame('reserved', $this->seatRow($seat)['status']);
        self::assertCount(0, $this->outbox->getSent());
    }

    public function testCancelSeatReleasesOnlyThatSeatAndKeepsTheOrderOpen(): void
    {
        [$a, $b] = [$this->seat(3000), $this->seat(2000)];
        $this->recorder->record($this->reserved($a, 'alice'));
        $this->recorder->record($this->reserved($b, 'alice'));
        $orderId = $this->orderId('alice');

        $result = $this->cancellation()->cancelSeat($orderId, $b, 'alice');

        self::assertSame(OrderCancellation::CANCELLED, $result['outcome']);
        self::assertSame([$b], $result['releasedSeatIds']);
        self::assertSame('awaiting_payment', $result['orderStatus']);
        self::assertSame(3000, (int) $this->db->fetchOne('SELECT total_cents FROM orders WHERE id = ?', [$orderId]));
        self::assertSame('reserved', $this->seatRow($a)['status']);
        self::assertSame('available', $this->seatRow($b)['status']);
        self::assertSame(SeatReleaseReason::Cancelled, $this->onlyEvent(SeatReleased::class)->reason);
    }

    public function testCancelOrderReleasesEverythingAndCancelsTheOrder(): void
    {
        [$a, $b] = [$this->seat(), $this->seat()];
        $this->recorder->record($this->reserved($a, 'alice'));
        $this->recorder->record($this->reserved($b, 'alice'));

        $result = $this->cancellation()->cancelOrder($this->orderId('alice'), 'alice');

        self::assertSame(OrderCancellation::CANCELLED, $result['outcome']);
        self::assertEqualsCanonicalizing([$a, $b], $result['releasedSeatIds']);
        self::assertSame('cancelled', $result['orderStatus']);
        self::assertCount(2, $this->outbox->getSent());
    }

    public function testCancelIsOwnerOnlyAndNotRepeatable(): void
    {
        $seat = $this->seat();
        $this->recorder->record($this->reserved($seat, 'alice'));
        $orderId = $this->orderId('alice');

        self::assertSame(OrderCancellation::NOT_FOUND, $this->cancellation()->cancelOrder($orderId, 'mallory')['outcome']);
        self::assertSame(OrderCancellation::CANCELLED, $this->cancellation()->cancelOrder($orderId, 'alice')['outcome']);
        self::assertSame(OrderCancellation::NOT_CANCELLABLE, $this->cancellation()->cancelOrder($orderId, 'alice')['outcome']);
        self::assertCount(1, $this->outbox->getSent());
    }

    public function testCloseSalesClosesStartedConcertsOnceAndAnnouncesThem(): void
    {
        $this->db->executeStatement("UPDATE events SET starts_at = now() - interval '1 minute' WHERE id = ?", [$this->concertId]);

        self::assertGreaterThanOrEqual(1, $this->expirer()->closeSales());
        self::assertSame('closed', $this->db->fetchOne('SELECT status FROM events WHERE id = ?', [$this->concertId]));

        $closed = array_values(array_filter(
            array_map(static fn ($e) => $e->getMessage(), $this->outbox->getSent()),
            fn ($m): bool => $m instanceof SalesClosed && $m->concertId === $this->concertId,
        ));
        self::assertCount(1, $closed);

        $this->outbox->reset();
        $this->expirer()->closeSales();
        self::assertSame([], array_filter(
            array_map(static fn ($e) => $e->getMessage(), $this->outbox->getSent()),
            fn ($m): bool => $m instanceof SalesClosed && $m->concertId === $this->concertId,
        ), 'announced only once');
    }

    private function expirer(): HoldExpirer
    {
        return static::getContainer()->get(HoldExpirer::class);
    }

    private function cancellation(): OrderCancellation
    {
        return static::getContainer()->get(OrderCancellation::class);
    }

    private function orderId(string $userId): string
    {
        return (string) $this->db->fetchOne(
            "SELECT id FROM orders WHERE user_id = ? AND event_id = ? AND status = 'awaiting_payment'",
            [$userId, $this->concertId],
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function onlyEvent(string $class): object
    {
        $sent = $this->outbox->getSent();
        self::assertCount(1, $sent);
        self::assertInstanceOf($class, $sent[0]->getMessage());

        return $sent[0]->getMessage();
    }
}
