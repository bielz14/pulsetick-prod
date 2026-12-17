<?php

declare(strict_types=1);

namespace App\Messenger;

use App\Message\OrderPaid;
use App\Message\SalesClosed;
use App\Message\SalesOpened;
use App\Message\SeatReleased;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Codec of the publish-only "events" transport: writes contract events as the
 * plain JSON of docs/api-contracts/events.json, which booking-node and
 * realtime-node consume (no PHP-serialized envelopes, no Symfony stamps).
 *
 * Routing key and message_id come from the AmqpStamp the sender sets
 * (see ContractEventRelayHandler); this class only shapes body and headers.
 * Dates: extended ISO 8601 with milliseconds and offset ("iso8601 with offset").
 */
final class ContractEventJsonSerializer implements SerializerInterface
{
    public function decode(array $encodedEnvelope): Envelope
    {
        throw new MessageDecodingFailedException('The "events" transport is publish-only; it is never consumed by this service.');
    }

    public function encode(Envelope $envelope): array
    {
        $message = $envelope->getMessage();

        $body = match (true) {
            $message instanceof OrderPaid => [
                'eventId' => $message->eventId,
                'orderId' => $message->orderId,
                'concertId' => $message->concertId,
                'seatIds' => $message->seatIds,
                'userId' => $message->userId,
            ],
            $message instanceof SeatReleased => [
                'eventId' => $message->eventId,
                'concertId' => $message->concertId,
                'seatId' => $message->seatId,
                'userId' => $message->userId,
                'reason' => $message->reason->value,
                'releasedAt' => $message->releasedAt->format(\DateTimeInterface::RFC3339_EXTENDED),
            ],
            $message instanceof SalesOpened => [
                'eventId' => $message->eventId,
                'concertId' => $message->concertId,
                'soldSeatIds' => $message->soldSeatIds,
                'openedAt' => $message->openedAt->format(\DateTimeInterface::RFC3339_EXTENDED),
            ],
            $message instanceof SalesClosed => [
                'eventId' => $message->eventId,
                'concertId' => $message->concertId,
                'closedAt' => $message->closedAt->format(\DateTimeInterface::RFC3339_EXTENDED),
            ],
            default => throw new \LogicException(sprintf('%s cannot encode %s: not a contract event.', self::class, get_debug_type($message))),
        };

        return [
            'body' => json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            'headers' => ['Content-Type' => 'application/json'],
        ];
    }
}
