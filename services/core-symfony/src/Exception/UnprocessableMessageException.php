<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * A message is valid per docs/api-contracts/events.json but this service can
 * never process it. Retrying cannot help, so the handler marks it
 * unrecoverable and it lands in the failure transport for review.
 */
class UnprocessableMessageException extends \RuntimeException
{
    public static function userIdTooLong(string $messageType, string $eventId, int $maxLength): self
    {
        return new self(sprintf(
            '%s %s: userId is longer than %d characters, which orders.user_id cannot store.',
            $messageType,
            $eventId,
            $maxLength,
        ));
    }
}
