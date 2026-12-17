<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Payments (provider-neutral) and the sales-closed marker of concerts.
 *
 *   payments              one row per payment attempt; status machine
 *                         pending -> succeeded | failed | refund_pending -> refunded
 *   events.sales_closed_at set when SalesClosed was queued (NULLable: metadata-only change)
 *
 * New table + a NULLable column + indexes on a new table: no rewrite, no long lock.
 */
final class Version20261120100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create payments table, add events.sales_closed_at';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform,
            'This migration targets PostgreSQL only.',
        );

        $this->addSql(<<<'SQL'
            CREATE TABLE payments (
                id UUID NOT NULL,
                order_id UUID NOT NULL,
                user_id VARCHAR(64) NOT NULL,
                idempotency_key VARCHAR(64) NOT NULL,
                provider VARCHAR(32) NOT NULL,
                provider_payment_id VARCHAR(128) DEFAULT NULL,
                confirmation_url TEXT DEFAULT NULL,
                amount_cents INT NOT NULL,
                currency CHAR(3) NOT NULL,
                status VARCHAR(16) NOT NULL,
                failure_reason VARCHAR(255) DEFAULT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT chk_payments_status CHECK (status IN ('pending', 'succeeded', 'failed', 'refund_pending', 'refunded')),
                CONSTRAINT chk_payments_amount CHECK (amount_cents > 0)
            )
            SQL);
        // Idempotency-Key is scoped to the user who sent it.
        $this->addSql('CREATE UNIQUE INDEX uniq_payments_user_key ON payments (user_id, idempotency_key)');
        // Webhooks find the payment by the provider's id.
        $this->addSql('CREATE UNIQUE INDEX uniq_payments_provider_id ON payments (provider, provider_payment_id) WHERE (provider_payment_id IS NOT NULL)');
        // At most one open attempt per order: a second "pay" click reuses it.
        $this->addSql("CREATE UNIQUE INDEX uniq_payments_order_pending ON payments (order_id) WHERE (status = 'pending')");
        $this->addSql('CREATE INDEX idx_payments_order ON payments (order_id)');
        // RefundRetrier: WHERE status = 'refund_pending'
        $this->addSql("CREATE INDEX idx_payments_refund_pending ON payments (updated_at) WHERE (status = 'refund_pending')");
        $this->addSql('ALTER TABLE payments ADD CONSTRAINT fk_payments_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE RESTRICT');

        $this->addSql('ALTER TABLE events ADD sales_closed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE events DROP sales_closed_at');
        $this->addSql('DROP TABLE payments');
    }
}
