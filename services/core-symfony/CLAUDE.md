# Core Service (PHP / Symfony + PostgreSQL)

## Stack & Commands
- PHP 8.3+, Symfony 7, Doctrine ORM, Symfony Messenger (RabbitMQ), PostgreSQL 16.
- Run tests: php bin/phpunit
- Run migrations: php bin/console doctrine:migrations:migrate --no-interaction

## High-Load Rules
- Concurrency: Use pessimistic locking (LockMode::PESSIMISTIC_WRITE) or atomic SQL updates (UPDATE ... WHERE status = 'reserved') to prevent double charges.
- Queue Workers: Symfony Messenger runs as a long-lived daemon. Prevent memory leaks by calling EntityManager::clear() after each message and enforcing --memory-limit and --time-limit.
- SQL Performance: Avoid N+1 queries and verify EXPLAIN ANALYZE on orders and tickets queries.
- Zero-downtime Migrations: Never drop or rename columns in a single release.
