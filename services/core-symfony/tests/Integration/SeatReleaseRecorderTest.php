<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ReleaseOutcome;
use App\Enum\SeatReleaseReason;
use App\Message\SeatReleased;
use App\Service\SeatReleaseRecorder;
use App\Service\SeatReservationRecorder;
use Symfony\Component\Uid\Uuid;

final class SeatReleaseRecorderTest extends DatabaseTestCase
{
    private SeatReleaseRecorder $releases;
    private SeatReservationRecorder $reservations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->releases = static::getContainer()->get(SeatReleaseRecorder::class);
        $this->reservations = static::getContainer()->get(SeatReservationRecorder::class);
    }

    public function testCancelFreesSeatAndCancelsEmptiedOrder(): void
    {
        $seat = $this->seat();
        $this->reservations->record($this->reserved($seat, 'alice'));

        $outcome = $this->releases->record($this->released($seat, 'alice', SeatReleaseReason::Cancelled, 'now'));

        self::assertSame(ReleaseOutcome::Released, $outcome);
        self::assertSame(['status' => 'available', 'reserved_by' => null], $this->seatRow($seat));
        self::assertSame('cancelled', $this->db->fetchOne('SELECT status FROM tickets WHERE seat_id = ?', [$seat]));
        self::assertSame('cancelled', $this->orderStatus('alice'));
    }

    public function testExpiryFreesSeatAndExpiresEmptiedOrder(): void
    {
        $seat = $this->seat();
        $reservation = $this->reserved($seat, 'alice', '+10 minutes');
        $this->reservations->record($reservation);

        // booking-node sends the hold's own expiry as releasedAt.
        $outcome = $this->releases->record($this->released($seat, 'alice', SeatReleaseReason::Expired, $reservation->expiresAt));

        self::assertSame(ReleaseOutcome::Released, $outcome);
        self::assertSame('available', $this->seatRow($seat)['status']);
        self::assertSame('expired', $this->orderStatus('alice'));
    }

    public function testReleasingOneSeatKeepsTheRestOfTheOrder(): void
    {
        $kept = $this->seat(3000);
        $dropped = $this->seat(5000);
        $this->reservations->record($this->reserved($kept, 'alice'));
        $this->reservations->record($this->reserved($dropped, 'alice'));

        $this->releases->record($this->released($dropped, 'alice', SeatReleaseReason::Cancelled, 'now'));

        $order = $this->db->fetchAssociative('SELECT status, total_cents FROM orders WHERE user_id = ?', ['alice']);
        self::assertSame('awaiting_payment', $order['status']);
        self::assertSame(3000, (int) $order['total_cents']);
    }

    public function testRedeliveryIsIdempotent(): void
    {
        $seat = $this->seat();
        $this->reservations->record($this->reserved($seat, 'alice'));
        $release = $this->released($seat, 'alice', SeatReleaseReason::Cancelled, 'now');

        self::assertSame(ReleaseOutcome::Released, $this->releases->record($release));
        self::assertSame(ReleaseOutcome::Duplicate, $this->releases->record($release));
    }

    public function testCancelDoesNotFreeALaterReHoldOfTheSameUser(): void
    {
        // alice cancelled at T, then locked the seat again: the new hold ends after T + TTL (600 s).
        $seat = $this->seat();
        $this->reservations->record($this->reserved($seat, 'alice', '+11 minutes'));

        $outcome = $this->releases->record($this->released($seat, 'alice', SeatReleaseReason::Cancelled, 'now'));

        self::assertSame(ReleaseOutcome::Ignored, $outcome);
        self::assertSame(['status' => 'reserved', 'reserved_by' => 'alice'], $this->seatRow($seat));
        self::assertSame('awaiting_payment', $this->orderStatus('alice'));
    }

    public function testExpiryOfAnOldHoldDoesNotFreeTheCurrentOne(): void
    {
        $seat = $this->seat();
        $this->reservations->record($this->reserved($seat, 'alice', '+10 minutes'));

        $outcome = $this->releases->record($this->released($seat, 'alice', SeatReleaseReason::Expired, '-1 minute'));

        self::assertSame(ReleaseOutcome::Ignored, $outcome);
        self::assertSame('reserved', $this->seatRow($seat)['status']);
    }

    public function testReleaseOfPreviousHolderDoesNotTouchNewHolder(): void
    {
        $seat = $this->seat();
        $this->reservations->record($this->reserved($seat, 'alice', '+5 minutes'));
        $this->reservations->record($this->reserved($seat, 'bob', '+10 minutes'));

        $outcome = $this->releases->record($this->released($seat, 'alice', SeatReleaseReason::Cancelled, 'now'));

        self::assertSame(ReleaseOutcome::Ignored, $outcome);
        self::assertSame(['status' => 'reserved', 'reserved_by' => 'bob'], $this->seatRow($seat));
        self::assertSame('awaiting_payment', $this->orderStatus('bob'));
    }

    public function testSoldSeatIsNeverReleased(): void
    {
        $seat = $this->seat();
        $this->reservations->record($this->reserved($seat, 'alice'));
        $this->db->executeStatement("UPDATE seats SET status = 'sold' WHERE id = ?", [$seat]);

        $outcome = $this->releases->record($this->released($seat, 'alice', SeatReleaseReason::PaymentFailed, 'now'));

        self::assertSame(ReleaseOutcome::Ignored, $outcome);
        self::assertSame('sold', $this->seatRow($seat)['status']);
    }

    private function released(string $seatId, string $userId, SeatReleaseReason $reason, \DateTimeImmutable|string $releasedAt): SeatReleased
    {
        return new SeatReleased(
            Uuid::v4()->toRfc4122(),
            $this->concertId,
            $seatId,
            $userId,
            $reason,
            $releasedAt instanceof \DateTimeImmutable ? $releasedAt : new \DateTimeImmutable($releasedAt),
        );
    }
}
