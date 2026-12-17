<?php

declare(strict_types=1);

namespace App\Message;

/**
 * OrderPaid, published by this service after a successful payment.
 * Mirrors docs/api-contracts/events.json field-for-field:
 *
 *   eventId   uuid      unique message id (idempotency key), NOT the concert
 *   orderId   string    App\Entity\Order id
 *   concertId string    App\Entity\Event id
 *   seatIds   string[]  App\Entity\Seat ids, now sold
 *   userId    string
 *
 * Path: PaymentSettlement dispatches it inside the payment transaction to the
 * Doctrine "outbox" transport; ContractEventRelayHandler then publishes it to
 * RabbitMQ (exchange pulsetick.events, routing key "OrderPaid").
 */
final readonly class OrderPaid
{
    public const TYPE = 'OrderPaid';

    /**
     * @param list<string> $seatIds
     */
    public function __construct(
        public string $eventId,
        public string $orderId,
        public string $concertId,
        public array $seatIds,
        public string $userId,
    ) {
    }
}
