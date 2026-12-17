<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\SalesOpener;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Open sales (draft -> on_sale) and announce SalesOpened with the seats that
 * are already sold:
 *   php bin/console app:sales:open <concertId> [<concertId>...]
 *
 * On a concert that is already on sale it re-announces it (idempotent for
 * booking-node and realtime-node). One-time backfill / resync after a Redis
 * data loss for every concert on sale:
 *   php bin/console app:sales:open --all-on-sale
 */
#[AsCommand(name: 'app:sales:open', description: 'Put concerts on sale and announce already sold seats (SalesOpened)')]
final class OpenSalesCommand extends Command
{
    public function __construct(private readonly SalesOpener $opener)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('concertIds', InputArgument::IS_ARRAY, 'Concert (events.id) UUIDs')
            ->addOption('all-on-sale', null, InputOption::VALUE_NONE, 'Re-announce every concert currently on sale (backfill)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var list<string> $ids */
        $ids = $input->getArgument('concertIds');
        if ($input->getOption('all-on-sale')) {
            $ids = array_values(array_unique([...$ids, ...$this->opener->onSaleConcertIds()]));
        }
        if ([] === $ids) {
            $output->writeln('<error>Give concert ids or --all-on-sale.</error>');

            return Command::INVALID;
        }

        $failed = 0;
        foreach ($ids as $id) {
            $result = $this->opener->open($id);
            switch ($result['outcome']) {
                case SalesOpener::OPENED:
                case SalesOpener::REANNOUNCED:
                    $output->writeln(sprintf('%s: %s, %d sold seat(s) announced', $id, $result['outcome'], $result['soldSeats']));
                    break;
                case SalesOpener::NOT_FOUND:
                    $output->writeln(sprintf('<error>%s: no such concert</error>', $id));
                    ++$failed;
                    break;
                default:
                    $output->writeln(sprintf('<error>%s: cannot be opened (status %s, or its sales already closed / it started)</error>', $id, $result['status']));
                    ++$failed;
            }
        }

        return 0 === $failed ? Command::SUCCESS : Command::FAILURE;
    }
}
