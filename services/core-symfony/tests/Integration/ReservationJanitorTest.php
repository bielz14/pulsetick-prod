<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\ReservationJanitor;
use App\Service\SeatReservationRecorder;
use Symfony\Component\Uid\Uuid;

final class ReservationJanitorTest extends DatabaseTestCase
{
    private ReservationJanitor $janitor;
    private SeatReservationRecorder $reservations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->janitor = static::getContainer()->get(ReservationJanitor::class);
        $this->reservations = static::getContainer()->get(SeatReservationRecorder::class);
    }

    public function testUnannouncedHoldPastGraceIsSweptAway(): void
    {
        $seat = $this->seat();
        $this->reservations->record($this->reserved($seat, 'alice'));
        $this->backdateHold($seat, '10 minutes');

        $report = $this->janitor->run();

        self::assertGreaterThanOrEqual(1, $report->expiredOrders);
        self::assertGreaterThanOrEqual(1, $report->releasedSeats);
        self::assertSame(['status' => 'available', 'reserved_by' => null], $this->seatRow($seat));
        self::assertSame('cancelled', $this->db->fetchOne('SELECT status FROM tickets WHERE seat_id = ?', [$seat]));
        self::assertSame('expired', $this->orderStatus('alice'));
    }

    public function testHoldWithinGraceIsLeftForSeatReleased(): void
    {
        $seat = $this->seat();
        $this->reservations->record($this->reserved($seat, 'alice'));
        $this->backdateHold($seat, '1 minute');

        $this->janitor->run();

        self::assertSame(['status' => 'reserved', 'reserved_by' => 'alice'], $this->seatRow($seat));
        self::assertSame('awaiting_payment', $this->orderStatus('alice'));
    }

    public function testOverdueSeatWithoutOrderIsReleased(): void
    {
        $seat = $this->seat();
        $this->db->executeStatement(
            "UPDATE seats SET status = 'reserved', reserved_by = 'ghost', reserved_until = now() - interval '1 hour' WHERE id = ?",
            [$seat],
        );

        $this->janitor->releaseOverdueSeats();

        self::assertSame('available', $this->seatRow($seat)['status']);
    }

    public function testOldIdempotencyRecordsArePurged(): void
    {
        $old = Uuid::v4()->toRfc4122();
        $recent = Uuid::v4()->toRfc4122();
        $this->db->executeStatement(
            "INSERT INTO processed_messages (message_id, message_type, processed_at) VALUES
                (:old, 'SeatReserved', now() - interval '8 days'),
                (:recent, 'SeatReserved', now() - interval '1 day')",
            ['old' => $old, 'recent' => $recent],
        );

        self::assertGreaterThanOrEqual(1, $this->janitor->purgeProcessedMessages());

        self::assertFalse($this->db->fetchOne('SELECT 1 FROM processed_messages WHERE message_id = ?', [$old]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT 1 FROM processed_messages WHERE message_id = ?', [$recent]));
    }

    private function backdateHold(string $seatId, string $ago): void
    {
        $this->db->executeStatement(
            "UPDATE seats SET reserved_until = now() - CAST(:ago AS interval) WHERE id = :seat",
            ['ago' => $ago, 'seat' => $seatId],
        );
        $this->db->executeStatement(
            "UPDATE orders o SET expires_at = now() - CAST(:ago AS interval)
               FROM tickets t WHERE t.order_id = o.id AND t.seat_id = :seat",
            ['ago' => $ago, 'seat' => $seatId],
        );
    }
}
