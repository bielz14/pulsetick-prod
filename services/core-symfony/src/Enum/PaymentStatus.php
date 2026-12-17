<?php

declare(strict_types=1);

namespace App\Enum;

enum PaymentStatus: string
{
    /** Created at the provider, waiting for its webhook. */
    case Pending = 'pending';
    /** Money captured and the order is paid. */
    case Succeeded = 'succeeded';
    /** Provider declined; the order's seats were released (payment_failed). */
    case Failed = 'failed';
    /** Money captured but the order could not be paid (expired, cancelled, amount changed); refund not done yet. */
    case RefundPending = 'refund_pending';
    case Refunded = 'refunded';
}
