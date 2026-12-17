<?php

declare(strict_types=1);

namespace App\Controller;

use App\Payment\Model\InvalidWebhookException;
use App\Payment\PaymentProviders;
use App\Payment\PaymentSettlement;
use Doctrine\DBAL\Exception\RetryableException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /api/payments/webhook/{provider} — called by the PSP, not by browsers.
 * No JWT (own firewall, security.yaml); authenticity comes from the provider's
 * signature over the raw body, checked by its adapter before anything is read.
 *
 * 200  applied, or already applied before (PSP retries are harmless)
 * 400  signature / body invalid      404  provider unknown or not active
 * 503  payment not known yet, or a transient DB conflict -> the PSP retries
 */
#[AsController]
final class PaymentWebhookController
{
    public function __construct(
        private readonly PaymentProviders $providers,
        private readonly PaymentSettlement $settlement,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/payments/webhook/{provider}', name: 'payment_webhook', methods: ['POST'], requirements: ['provider' => '[a-z0-9_-]{1,32}'])]
    public function __invoke(string $provider, Request $request): JsonResponse
    {
        $adapter = $this->providers->forWebhook($provider);
        if (null === $adapter) {
            return new JsonResponse(['error' => 'Unknown payment provider.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $notification = $adapter->parseWebhook($request);
        } catch (InvalidWebhookException $e) {
            $this->logger->warning('Rejected payment webhook: '.$e->getMessage(), ['provider' => $provider]);

            return new JsonResponse(['error' => 'Invalid webhook.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $outcome = $this->settlement->apply($provider, $notification);
        } catch (RetryableException $e) {
            $this->logger->warning('Payment webhook hit a transient DB conflict.', ['provider' => $provider, 'exception' => $e]);

            return new JsonResponse(['error' => 'Temporary conflict, retry.'], Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '1']);
        }

        if (PaymentSettlement::UNKNOWN_PAYMENT === $outcome) {
            // The PSP can be faster than our own write of its payment id: let it retry.
            return new JsonResponse(['error' => 'Payment not known yet.'], Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '5']);
        }

        return new JsonResponse(['outcome' => $outcome]);
    }
}
