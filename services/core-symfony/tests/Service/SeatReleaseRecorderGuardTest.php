<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Enum\ReleaseOutcome;
use App\Enum\SeatReleaseReason;
use App\Message\SeatReleased;
use App\Service\PendingOrderSync;
use App\Service\SeatReleaseRecorder;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Releases that cannot concern a seat of this service are ignored without SQL. */
final class SeatReleaseRecorderGuardTest extends TestCase
{
    private const UUID = '0193a1b2-0000-7000-8000-000000000001';

    /** @return iterable<string, array{string, string, string}> */
    public static function foreignReleases(): iterable
    {
        yield 'non-uuid seat' => [self::UUID, 'A-12', 'user-42'];
        yield 'non-uuid concert' => ['concert-1', self::UUID, 'user-42'];
        yield 'user id wider than column' => [self::UUID, self::UUID, str_repeat('u', 65)];
    }

    #[DataProvider('foreignReleases')]
    public function testIgnoredWithoutTouchingTheDatabase(string $concertId, string $seatId, string $userId): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method(self::anything());

        $outcome = (new SeatReleaseRecorder($db, new PendingOrderSync(), 600))->record(new SeatReleased(
            self::UUID, $concertId, $seatId, $userId, SeatReleaseReason::Expired, new \DateTimeImmutable(),
        ));

        self::assertSame(ReleaseOutcome::Ignored, $outcome);
    }
}
