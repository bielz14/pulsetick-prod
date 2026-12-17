<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Enum\SeatReleaseReason;
use App\Message\SalesClosed;
use App\Message\SalesOpened;
use App\Message\SeatReleased;
use App\Messenger\ContractEventJsonSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Uid\Uuid;

/**
 * Producer-side contract test for the events core-symfony publishes besides
 * OrderPaid (see OrderPaidContractTest): SeatReleased, SalesOpened and SalesClosed, encoded
 * exactly as the outbox relay puts them on the wire.
 */
final class CoreProducedEventsContractTest extends TestCase
{
    private EventContract $contract;

    protected function setUp(): void
    {
        $contract = EventContract::load();
        if (null === $contract) {
            self::markTestSkipped(sprintf('Contract not found at %s (set PULSETICK_EVENTS_CONTRACT).', EventContract::path()));
        }
        $this->contract = $contract;
    }

    /** @return iterable<string, array{SeatReleaseReason, \DateTimeImmutable}> */
    public static function releases(): iterable
    {
        // Expired: releasedAt comes from seats.reserved_until (PostgreSQL, whole seconds, +00).
        yield 'expired' => [SeatReleaseReason::Expired, new \DateTimeImmutable('2026-11-19 10:00:00+00')];
        yield 'cancelled' => [SeatReleaseReason::Cancelled, new \DateTimeImmutable('2026-11-19T13:00:00.123+03:00')];
        yield 'payment_failed' => [SeatReleaseReason::PaymentFailed, new \DateTimeImmutable()];
    }

    #[DataProvider('releases')]
    public function testEncodedSeatReleasedMatchesContract(SeatReleaseReason $reason, \DateTimeImmutable $releasedAt): void
    {
        $body = $this->encode(new SeatReleased(
            eventId: Uuid::v4()->toRfc4122(),
            concertId: Uuid::v7()->toRfc4122(),
            seatId: Uuid::v7()->toRfc4122(),
            userId: Uuid::v7()->toRfc4122(),
            reason: $reason,
            releasedAt: $releasedAt,
        ));

        self::assertSame([], $this->contract->errors(SeatReleased::TYPE, $body));
        self::assertSame($reason->value, $body['reason']);
    }

    public function testEncodedSalesClosedMatchesContract(): void
    {
        $body = $this->encode(new SalesClosed(Uuid::v4()->toRfc4122(), Uuid::v7()->toRfc4122(), new \DateTimeImmutable('2026-11-19 10:00:00+00')));

        self::assertSame([], $this->contract->errors(SalesClosed::TYPE, $body));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function soldSeats(): iterable
    {
        yield 'nothing sold' => [[]];
        yield 'presold seats' => [[Uuid::v7()->toRfc4122(), Uuid::v7()->toRfc4122()]];
    }

    /** @param list<string> $soldSeatIds */
    #[DataProvider('soldSeats')]
    public function testEncodedSalesOpenedMatchesContract(array $soldSeatIds): void
    {
        $body = $this->encode(new SalesOpened(Uuid::v4()->toRfc4122(), Uuid::v7()->toRfc4122(), $soldSeatIds, new \DateTimeImmutable()));

        self::assertSame([], $this->contract->errors(SalesOpened::TYPE, $body));
        // An empty list must stay a JSON array, never become an object.
        self::assertSame($soldSeatIds, $body['soldSeatIds']);
    }

    /** @return array<string, mixed> */
    private function encode(object $message): array
    {
        $encoded = (new ContractEventJsonSerializer())->encode(new Envelope($message));

        return json_decode($encoded['body'], true, 512, \JSON_THROW_ON_ERROR);
    }
}
