<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Message\OrderPaid;
use App\MessageHandler\ContractEventRelayHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

final class ContractEventRelayHandlerTest extends TestCase
{
    public function testPublishesToEventsTransportWithRoutingKeyAndMessageId(): void
    {
        $message = new OrderPaid('0193a1b2-0000-4000-8000-000000000001', 'order-1', 'concert-1', ['seat-1'], 'alice');

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static function (Envelope $envelope) use ($message): Envelope {
                self::assertSame($message, $envelope->getMessage());
                self::assertSame(['events'], $envelope->last(TransportNamesStamp::class)?->getTransportNames());

                $amqp = $envelope->last(AmqpStamp::class);
                self::assertInstanceOf(AmqpStamp::class, $amqp);
                self::assertSame('OrderPaid', $amqp->getRoutingKey());
                self::assertSame('0193a1b2-0000-4000-8000-000000000001', $amqp->getAttributes()['message_id']);
                self::assertSame('OrderPaid', $amqp->getAttributes()['type']);

                return $envelope;
            });

        (new ContractEventRelayHandler($bus, new NullLogger()))($message);
    }

    public function testPublishFailurePropagatesSoTheOutboxRetries(): void
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('broker down'));

        $this->expectExceptionMessage('broker down');

        (new ContractEventRelayHandler($bus, new NullLogger()))(new OrderPaid('0193a1b2-0000-4000-8000-000000000001', 'o', 'c', ['s'], 'u'));
    }
}
