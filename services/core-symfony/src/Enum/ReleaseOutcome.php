<?php

declare(strict_types=1);

namespace App\Enum;

enum ReleaseOutcome: string
{
    /** Seat returned to sale, the user's ticket cancelled and the order re-derived. */
    case Released = 'released';
    /**
     * Nothing to release: the hold the event refers to is not the one in
     * PostgreSQL (seat re-held later, taken by someone else, sold, never
     * recorded, or not a seat of this service).
     */
    case Ignored = 'ignored';
    /** eventId was already processed. */
    case Duplicate = 'duplicate';
}
