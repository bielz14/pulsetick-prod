<?php

declare(strict_types=1);

namespace App\Payment;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Registry of PaymentProvider adapters. Only the provider named in
 * PAYMENT_PROVIDER is active — for new payments AND for webhooks — so the
 * sandbox cannot be used to mark orders paid when a real PSP is configured.
 */
class PaymentProviders
{
    /** @var array<string, PaymentProvider> */
    private array $byName = [];

    /** @param iterable<PaymentProvider> $providers */
    public function __construct(
        #[AutowireIterator('app.payment_provider')]
        iterable $providers,
        #[Autowire('%env(PAYMENT_PROVIDER)%')]
        private readonly string $active,
    ) {
        foreach ($providers as $provider) {
            $this->byName[$provider->name()] = $provider;
        }
    }

    public function active(): PaymentProvider
    {
        return $this->byName[$this->active]
            ?? throw new \LogicException(sprintf('PAYMENT_PROVIDER "%s" has no adapter (known: %s).', $this->active, implode(', ', array_keys($this->byName))));
    }

    /** The provider a webhook URL names, if it is the active one. */
    public function forWebhook(string $name): ?PaymentProvider
    {
        return $name === $this->active ? ($this->byName[$name] ?? null) : null;
    }

    /** Provider of an existing payment (refunds keep working after a provider switch). */
    public function byName(string $name): PaymentProvider
    {
        return $this->byName[$name] ?? throw new \LogicException(sprintf('No payment provider adapter "%s".', $name));
    }
}
