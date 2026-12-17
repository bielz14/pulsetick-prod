<?php

declare(strict_types=1);

namespace App\Enum;

enum ReservationOutcome: string
{
    /** New ticket added to the user's awaiting_payment order. */
    case Recorded = 'recorded';
    /** Same user re-locked a seat already in their order; expiry refreshed. */
    case Extended = 'extended';
    /** eventId was already processed (RabbitMQ redelivery / publisher retry). */
    case Duplicate = 'duplicate';
    /**
     * Another user's hold on the seat expires later, i.e. it was taken in Redis
     * after this one: the message is stale and is acknowledged without effect.
     */
    case Superseded = 'superseded';
}
