<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use App\Message\OrderPaid;
use App\Message\SeatReserved;
use App\Messenger\ContractEventJsonSerializer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;

final class ContractEventJsonSerializerTest extends TestCase
{
    public function testEncodesOrderPaidAsContractJson(): void
    {
        $encoded = (new ContractEventJsonSerializer())->encode(new Envelope(new OrderPaid(
            eventId: '0193a1b2-0000-4000-8000-000000000001',
            orderId: '0193a1b2-0000-7000-8000-000000000002',
            concertId: '0193a1b2-0000-7000-8000-000000000003',
            seatIds: ['0193a1b2-0000-7000-8000-00000000000a', '0193a1b2-0000-7000-8000-00000000000b'],
            userId: 'alice',
        )));

        // Exactly the fields of docs/api-contracts/events.json, nothing else.
        self::assertSame([
            'eventId' => '0193a1b2-0000-4000-8000-000000000001',
            'orderId' => '0193a1b2-0000-7000-8000-000000000002',
            'concertId' => '0193a1b2-0000-7000-8000-000000000003',
            'seatIds' => ['0193a1b2-0000-7000-8000-00000000000a', '0193a1b2-0000-7000-8000-00000000000b'],
            'userId' => 'alice',
        ], json_decode($encoded['body'], true, 512, \JSON_THROW_ON_ERROR));
        self::assertSame(['Content-Type' => 'application/json'], $encoded['headers']);
    }

    public function testRefusesNonContractMessages(): void
    {
        $this->expectException(\LogicException::class);

        (new ContractEventJsonSerializer())->encode(new Envelope(new \stdClass()));
    }

    public function testIsPublishOnly(): void
    {
        $this->expectException(MessageDecodingFailedException::class);

        (new ContractEventJsonSerializer())->decode(['body' => '{}']);
    }

    public function testDoesNotEncodeSeatReservedWhichBelongsToBookingNode(): void
    {
        $this->expectException(\LogicException::class);

        (new ContractEventJsonSerializer())->encode(new Envelope(new SeatReserved(
            '0193a1b2-0000-4000-8000-000000000001', 'c', 's', 'u', new \DateTimeImmutable(),
        )));
    }
}
