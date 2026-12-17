<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Payment idempotency + Messenger table (transactional outbox and failure transport).
 *
 * orders.payment_idempotency_key is a new NULLable column (metadata-only change, no
 * table rewrite). The index is built on a column that is NULL everywhere, so it is
 * instant; on a big orders table run it as CREATE INDEX CONCURRENTLY outside a transaction.
 *
 * messenger_messages is created here, not by Messenger's auto_setup: the outbox insert
 * runs inside the payment transaction, and auto_setup's CREATE TABLE after a failed
 * INSERT would hit an already aborted PostgreSQL transaction.
 */
final class Version20261119100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add orders.payment_idempotency_key and the messenger_messages table (outbox, failed)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform,
            'This migration targets PostgreSQL only.',
        );

        $this->addSql('ALTER TABLE orders ADD payment_idempotency_key VARCHAR(64) DEFAULT NULL');
        // One Idempotency-Key pays at most one order; repeats of the same key are replays.
        $this->addSql('CREATE UNIQUE INDEX uniq_orders_payment_idempotency_key ON orders (payment_idempotency_key) WHERE (payment_idempotency_key IS NOT NULL)');

        // Same layout as Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection::configureSchema().
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS messenger_messages (
                id BIGSERIAL NOT NULL,
                body TEXT NOT NULL,
                headers TEXT NOT NULL,
                queue_name VARCHAR(190) NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                available_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                delivered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_messenger_messages_queue ON messenger_messages (queue_name, available_at, delivered_at, id)');
        $this->addSql("COMMENT ON COLUMN messenger_messages.created_at IS '(DC2Type:datetime_immutable)'");
        $this->addSql("COMMENT ON COLUMN messenger_messages.available_at IS '(DC2Type:datetime_immutable)'");
        $this->addSql("COMMENT ON COLUMN messenger_messages.delivered_at IS '(DC2Type:datetime_immutable)'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE messenger_messages');
        $this->addSql('DROP INDEX uniq_orders_payment_idempotency_key');
        $this->addSql('ALTER TABLE orders DROP payment_idempotency_key');
    }
}
