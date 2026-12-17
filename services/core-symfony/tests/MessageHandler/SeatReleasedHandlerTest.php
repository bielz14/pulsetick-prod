<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Enum\ReleaseOutcome;
use App\Enum\SeatReleaseReason;
use App\Message\SeatReleased;
use App\MessageHandler\SeatReleasedHandler;
use App\Service\SeatReleaseRecorder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SeatReleasedHandlerTest extends TestCase
{
    public function testRecordsReleaseAndClearsEntityManager(): void
    {
        $message = $this->message();
        $recorder = $this->createMock(SeatReleaseRecorder::class);
        $recorder->expects(self::once())->method('record')->with($message)->willReturn(ReleaseOutcome::Released);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('clear');

        (new SeatReleasedHandler($recorder, $em, new NullLogger()))($message);
    }

    public function testTransientErrorsBubbleUpForRetryAndStillClear(): void
    {
        $recorder = $this->createMock(SeatReleaseRecorder::class);
        $recorder->method('record')->willThrowException(new \RuntimeException('deadlock'));
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('clear');

        $this->expectExceptionMessage('deadlock');

        (new SeatReleasedHandler($recorder, $em, new NullLogger()))($this->message());
    }

    private function message(): SeatReleased
    {
        return new SeatReleased(
            '0193a1b2-0000-7000-8000-000000000009',
            '0193a1b2-0000-7000-8000-000000000002',
            '0193a1b2-0000-7000-8000-000000000003',
            'user-42',
            SeatReleaseReason::Cancelled,
            new \DateTimeImmutable('2026-11-18T12:05:00Z'),
        );
    }
}
