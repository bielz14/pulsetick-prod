<?php

declare(strict_types=1);

namespace App\Payment\Model;

final readonly class StartPaymentResult
{
    public const CREATED = 'created';
    /** Same Idempotency-Key, or an attempt for this order is already open. */
    public const EXISTING = 'existing';
    public const NOT_FOUND = 'not_found';
    /** Order is not awaiting payment, its holds have ended, or it is empty. */
    public const NOT_PAYABLE = 'not_payable';
    /** The Idempotency-Key was used for another order. */
    public const KEY_REUSED = 'key_reused';
    /** The PSP refused or did not answer; the attempt is marked failed (seats stay held). */
    public const PROVIDER_ERROR = 'provider_error';

    private function __construct(public string $outcome, public ?PaymentView $payment = null)
    {
    }

    public static function of(string $outcome, ?PaymentView $payment = null): self
    {
        return new self($outcome, $payment);
    }
}
