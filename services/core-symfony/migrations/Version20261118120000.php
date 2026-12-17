<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Initial schema: events, seats, orders, tickets, processed_messages.
 * New tables only, so plain CREATE INDEX (no CONCURRENTLY) is safe.
 */
final class Version20261118120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create events, seats, orders, tickets and processed_messages (consumer idempotency) tables';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform,
            'This migration targets PostgreSQL only.',
        );

        // ---------------------------------------------------------------- events
        $this->addSql(<<<'SQL'
            CREATE TABLE events (
                id UUID NOT NULL,
                title VARCHAR(255) NOT NULL,
                venue VARCHAR(255) NOT NULL,
                starts_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                currency CHAR(3) NOT NULL,
                status VARCHAR(16) NOT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT chk_events_status CHECK (status IN ('draft', 'on_sale', 'closed', 'cancelled'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_events_status_starts_at ON events (status, starts_at)');

        // ----------------------------------------------------------------- seats
        $this->addSql(<<<'SQL'
            CREATE TABLE seats (
                id UUID NOT NULL,
                event_id UUID NOT NULL,
                section VARCHAR(32) NOT NULL,
                row_label VARCHAR(8) NOT NULL,
                number INT NOT NULL,
                price_cents INT NOT NULL,
                status VARCHAR(16) NOT NULL,
                reserved_by VARCHAR(64) DEFAULT NULL,
                reserved_until TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id),
                CONSTRAINT chk_seats_status CHECK (status IN ('available', 'reserved', 'sold')),
                CONSTRAINT chk_seats_price CHECK (price_cents >= 0),
                CONSTRAINT chk_seats_reservation CHECK (
                    status <> 'reserved' OR (reserved_by IS NOT NULL AND reserved_until IS NOT NULL)
                )
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_seats_event_position ON seats (event_id, section, row_label, number)');
        // Seat-map reads: WHERE event_id = ? [AND status = ?]
        $this->addSql('CREATE INDEX idx_seats_event_status ON seats (event_id, status)');
        $this->addSql('ALTER TABLE seats ADD CONSTRAINT fk_seats_event FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE RESTRICT');

        // ---------------------------------------------------------------- orders
        $this->addSql(<<<'SQL'
            CREATE TABLE orders (
                id UUID NOT NULL,
                event_id UUID NOT NULL,
                user_id VARCHAR(64) NOT NULL,
                status VARCHAR(16) NOT NULL,
                total_cents INT NOT NULL,
                currency CHAR(3) NOT NULL,
                expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                paid_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT chk_orders_status CHECK (status IN ('awaiting_payment', 'paid', 'expired', 'cancelled')),
                CONSTRAINT chk_orders_total CHECK (total_cents >= 0)
            )
            SQL);
        // One basket per user per event; target of INSERT ... ON CONFLICT in the consumer.
        $this->addSql("CREATE UNIQUE INDEX uniq_orders_awaiting_user_event ON orders (user_id, event_id) WHERE (status = 'awaiting_payment')");
        $this->addSql('CREATE INDEX idx_orders_event ON orders (event_id)');
        $this->addSql('CREATE INDEX idx_orders_user_created ON orders (user_id, created_at)');
        // Expiry sweeper: WHERE status = 'awaiting_payment' AND expires_at < now()
        $this->addSql("CREATE INDEX idx_orders_awaiting_expires ON orders (expires_at) WHERE (status = 'awaiting_payment')");
        $this->addSql('ALTER TABLE orders ADD CONSTRAINT fk_orders_event FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE RESTRICT');

        // --------------------------------------------------------------- tickets
        $this->addSql(<<<'SQL'
            CREATE TABLE tickets (
                id UUID NOT NULL,
                order_id UUID NOT NULL,
                seat_id UUID NOT NULL,
                price_cents INT NOT NULL,
                status VARCHAR(16) NOT NULL,
                code VARCHAR(32) DEFAULT NULL,
                issued_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT chk_tickets_status CHECK (status IN ('reserved', 'issued', 'cancelled')),
                CONSTRAINT chk_tickets_price CHECK (price_cents >= 0),
                CONSTRAINT chk_tickets_issued CHECK (status <> 'issued' OR (code IS NOT NULL AND issued_at IS NOT NULL))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_tickets_order ON tickets (order_id)');
        $this->addSql('CREATE INDEX idx_tickets_seat ON tickets (seat_id)');
        // Hard guarantee against double-selling a seat.
        $this->addSql("CREATE UNIQUE INDEX uniq_tickets_active_seat ON tickets (seat_id) WHERE (status <> 'cancelled')");
        $this->addSql('CREATE UNIQUE INDEX uniq_tickets_code ON tickets (code)');
        $this->addSql('ALTER TABLE tickets ADD CONSTRAINT fk_tickets_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE tickets ADD CONSTRAINT fk_tickets_seat FOREIGN KEY (seat_id) REFERENCES seats (id) ON DELETE RESTRICT');

        // ----------------------------------------------------- processed_messages
        $this->addSql(<<<'SQL'
            CREATE TABLE processed_messages (
                message_id UUID NOT NULL,
                message_type VARCHAR(64) NOT NULL,
                processed_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (message_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_processed_messages_processed_at ON processed_messages (processed_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE processed_messages');
        $this->addSql('DROP TABLE tickets');
        $this->addSql('DROP TABLE orders');
        $this->addSql('DROP TABLE seats');
        $this->addSql('DROP TABLE events');
    }
}
