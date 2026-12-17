<?php

declare(strict_types=1);

namespace App\Enum;

enum TicketStatus: string
{
    /** Seat is held for a pending order. */
    case Reserved = 'reserved';
    /** Order paid, ticket code generated. */
    case Issued = 'issued';
    case Cancelled = 'cancelled';
}
