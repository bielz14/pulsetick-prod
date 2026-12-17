<?php

declare(strict_types=1);

namespace App\Payment\Model;

/** Read model of a payment for the API (row of payments + issued tickets once paid). */
final readonly class PaymentView
{
    /**
     * @param list<array{ticketId: string, seatId: string, code: string}> $tickets
     */
    public function __construct(
        public string $paymentId,
        public string $orderId,
        public string $status,
        public int $amountCents,
        public string $currency,
        public ?string $confirmationUrl,
        public ?string $failureReason,
        public array $tickets = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'paymentId' => $this->paymentId,
            'orderId' => $this->orderId,
            'status' => $this->status,
            'amountCents' => $this->amountCents,
            'currency' => $this->currency,
            'confirmationUrl' => $this->confirmationUrl,
            'failureReason' => $this->failureReason,
            'tickets' => $this->tickets,
        ];
    }

    /** @param array<string, mixed> $row payments row */
    public static function fromRow(array $row, array $tickets = []): self
    {
        return new self(
            paymentId: (string) $row['id'],
            orderId: (string) $row['order_id'],
            status: (string) $row['status'],
            amountCents: (int) $row['amount_cents'],
            currency: (string) $row['currency'],
            confirmationUrl: null !== $row['confirmation_url'] ? (string) $row['confirmation_url'] : null,
            failureReason: null !== $row['failure_reason'] ? (string) $row['failure_reason'] : null,
            tickets: $tickets,
        );
    }
}
