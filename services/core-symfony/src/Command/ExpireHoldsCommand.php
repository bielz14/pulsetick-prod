<?php

declare(strict_types=1);

namespace App\Command;

use App\Payment\RefundProcessor;
use App\Service\HoldExpirer;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Long-running loop (docker-compose "core-expirer"):
 *   php bin/console app:holds:expire
 *
 * Every tick (default 200 ms) ends lapsed seat holds; every few seconds it also
 * closes sales of started concerts and retries pending refunds. A tick that
 * finds nothing costs one index-only query (idx_seats_reserved_until).
 * Exits after --time-limit so the container restarts it with a fresh process.
 */
#[AsCommand(name: 'app:holds:expire', description: 'End lapsed seat holds (SeatReleased "expired"), close finished sales, retry refunds')]
final class ExpireHoldsCommand extends Command implements SignalableCommandInterface
{
    private const SLOW_TASKS_EVERY_MS = 5_000;

    private bool $stop = false;

    public function __construct(
        private readonly HoldExpirer $expirer,
        private readonly RefundProcessor $refunds,
        private readonly Connection $db,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('interval-ms', null, InputOption::VALUE_REQUIRED, 'Pause between ticks', '200')
            ->addOption('time-limit', null, InputOption::VALUE_REQUIRED, 'Exit after this many seconds (0 = never)', '3600')
            ->addOption('once', null, InputOption::VALUE_NONE, 'Run a single tick and exit');
    }

    public function getSubscribedSignals(): array
    {
        return [\SIGTERM, \SIGINT];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->stop = true;

        return false; // finish the current tick, then leave the loop
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $intervalUs = max(10, (int) $input->getOption('interval-ms')) * 1000;
        $timeLimit = (int) $input->getOption('time-limit');
        $once = (bool) $input->getOption('once');
        $startedAt = microtime(true);
        $lastSlowTasks = 0.0;

        do {
            try {
                $released = $this->expirer->expireDue();
                if ($released > 0) {
                    $this->logger->info('Seat holds expired.', ['released' => $released]);
                }

                if ($once || (microtime(true) - $lastSlowTasks) * 1000 >= self::SLOW_TASKS_EVERY_MS) {
                    $lastSlowTasks = microtime(true);
                    $closed = $this->expirer->closeSales();
                    if ($closed > 0) {
                        $this->logger->info('Sales closed.', ['concerts' => $closed]);
                    }
                    $this->refunds->retryPending();
                }
            } catch (\Throwable $e) {
                // DB restart / network blip: drop the connection (next query reconnects) and keep going.
                $this->logger->error('Hold expiry tick failed: '.$e->getMessage(), ['exception' => $e]);
                $this->db->close();
                usleep(1_000_000);
            }

            if ($once) {
                break;
            }
            usleep($intervalUs);
        } while (!$this->stop && (0 === $timeLimit || microtime(true) - $startedAt < $timeLimit));

        return Command::SUCCESS;
    }
}
