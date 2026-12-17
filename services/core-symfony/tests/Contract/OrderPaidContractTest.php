<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Message\OrderPaid;
use App\Messenger\ContractEventJsonSerializer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Uid\Uuid;

/**
 * Producer-side contract test: what core-symfony puts on the wire must match
 * docs/api-contracts/events.json (read at test time, see EventContract).
 * The real eventId generation is covered by
 * Integration\OrderPaymentTest::testQueuedOrderPaidMatchesEventsContract.
 */
final class OrderPaidContractTest extends TestCase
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

    public function testEncodedOrderPaidMatchesContract(): void
    {
        // Ids shaped exactly as PaymentSettlement produces them.
        $encoded = (new ContractEventJsonSerializer())->encode(new Envelope(new OrderPaid(
            eventId: Uuid::v4()->toRfc4122(),
            orderId: Uuid::v7()->toRfc4122(),
            concertId: Uuid::v7()->toRfc4122(),
            seatIds: [Uuid::v7()->toRfc4122(), Uuid::v7()->toRfc4122()],
            userId: 'alice',
        )));

        $body = json_decode($encoded['body'], true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame([], $this->contract->errors(OrderPaid::TYPE, $body));
    }

    public function testEventTypeNameExistsInContract(): void
    {
        self::assertNotContains(
            sprintf('unknown event "%s" (not in events.json)', OrderPaid::TYPE),
            $this->contract->errors(OrderPaid::TYPE, []),
        );
    }

    /** The validator must reject what consumers would choke on, or the tests above prove nothing. */
    public function testValidatorRejectsContractViolations(): void
    {
        $ok = [
            'eventId' => Uuid::v4()->toRfc4122(), 'concertId' => 'c', 'seatId' => 's', 'userId' => 'u',
            'reason' => 'expired', 'releasedAt' => '2026-11-19T10:00:00+03:00',
        ];
        self::assertSame([], $this->contract->errors('SeatReleased', $ok));

        $bad = [
            'eventId not a uuid' => ['eventId' => 'evt-1'] + $ok,
            'date without zone' => ['releasedAt' => '2026-11-19 10:00:00'] + $ok,
            'not ISO-8601' => ['releasedAt' => '19.11.2026 10:00'] + $ok,
            'offset in basic form' => ['releasedAt' => '2026-11-19T10:00:00+0300'] + $ok,
            'no seconds' => ['releasedAt' => '2026-11-19T10:00Z'] + $ok,
            'unknown reason' => ['reason' => 'refunded'] + $ok,
            'missing field' => array_diff_key($ok, ['userId' => true]),
            'extra field' => $ok + ['extra' => 1],
        ];
        foreach ($bad as $case => $body) {
            self::assertNotSame([], $this->contract->errors('SeatReleased', $body), $case);
        }

        self::assertNotSame([], $this->contract->errors(OrderPaid::TYPE, [
            'eventId' => Uuid::v4()->toRfc4122(), 'orderId' => 'o', 'concertId' => 'c', 'seatIds' => ['a', 7], 'userId' => 'u',
        ]), 'non-string seatId');
    }
}
