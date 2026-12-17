<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Enum\ReservationOutcome;
use App\Exception\SeatNotClaimableException;
use App\Exception\UnprocessableMessageException;
use App\Message\SeatReserved;
use App\MessageHandler\SeatReservedHandler;
use App\Service\SeatReservationRecorder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

final class SeatReservedHandlerTest extends TestCase
{
    private const NOW = '2026-11-18T12:00:00Z';

    private SeatReservationRecorder&MockObject $recorder;
    private EntityManagerInterface&MockObject $entityManager;
    private SeatReservedHandler $handler;

    protected function setUp(): void
    {
        $this->recorder = $this->createMock(SeatReservationRecorder::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->handler = new SeatReservedHandler(
            $this->recorder,
            $this->entityManager,
            new MockClock(self::NOW),
            new NullLogger(),
        );
    }

    public function testRecordsLiveReservation(): void
    {
        $message = $this->message('+10 minutes');

        $this->recorder->expects(self::once())->method('record')->with($message)->willReturn(ReservationOutcome::Recorded);
        $this->entityManager->expects(self::once())->method('clear');

        ($this->handler)($message);
    }

    public function testDuplicateIsAcknowledgedSilently(): void
    {
        $this->recorder->method('record')->willReturn(ReservationOutcome::Duplicate);
        $this->entityManager->expects(self::once())->method('clear');

        ($this->handler)($this->message('+10 minutes'));
    }

    public function testSkipsAlreadyExpiredLock(): void
    {
        $this->recorder->expects(self::never())->method('record');
        $this->entityManager->expects(self::once())->method('clear');

        ($this->handler)($this->message('-1 second'));
    }

    public function testSeatConflictIsUnrecoverable(): void
    {
        $this->recorder->method('record')->willThrowException(SeatNotClaimableException::forSeat('s', 'c', 'u'));
        $this->entityManager->expects(self::once())->method('clear');

        $this->expectException(UnrecoverableMessageHandlingException::class);

        ($this->handler)($this->message('+10 minutes'));
    }

    public function testUnstorableContractValueIsUnrecoverable(): void
    {
        $this->recorder->method('record')->willThrowException(UnprocessableMessageException::userIdTooLong(SeatReserved::TYPE, 'e', 64));
        $this->entityManager->expects(self::once())->method('clear');

        $this->expectException(UnrecoverableMessageHandlingException::class);

        ($this->handler)($this->message('+10 minutes'));
    }

    public function testTransientErrorsBubbleUpForRetry(): void
    {
        $this->recorder->method('record')->willThrowException(new \RuntimeException('connection lost'));
        $this->entityManager->expects(self::once())->method('clear');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('connection lost');

        ($this->handler)($this->message('+10 minutes'));
    }

    private function message(string $expiresIn): SeatReserved
    {
        return new SeatReserved(
            '0193a1b2-0000-7000-8000-000000000001',
            '0193a1b2-0000-7000-8000-000000000002',
            '0193a1b2-0000-7000-8000-000000000003',
            'user-42',
            (new \DateTimeImmutable(self::NOW))->modify($expiresIn),
        );
    }
}
