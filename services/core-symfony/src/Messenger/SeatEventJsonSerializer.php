<?php

declare(strict_types=1);

namespace App\Messenger;

use App\Enum\SeatReleaseReason;
use App\Message\SeatReleased;
use App\Message\SeatReserved;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Codec of the "seat_events" transport (queue core.seat_events, bound to the
 * SeatReserved and SeatReleased routing keys). booking-node publishes both on
 * one channel, so a single queue keeps a release behind its reservation.
 *
 * Bodies are the plain JSON of docs/api-contracts/events.json. The event type
 * is recognised by its contract field set — only SeatReserved has expiresAt,
 * only SeatReleased has releasedAt — because Messenger's AMQP receiver does not
 * expose the routing key or the "type" property to the serializer.
 *
 * decode() checks exactly the contract types and nothing stricter; storage
 * limits (UUID keys, user_id width) are enforced by the recorders, so a
 * contract-valid message is never dropped here.
 *
 * encode() is used only when Messenger re-publishes a failed message for retry:
 * same plain JSON plus a retry counter header. Stamps are never unserialized
 * from headers, so a crafted message cannot inject objects.
 */
final class SeatEventJsonSerializer implements SerializerInterface
{
    public const RETRY_COUNT_HEADER = 'x-pulsetick-retry-count';

    public function decode(array $encodedEnvelope): Envelope
    {
        $body = (string) ($encodedEnvelope['body'] ?? '');

        // Peek at the field set first so errors name the right event.
        $probe = ContractPayload::fromJson('Seat event', $body);
        $message = match (true) {
            $probe->has('expiresAt') && !$probe->has('releasedAt') => $this->seatReserved(ContractPayload::fromJson(SeatReserved::TYPE, $body)),
            $probe->has('releasedAt') && !$probe->has('expiresAt') => $this->seatReleased(ContractPayload::fromJson(SeatReleased::TYPE, $body)),
            default => throw new MessageDecodingFailedException('Seat event: body matches neither SeatReserved (expiresAt) nor SeatReleased (releasedAt).'),
        };

        $stamps = [];
        $retryCount = (int) ($encodedEnvelope['headers'][self::RETRY_COUNT_HEADER] ?? 0);
        if ($retryCount > 0) {
            $stamps[] = new RedeliveryStamp($retryCount);
        }

        return new Envelope($message, $stamps);
    }

    public function encode(Envelope $envelope): array
    {
        $message = $envelope->getMessage();

        [$type, $body] = match (true) {
            $message instanceof SeatReserved => [SeatReserved::TYPE, [
                'eventId' => $message->eventId,
                'concertId' => $message->concertId,
                'seatId' => $message->seatId,
                'userId' => $message->userId,
                'expiresAt' => $message->expiresAt->format(\DateTimeInterface::RFC3339_EXTENDED),
            ]],
            $message instanceof SeatReleased => [SeatReleased::TYPE, [
                'eventId' => $message->eventId,
                'concertId' => $message->concertId,
                'seatId' => $message->seatId,
                'userId' => $message->userId,
                'reason' => $message->reason->value,
                'releasedAt' => $message->releasedAt->format(\DateTimeInterface::RFC3339_EXTENDED),
            ]],
            default => throw new \LogicException(sprintf('%s cannot encode %s.', self::class, get_debug_type($message))),
        };

        $headers = ['Content-Type' => 'application/json', 'type' => $type];
        $redelivery = $envelope->last(RedeliveryStamp::class);
        if ($redelivery instanceof RedeliveryStamp) {
            $headers[self::RETRY_COUNT_HEADER] = (string) $redelivery->getRetryCount();
        }

        return [
            'body' => json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            'headers' => $headers,
        ];
    }

    private function seatReserved(ContractPayload $p): SeatReserved
    {
        return new SeatReserved(
            eventId: $p->uuid('eventId'),
            concertId: $p->string('concertId'),
            seatId: $p->string('seatId'),
            userId: $p->string('userId'),
            expiresAt: $p->iso8601WithOffset('expiresAt'),
        );
    }

    private function seatReleased(ContractPayload $p): SeatReleased
    {
        return new SeatReleased(
            eventId: $p->uuid('eventId'),
            concertId: $p->string('concertId'),
            seatId: $p->string('seatId'),
            userId: $p->string('userId'),
            reason: $p->enum('reason', SeatReleaseReason::class),
            releasedAt: $p->iso8601WithOffset('releasedAt'),
        );
    }
}
