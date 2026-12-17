<?php

declare(strict_types=1);

namespace App\Enum;

enum EventStatus: string
{
    case Draft = 'draft';
    case OnSale = 'on_sale';
    case Closed = 'closed';
    case Cancelled = 'cancelled';
}
