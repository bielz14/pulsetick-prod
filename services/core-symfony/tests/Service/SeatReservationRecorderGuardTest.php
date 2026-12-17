<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Enum\ReservationOutcome;
use App\Exception\SeatNotClaimableException;
use App\Exception\UnprocessableMessageException;
use App\Message\SeatReserved;
use App\Service\PendingOrderSync;
use App\Service\SeatReservationRecorder;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Contract-valid values that the schema cannot store are rejected before any
 * SQL runs (a non-UUID string would otherwise fail the uuid cast in PostgreSQL
 * and be retried as if it were a transient error).
 */
final class SeatReservationRecorderGuardTest extends TestCase
{
    private const UUID = '0193a1b2-0000-7000-8000-000000000001';

    public function testNonUuidSeatIdIsNotClaimable(): void
    {
        $this->expectException(SeatNotClaimableException::class);

        $this->recorderWithoutDb()->record($this->message(seatId: 'A-12'));
    }

    public function testNonUuidConcertIdIsNotClaimable(): void
    {
        $this->expectException(SeatNotClaimableException::class);

        $this->recorderWithoutDb()->record($this->message(concertId: 'concert-1'));
    }

    public function testUserIdWiderThanColumnIsUnprocessable(): void
    {
        $this->expectException(UnprocessableMessageException::class);
        $this->expectExceptionMessage('longer than 64');

        $this->recorderWithoutDb()->record($this->message(userId: str_repeat('ю', 65)));
    }

    public function testUserIdLimitCountsCharactersNotBytes(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('transactional')->willReturn(ReservationOutcome::Recorded);

        (new SeatReservationRecorder($db, new PendingOrderSync()))->record($this->message(userId: str_repeat('ю', 64)));
    }

    private function recorderWithoutDb(): SeatReservationRecorder
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method(self::anything());

        return new SeatReservationRecorder($db, new PendingOrderSync());
    }

    private function message(string $concertId = self::UUID, string $seatId = self::UUID, string $userId = 'user-42'): SeatReserved
    {
        return new SeatReserved(self::UUID, $concertId, $seatId, $userId, new \DateTimeImmutable('+10 minutes'));
    }
}
