<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ReservationOutcome;
use App\Exception\SeatNotClaimableException;
use App\Message\SeatReserved;
use App\Service\SeatReservationRecorder;
use Symfony\Component\Uid\Uuid;

final class SeatReservationRecorderTest extends DatabaseTestCase
{
    private SeatReservationRecorder $recorder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recorder = static::getContainer()->get(SeatReservationRecorder::class);
    }

    public function testCreatesOrderAwaitingPayment(): void
    {
        $seat = $this->seat(5000);

        $outcome = $this->recorder->record($this->reserved($seat, 'alice'));

        self::assertSame(ReservationOutcome::Recorded, $outcome);

        $order = $this->db->fetchAssociative('SELECT * FROM orders WHERE user_id = ?', ['alice']);
        self::assertSame('awaiting_payment', $order['status']);
        self::assertSame(5000, (int) $order['total_cents']);
        self::assertSame('EUR', $order['currency']);

        $ticket = $this->db->fetchAssociative('SELECT * FROM tickets WHERE seat_id = ?', [$seat]);
        self::assertSame($order['id'], $ticket['order_id']);
        self::assertSame('reserved', $ticket['status']);

        self::assertSame(['status' => 'reserved', 'reserved_by' => 'alice'], $this->seatRow($seat));
    }

    public function testRedeliveryIsIdempotent(): void
    {
        $message = $this->reserved($this->seat(), 'alice');

        self::assertSame(ReservationOutcome::Recorded, $this->recorder->record($message));
        self::assertSame(ReservationOutcome::Duplicate, $this->recorder->record($message));

        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM orders WHERE event_id = ?', [$this->concertId]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM tickets t JOIN orders o ON o.id = t.order_id WHERE o.event_id = ?', [$this->concertId]));
    }

    public function testSeatsOfOneUserAccumulateInOneOrder(): void
    {
        $this->recorder->record($this->reserved($this->seat(5000), 'alice', '+10 minutes'));
        $this->recorder->record($this->reserved($this->seat(3000), 'alice', '+5 minutes'));

        $orders = $this->db->fetchAllAssociative(
            // 5-minute lock vs 10-minute lock; margin absorbs second rounding.
            "SELECT total_cents, expires_at < now() + interval '7 minutes' AS earliest FROM orders WHERE event_id = ?",
            [$this->concertId],
        );
        self::assertCount(1, $orders);
        self::assertSame(8000, (int) $orders[0]['total_cents']);
        self::assertTrue((bool) $orders[0]['earliest'], 'Order expires with its earliest seat lock');
    }

    public function testNewerHoldOfAnotherUserTakesOverBeforeTheReleaseArrives(): void
    {
        // alice cancelled in Redis and bob locked the seat; alice's SeatReleased is not processed yet.
        $seat = $this->seat();
        $this->recorder->record($this->reserved($seat, 'alice', '+5 minutes'));

        self::assertSame(ReservationOutcome::Recorded, $this->recorder->record($this->reserved($seat, 'bob', '+10 minutes')));

        self::assertSame(['status' => 'reserved', 'reserved_by' => 'bob'], $this->seatRow($seat));
        self::assertSame('expired', $this->orderStatus('alice'));
        self::assertSame('awaiting_payment', $this->orderStatus('bob'));
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM tickets WHERE seat_id = ? AND status <> 'cancelled'", [$seat]));
    }

    public function testOlderHoldOfAnotherUserIsSupersededAndAcknowledged(): void
    {
        $seat = $this->seat();
        $this->recorder->record($this->reserved($seat, 'alice', '+10 minutes'));

        $stale = $this->reserved($seat, 'bob', '+5 minutes');
        self::assertSame(ReservationOutcome::Superseded, $this->recorder->record($stale));

        self::assertSame(['status' => 'reserved', 'reserved_by' => 'alice'], $this->seatRow($seat));
        self::assertFalse($this->orderStatus('bob'));
        // Marked processed: a redelivery is a plain duplicate.
        self::assertSame(ReservationOutcome::Duplicate, $this->recorder->record($stale));
    }

    public function testSoldSeatIsRejectedAndNotMarkedProcessed(): void
    {
        $seat = $this->seat();
        $this->db->executeStatement("UPDATE seats SET status = 'sold' WHERE id = ?", [$seat]);

        $message = $this->reserved($seat, 'bob');
        try {
            $this->recorder->record($message);
            self::fail('Expected SeatNotClaimableException');
        } catch (SeatNotClaimableException) {
        }

        self::assertFalse($this->db->fetchOne('SELECT 1 FROM processed_messages WHERE message_id = ?', [$message->eventId]));
        self::assertFalse($this->orderStatus('bob'));
    }

    public function testSeatOfAnotherConcertIsRejected(): void
    {
        $seat = $this->seat();
        $message = new SeatReserved(Uuid::v7()->toRfc4122(), Uuid::v7()->toRfc4122(), $seat, 'alice', new \DateTimeImmutable('+10 minutes'));

        $this->expectException(SeatNotClaimableException::class);

        $this->recorder->record($message);
    }

    public function testExpiredLockIsTakenOverAndPreviousOrderExpires(): void
    {
        $seat = $this->seat(5000);
        $this->recorder->record($this->reserved($seat, 'alice'));
        $this->db->executeStatement("UPDATE seats SET reserved_until = now() - interval '1 minute' WHERE id = ?", [$seat]);

        self::assertSame(ReservationOutcome::Recorded, $this->recorder->record($this->reserved($seat, 'bob')));

        self::assertSame('expired', $this->orderStatus('alice'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT total_cents FROM orders WHERE user_id = ?', ['alice']));
        self::assertSame('awaiting_payment', $this->orderStatus('bob'));
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM tickets WHERE seat_id = ? AND status <> 'cancelled'", [$seat]));
    }

    public function testSameUserRelockExtendsReservation(): void
    {
        $seat = $this->seat();
        $this->recorder->record($this->reserved($seat, 'alice', '+5 minutes'));

        $outcome = $this->recorder->record($this->reserved($seat, 'alice', '+15 minutes'));

        self::assertSame(ReservationOutcome::Extended, $outcome);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM tickets WHERE seat_id = ?', [$seat]));
        self::assertTrue((bool) $this->db->fetchOne("SELECT expires_at > now() + interval '10 minutes' FROM orders WHERE user_id = 'alice'"));
    }
}
