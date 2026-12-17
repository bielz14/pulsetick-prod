<?php

declare(strict_types=1);

namespace App\Payment\Model;

final readonly class ProviderPaymentRequest
{
    public function __construct(
        /** payments.id — the PSP idempotence key and our reference in its metadata. */
        public string $paymentId,
        public string $orderId,
        public int $amountCents,
        public string $currency,
        public string $description,
        /** The PSP must not accept money after this instant (the seat holds end). */
        public \DateTimeImmutable $payBefore,
    ) {
    }
}
