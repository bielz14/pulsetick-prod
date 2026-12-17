<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\OrderPaid;
use App\Message\SalesClosed;
use App\Message\SalesOpened;
use App\Message\SeatReleased;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Outbox relay for every contract event this service produces (OrderPaid,
 * SeatReleased, SalesOpened, SalesClosed): takes it from the Doctrine "outbox" transport —
 * written in the same transaction as the state change — and publishes it to
 * RabbitMQ through the "events" transport, which waits for the broker confirm.
 *
 * Runs in its own worker (docker-compose "core-outbox-relay") that wakes on
 * PostgreSQL NOTIFY, so an event reaches RabbitMQ milliseconds after the commit.
 * A failed publish throws: the outbox row is retried with backoff, then goes to
 * the failure transport. At-least-once: consumers deduplicate by eventId.
 */
#[AsMessageHandler(fromTransport: 'outbox')]
final class ContractEventRelayHandler
{
    public const EVENTS_TRANSPORT = 'events';

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(OrderPaid|SeatReleased|SalesOpened|SalesClosed $message): void
    {
        $type = $message::TYPE;

        $this->bus->dispatch(new Envelope($message, [
            new TransportNamesStamp([self::EVENTS_TRANSPORT]),
            // Routing key = event name (docs/api-contracts/events.json);
            // message_id = eventId, as booking-node sets it for its events.
            new AmqpStamp($type, 0 /* AMQP_NOPARAM */, [
                'message_id' => $message->eventId,
                'type' => $type,
                'app_id' => 'core-symfony',
                'content_encoding' => 'utf-8',
            ]),
        ]));

        $this->logger->info($type.' published.', ['eventId' => $message->eventId, 'concertId' => $message->concertId]);
    }
}
