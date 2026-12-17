<?php

declare(strict_types=1);

namespace App\Enum;

/** SeatReleased.reason in docs/api-contracts/events.json. */
enum SeatReleaseReason: string
{
    /** The Redis hold lapsed; releasedAt is the hold's expiry. */
    case Expired = 'expired';
    /** The user gave the seat back; releasedAt is the cancel time. */
    case Cancelled = 'cancelled';
    case PaymentFailed = 'payment_failed';
}
