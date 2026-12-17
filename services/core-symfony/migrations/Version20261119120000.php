<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Index for ReservationJanitor::releaseOverdueSeats():
 *   WHERE status = 'reserved' AND reserved_until < now() - grace ORDER BY reserved_until
 * Partial: only currently held seats are indexed, so it stays tiny next to the
 * seats table and costs nothing for available/sold rows.
 *
 * CREATE INDEX CONCURRENTLY does not block writes to seats during a live sale,
 * but cannot run inside a transaction, hence isTransactional() = false.
 */
final class Version20261119120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Partial index seats(reserved_until) WHERE status = reserved, for the reservation sweeper';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform,
            'This migration targets PostgreSQL only.',
        );

        // A failed CONCURRENTLY build leaves an INVALID index behind: drop it so a re-run can succeed.
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_seats_reserved_until');
        $this->addSql("CREATE INDEX CONCURRENTLY idx_seats_reserved_until ON seats (reserved_until) WHERE (status = 'reserved')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_seats_reserved_until');
    }
}
