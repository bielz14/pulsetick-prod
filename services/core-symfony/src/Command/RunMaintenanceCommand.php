<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\ReservationJanitor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Manual run of the scheduled sweep (ops, debugging): php bin/console app:maintenance:run */
#[AsCommand(name: 'app:maintenance:run', description: 'Expire overdue orders and seat holds, purge old idempotency records')]
final class RunMaintenanceCommand extends Command
{
    public function __construct(private readonly ReservationJanitor $janitor)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $report = $this->janitor->run();

        (new SymfonyStyle($input, $output))->definitionList(
            ['Expired orders' => $report->expiredOrders],
            ['Released seats' => $report->releasedSeats],
            ['Purged processed_messages' => $report->purgedProcessedMessages],
            ['Purged expired refresh tokens' => $report->purgedRefreshTokens],
        );

        return Command::SUCCESS;
    }
}
