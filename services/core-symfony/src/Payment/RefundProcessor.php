<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\Model\PaymentProviderException;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Returns money of refund_pending payments (captured, but the order could not
 * be paid). Called right after settlement and, for refunds whose PSP call
 * failed, retried by app:holds:expire every few seconds. PSP refunds are
 * idempotent per payment, so a retry after an unclear outcome is safe.
 */
class RefundProcessor
{
    private const RETRY_BATCH = 50;

    public function __construct(
        private readonly Connection $db,
        private readonly PaymentProviders $providers,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Returns true when the payment is refunded (now or before). */
    public function refund(string $paymentId): bool
    {
        $payment = $this->db->fetchAssociative(
            'SELECT id, provider, provider_payment_id, amount_cents, currency, status FROM payments WHERE id = :id',
            ['id' => $paymentId],
        );
        if (false === $payment || 'refund_pending' !== $payment['status']) {
            return false !== $payment && 'refunded' === $payment['status'];
        }

        try {
            $this->providers->byName((string) $payment['provider'])
                ->refund((string) $payment['provider_payment_id'], (int) $payment['amount_cents'], (string) $payment['currency']);
        } catch (PaymentProviderException $e) {
            $this->logger->error('Refund failed, will retry.', ['paymentId' => $paymentId, 'exception' => $e]);
            $this->db->executeStatement('UPDATE payments SET updated_at = now() WHERE id = :id', ['id' => $paymentId]);

            return false;
        }

        $this->db->executeStatement(
            "UPDATE payments SET status = 'refunded', updated_at = now() WHERE id = :id AND status = 'refund_pending'",
            ['id' => $paymentId],
        );
        $this->logger->info('Payment refunded.', ['paymentId' => $paymentId]);

        return true;
    }

    /** Retries refunds left pending (oldest attempt first). Returns how many succeeded. */
    public function retryPending(): int
    {
        $ids = $this->db->fetchFirstColumn(
            "SELECT id FROM payments WHERE status = 'refund_pending' AND updated_at < now() - interval '5 seconds'
              ORDER BY updated_at LIMIT ".self::RETRY_BATCH,
        );

        return \count(array_filter($ids, fn ($id): bool => $this->refund((string) $id)));
    }
}
