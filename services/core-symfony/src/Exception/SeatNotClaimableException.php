<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * The seat from a SeatReserved event cannot be held in PostgreSQL: it does not
 * belong to the concert, is sold, or is held by another user with a live lock.
 * Retrying will not help, so the handler turns this into an unrecoverable error.
 */
final class SeatNotClaimableException extends UnprocessableMessageException
{
    public static function forSeat(string $seatId, string $concertId, string $userId): self
    {
        return new self(sprintf(
            'Seat %s of concert %s cannot be reserved for user %s (sold, held by another user, or unknown).',
            $seatId,
            $concertId,
            $userId,
        ));
    }
}
