<?php

declare(strict_types=1);

namespace App\Payment\Model;

/** Final state of a payment as reported by the PSP. */
final readonly class WebhookNotification
{
    public function __construct(
        public string $providerPaymentId,
        public bool $succeeded,
        public int $amountCents,
        public string $currency,
        public ?string $failureReason = null,
    ) {
    }
}
