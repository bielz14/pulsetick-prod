<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\Model\InvalidWebhookException;
use App\Payment\Model\ProviderPayment;
use App\Payment\Model\ProviderPaymentRequest;
use App\Payment\Model\WebhookNotification;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

/**
 * Development / test PSP: accepts every payment, takes no money, and is driven
 * by `app:payments:sandbox-complete <paymentId> succeeded|failed`, which sends
 * a webhook signed exactly like a real PSP would.
 *
 * Webhook authentication (the scheme a real adapter replaces with its PSP's):
 *   header  X-Sandbox-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256(secret, "<t>.<raw body>")>
 *   body    {"paymentId": "...", "status": "succeeded"|"failed", "amountCents": 4500,
 *            "currency": "EUR", "failureReason": "..."?}
 * Older than 5 minutes = replay, rejected. Comparison is constant-time.
 */
final class SandboxPaymentProvider implements PaymentProvider
{
    public const NAME = 'sandbox';
    public const SIGNATURE_HEADER = 'X-Sandbox-Signature';
    private const TOLERANCE_SECONDS = 300;

    public function __construct(
        #[Autowire('%env(PAYMENT_WEBHOOK_SECRET)%')]
        private readonly string $secret,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(ProviderPaymentRequest $request): ProviderPayment
    {
        // Deterministic id: a retried create returns the same payment (idempotent).
        $id = 'sbx_'.$request->paymentId;

        return new ProviderPayment($id, 'https://sandbox.pulsetick.invalid/pay/'.$id);
    }

    public function refund(string $providerPaymentId, int $amountCents, string $currency): void
    {
        $this->logger->info('Sandbox refund.', ['providerPaymentId' => $providerPaymentId, 'amountCents' => $amountCents, 'currency' => $currency]);
    }

    public function parseWebhook(Request $request): WebhookNotification
    {
        $body = $request->getContent();
        $header = (string) $request->headers->get(self::SIGNATURE_HEADER, '');
        if (1 !== preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/', $header, $m)) {
            throw new InvalidWebhookException('Missing or malformed '.self::SIGNATURE_HEADER.' header.');
        }
        [, $timestamp, $signature] = $m;

        if (!hash_equals($this->sign((int) $timestamp, $body), $signature)) {
            throw new InvalidWebhookException('Webhook signature does not match.');
        }
        if (abs($this->clock->now()->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            throw new InvalidWebhookException('Webhook timestamp outside the tolerance window (replay?).');
        }

        try {
            $data = json_decode($body, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidWebhookException('Webhook body is not valid JSON.', 0, $e);
        }
        if (!\is_array($data)
            || !\is_string($data['paymentId'] ?? null) || '' === $data['paymentId']
            || !\in_array($data['status'] ?? null, ['succeeded', 'failed'], true)
            || !\is_int($data['amountCents'] ?? null)
            || !\is_string($data['currency'] ?? null) || 1 !== preg_match('/^[A-Z]{3}$/', $data['currency'])
            || (isset($data['failureReason']) && !\is_string($data['failureReason']))) {
            throw new InvalidWebhookException('Webhook body does not match the sandbox schema.');
        }

        return new WebhookNotification(
            providerPaymentId: $data['paymentId'],
            succeeded: 'succeeded' === $data['status'],
            amountCents: $data['amountCents'],
            currency: $data['currency'],
            failureReason: $data['failureReason'] ?? null,
        );
    }

    /**
     * Builds a signed webhook as the sandbox PSP would send it.
     *
     * @return array{body: string, signatureHeader: string}
     */
    public function buildWebhook(string $providerPaymentId, bool $succeeded, int $amountCents, string $currency, ?string $failureReason = null): array
    {
        $payload = ['paymentId' => $providerPaymentId, 'status' => $succeeded ? 'succeeded' : 'failed', 'amountCents' => $amountCents, 'currency' => $currency];
        if (null !== $failureReason) {
            $payload['failureReason'] = $failureReason;
        }
        $body = json_encode($payload, \JSON_THROW_ON_ERROR);
        $t = $this->clock->now()->getTimestamp();

        return ['body' => $body, 'signatureHeader' => sprintf('t=%d,v1=%s', $t, $this->sign($t, $body))];
    }

    private function sign(int $timestamp, string $body): string
    {
        if ('' === $this->secret) {
            throw new \LogicException('PAYMENT_WEBHOOK_SECRET is empty: refusing to verify or sign webhooks.');
        }

        return hash_hmac('sha256', $timestamp.'.'.$body, $this->secret);
    }
}
