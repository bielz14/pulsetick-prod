<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use App\Enum\SeatReleaseReason;
use App\Message\SeatReleased;
use App\Message\SeatReserved;
use App\Messenger\SeatEventJsonSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

final class SeatEventJsonSerializerTest extends TestCase
{
    private const RESERVED = [
        'eventId' => '0193A1B2-0000-7000-8000-000000000001',
        'concertId' => '0193a1b2-0000-7000-8000-000000000002',
        'seatId' => '0193a1b2-0000-7000-8000-000000000003',
        'userId' => 'user-42',
        'expiresAt' => '2026-11-18T12:10:00.000Z',
    ];

    private const RELEASED = [
        'eventId' => '0193a1b2-0000-7000-8000-000000000009',
        'concertId' => '0193a1b2-0000-7000-8000-000000000002',
        'seatId' => '0193a1b2-0000-7000-8000-000000000003',
        'userId' => 'user-42',
        'reason' => 'cancelled',
        'releasedAt' => '2026-11-18T12:05:00.000Z',
    ];

    private SeatEventJsonSerializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new SeatEventJsonSerializer();
    }

    public function testDecodesSeatReserved(): void
    {
        $envelope = $this->decode(self::RESERVED);
        $message = $envelope->getMessage();

        self::assertInstanceOf(SeatReserved::class, $message);
        self::assertSame('0193a1b2-0000-7000-8000-000000000001', $message->eventId, 'UUID is canonicalised to lowercase');
        self::assertSame(self::RESERVED['concertId'], $message->concertId);
        self::assertSame(self::RESERVED['seatId'], $message->seatId);
        self::assertSame('user-42', $message->userId);
        self::assertEquals(new \DateTimeImmutable('2026-11-18T12:10:00Z'), $message->expiresAt);
        self::assertNull($envelope->last(RedeliveryStamp::class));
    }

    public function testDecodesSeatReleased(): void
    {
        $message = $this->decode(self::RELEASED)->getMessage();

        self::assertInstanceOf(SeatReleased::class, $message);
        self::assertSame(self::RELEASED['eventId'], $message->eventId);
        self::assertSame(SeatReleaseReason::Cancelled, $message->reason);
        self::assertEquals(new \DateTimeImmutable('2026-11-18T12:05:00Z'), $message->releasedAt);
    }

    /** @return iterable<string, array{string}> */
    public static function releaseReasons(): iterable
    {
        yield 'expired' => ['expired'];
        yield 'cancelled' => ['cancelled'];
        yield 'payment_failed' => ['payment_failed'];
    }

    #[DataProvider('releaseReasons')]
    public function testAcceptsEveryContractReason(string $reason): void
    {
        $message = $this->decode(['reason' => $reason] + self::RELEASED)->getMessage();

        self::assertInstanceOf(SeatReleased::class, $message);
        self::assertSame($reason, $message->reason->value);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function bothEvents(): iterable
    {
        yield 'SeatReserved' => [self::RESERVED];
        yield 'SeatReleased' => [self::RELEASED];
    }

    #[DataProvider('bothEvents')]
    public function testRoundTripPreservesMessageAndRetryCount(array $body): void
    {
        $original = $this->decode($body);
        $encoded = $this->serializer->encode($original->with(new RedeliveryStamp(2)));

        $decoded = $this->serializer->decode($encoded);

        self::assertEquals($original->getMessage(), $decoded->getMessage());
        self::assertSame(2, $decoded->last(RedeliveryStamp::class)?->getRetryCount());
        self::assertSame('application/json', $encoded['headers']['Content-Type']);
    }

    public function testContractStringFieldsAreNotNarrowed(): void
    {
        // concertId / seatId / userId are "string" in events.json: no UUID or length rule here.
        $message = $this->decode(['concertId' => 'concert-1', 'seatId' => 'A-12', 'userId' => str_repeat('u', 200)] + self::RESERVED)->getMessage();

        self::assertSame('concert-1', $message->concertId);
        self::assertSame('A-12', $message->seatId);
        self::assertSame(str_repeat('u', 200), $message->userId);
    }

    /** @return iterable<string, array{string, string}> */
    public static function iso8601WithOffsetVariants(): iterable
    {
        yield 'JS toISOString' => ['2026-11-18T12:10:00.000Z', '2026-11-18T12:10:00+00:00'];
        yield 'no fraction' => ['2026-11-18T12:10:00Z', '2026-11-18T12:10:00+00:00'];
        yield 'nanoseconds' => ['2026-11-18T12:10:00.123456789Z', '2026-11-18T12:10:00+00:00'];
        yield 'offset hh:mm' => ['2026-11-18T15:10:00+03:00', '2026-11-18T12:10:00+00:00'];
        yield 'offset hhmm' => ['2026-11-18T15:10:00+0300', '2026-11-18T12:10:00+00:00'];
        yield 'offset hh' => ['2026-11-18T15:10:00+03', '2026-11-18T12:10:00+00:00'];
        yield 'no seconds' => ['2026-11-18T12:10Z', '2026-11-18T12:10:00+00:00'];
        yield 'basic format' => ['20261118T121000Z', '2026-11-18T12:10:00+00:00'];
    }

    #[DataProvider('iso8601WithOffsetVariants')]
    public function testAcceptsIso8601WithOffset(string $value, string $expectedUtc): void
    {
        $reserved = $this->decode(['expiresAt' => $value] + self::RESERVED)->getMessage();
        $released = $this->decode(['releasedAt' => $value] + self::RELEASED)->getMessage();

        self::assertSame($expectedUtc, $reserved->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
        self::assertSame($expectedUtc, $released->releasedAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidBodies(): iterable
    {
        yield 'not json' => ['{oops'];
        yield 'not an object' => ['"SeatReserved"'];
        yield 'json list' => ['[1, 2]'];
        yield 'neither event' => [json_encode(['eventId' => self::RESERVED['eventId']])];
        yield 'both date fields' => [json_encode(self::RESERVED + ['releasedAt' => self::RELEASED['releasedAt']])];
        yield 'missing seatId' => [json_encode(array_diff_key(self::RESERVED, ['seatId' => true]))];
        yield 'non-uuid eventId' => [json_encode(['eventId' => 'msg-1'] + self::RESERVED)];
        yield 'numeric userId' => [json_encode(['userId' => 42] + self::RESERVED)];
        yield 'empty concertId' => [json_encode(['concertId' => ''] + self::RESERVED)];
        yield 'relative date' => [json_encode(['expiresAt' => '+10 minutes'] + self::RESERVED)];
        yield 'date without offset' => [json_encode(['expiresAt' => '2026-11-18T12:10:00'] + self::RESERVED)];
        yield 'date only' => [json_encode(['expiresAt' => '2026-11-18'] + self::RESERVED)];
        yield 'impossible date' => [json_encode(['expiresAt' => '2026-02-30T12:10:00Z'] + self::RESERVED)];
        yield 'unix timestamp' => [json_encode(['expiresAt' => 1795003800] + self::RESERVED)];
        yield 'unknown reason' => [json_encode(['reason' => 'refunded'] + self::RELEASED)];
        yield 'release without offset' => [json_encode(['releasedAt' => '2026-11-18T12:05:00'] + self::RELEASED)];
    }

    #[DataProvider('invalidBodies')]
    public function testRejectsInvalidPayload(string $body): void
    {
        $this->expectException(MessageDecodingFailedException::class);

        $this->serializer->decode(['body' => $body, 'headers' => []]);
    }

    public function testRefusesToEncodeOtherMessages(): void
    {
        $this->expectException(\LogicException::class);

        $this->serializer->encode(new Envelope(new \stdClass()));
    }

    /** @param array<string, mixed> $body */
    private function decode(array $body): Envelope
    {
        return $this->serializer->decode(['body' => json_encode($body), 'headers' => []]);
    }
}
