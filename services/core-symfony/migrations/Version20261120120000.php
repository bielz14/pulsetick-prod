<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Component\Cache\Adapter\DoctrineDbalAdapter;

/**
 * cache_items: storage of the "cache.login_throttling" pool (config/packages/cache.yaml).
 * Login attempt counters live in PostgreSQL so every core-symfony server shares them;
 * in a per-container filesystem cache N API servers would allow N x max_attempts.
 * The table definition comes from the adapter itself, so it matches what it queries.
 */
final class Version20261120120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create cache_items (shared login throttling state)';
    }

    public function up(Schema $schema): void
    {
        // configureSchema() returns a NEW schema with the table (it does not modify the
        // one passed in), so its SQL is added explicitly.
        $table = (new DoctrineDbalAdapter($this->connection))
            ->configureSchema(new Schema(), $this->connection, static fn (): bool => true);

        foreach ($table->toSql($this->platform) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE cache_items');
    }
}
