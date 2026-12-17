<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\RunMaintenance;
use App\Service\ReservationJanitor;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class RunMaintenanceHandler
{
    public function __construct(
        private readonly ReservationJanitor $janitor,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'cache.login_throttling')]
        private readonly CacheItemPoolInterface $loginThrottling,
    ) {
    }

    public function __invoke(RunMaintenance $tick): void
    {
        $report = $this->janitor->run();

        // Anything found here was missed by booking-node's SeatReleased: worth a warning.
        $missed = $report->expiredOrders + $report->releasedSeats;
        $this->logger->log($missed > 0 ? 'warning' : 'debug', 'Reservation maintenance done.', $report->toArray());

        // Expired login throttling counters (PostgreSQL cache_items) are not removed by reads.
        if ($this->loginThrottling instanceof PruneableInterface) {
            $this->loginThrottling->prune();
        }
    }
}
