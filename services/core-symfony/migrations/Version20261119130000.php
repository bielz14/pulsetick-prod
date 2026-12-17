<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Seat coordinates on the hall plan (seat centre, viewBox units) for
 * GET /api/events/{id}/hall.
 *
 * NOT NULL DEFAULT 0 rather than plain INT:
 *   - PostgreSQL >= 11 stores a constant default in the catalog, so this is a
 *     metadata-only change — no table rewrite, no long lock on seats;
 *   - code of the previous release that inserts seats without x / y keeps
 *     working during a rolling deploy (zero-downtime rule);
 *   - it matches the non-nullable int in App\Entity\Seat.
 */
final class Version20261119130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add seats.x / seats.y (hall plan coordinates)';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform,
            'This migration targets PostgreSQL only.',
        );

        $this->addSql('ALTER TABLE seats ADD x INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE seats ADD y INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE seats DROP x');
        $this->addSql('ALTER TABLE seats DROP y');
    }
}
