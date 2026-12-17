<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\Model\InvalidWebhookException;
use App\Payment\Model\PaymentProviderException;
use App\Payment\Model\ProviderPayment;
use App\Payment\Model\ProviderPaymentRequest;
use App\Payment\Model\WebhookNotification;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;

/**
 * Adapter to one payment service provider (PSP). Implementations are found by
 * the "app.payment_provider" tag; PAYMENT_PROVIDER selects the one new payments
 * use. A real PSP (YooKassa, Stripe, CloudPayments, ...) is one more class.
 */
#[AutoconfigureTag('app.payment_provider')]
interface PaymentProvider
{
    /** Stable short name: payments.provider and the {provider} of the webhook URL. */
    public function name(): string;

    /**
     * Creates the payment at the PSP. Must be idempotent per $request->paymentId
     * (pass it as the PSP's idempotence key), because a retry after a timeout
     * sends the same request again.
     *
     * @throws PaymentProviderException
     */
    public function createPayment(ProviderPaymentRequest $request): ProviderPayment;

    /**
     * Returns captured money. Must be idempotent per $providerPaymentId.
     *
     * @throws PaymentProviderException
     */
    public function refund(string $providerPaymentId, int $amountCents, string $currency): void;

    /**
     * Authenticates and parses a webhook call (signature over the raw body).
     *
     * @throws InvalidWebhookException signature missing / wrong, or body malformed
     */
    public function parseWebhook(Request $request): WebhookNotification;
}
