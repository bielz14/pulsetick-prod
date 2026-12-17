<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Message\SeatReserved;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Runs real SQL against PostgreSQL (database pulsetick_test):
 *   php bin/console doctrine:database:create --env=test --if-not-exists
 *   php bin/console doctrine:migrations:migrate --env=test --no-interaction
 *   php bin/phpunit --testsuite integration
 *
 * Each test runs inside a transaction that is rolled back, so tests never see
 * each other's rows. Note: now() is the start time of that outer transaction.
 */
abstract class DatabaseTestCase extends KernelTestCase
{
    protected Connection $db;
    protected string $concertId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = static::getContainer()->get(Connection::class);

        try {
            $this->db->executeQuery('SELECT 1 FROM processed_messages LIMIT 1');
        } catch (\Throwable $e) {
            self::markTestSkipped('PostgreSQL test database with migrations is not available: '.$e->getMessage());
        }

        $this->db->beginTransaction();

        $this->concertId = Uuid::v7()->toRfc4122();
        $this->db->executeStatement(
            "INSERT INTO events (id, title, venue, starts_at, currency, status, created_at)
             VALUES (:id, 'Test concert', 'Arena', now() + interval '30 days', 'EUR', 'on_sale', now())",
            ['id' => $this->concertId],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) {
            $this->db->rollBack();
        }

        parent::tearDown();
    }

    protected function seat(int $priceCents = 5000): string
    {
        static $number = 0;
        $id = Uuid::v7()->toRfc4122();
        $this->db->executeStatement(
            "INSERT INTO seats (id, event_id, section, row_label, number, price_cents, status)
             VALUES (:id, :event, 'A', '1', :number, :price, 'available')",
            ['id' => $id, 'event' => $this->concertId, 'number' => ++$number, 'price' => $priceCents],
        );

        return $id;
    }

    protected function reserved(string $seatId, string $userId, string $expiresIn = '+10 minutes'): SeatReserved
    {
        return new SeatReserved(Uuid::v7()->toRfc4122(), $this->concertId, $seatId, $userId, new \DateTimeImmutable($expiresIn));
    }

    /** @return array<string, mixed> */
    protected function seatRow(string $seatId): array
    {
        return $this->db->fetchAssociative('SELECT status, reserved_by FROM seats WHERE id = ?', [$seatId]);
    }

    protected function orderStatus(string $userId): string|false
    {
        return $this->db->fetchOne('SELECT status FROM orders WHERE user_id = ? AND event_id = ? ORDER BY created_at DESC LIMIT 1', [$userId, $this->concertId]);
    }
}
