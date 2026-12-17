<?php

declare(strict_types=1);

namespace App\Payment\Model;

final readonly class ProviderPayment
{
    public function __construct(
        public string $providerPaymentId,
        /** Where the buyer completes the payment (PSP hosted page). */
        public string $confirmationUrl,
    ) {
    }
}
