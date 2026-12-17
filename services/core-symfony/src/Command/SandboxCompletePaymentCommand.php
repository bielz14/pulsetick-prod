<?php

declare(strict_types=1);

namespace App\Command;

use App\Controller\PaymentWebhookController;
use App\Payment\SandboxPaymentProvider;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Plays the sandbox PSP: sends a signed webhook for a payment through the real
 * webhook endpoint code (signature check included).
 *
 *   php bin/console app:payments:sandbox-complete <paymentId> succeeded
 *   php bin/console app:payments:sandbox-complete <paymentId> failed --reason="card declined"
 *   ... --amount=100   (simulate a capture of a different amount -> refund)
 */
#[AsCommand(name: 'app:payments:sandbox-complete', description: 'Sandbox PSP: report a payment as succeeded or failed (signed webhook)')]
final class SandboxCompletePaymentCommand extends Command
{
    public function __construct(
        private readonly Connection $db,
        private readonly SandboxPaymentProvider $sandbox,
        private readonly PaymentWebhookController $webhook,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('paymentId', InputArgument::REQUIRED, 'payments.id')
            ->addArgument('status', InputArgument::REQUIRED, 'succeeded | failed')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Failure reason (status failed)')
            ->addOption('amount', null, InputOption::VALUE_REQUIRED, 'Captured amount in cents (default: the requested amount)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $status = (string) $input->getArgument('status');
        if (!\in_array($status, ['succeeded', 'failed'], true)) {
            $output->writeln('<error>status must be "succeeded" or "failed"</error>');

            return Command::INVALID;
        }

        $payment = $this->db->fetchAssociative(
            'SELECT provider, provider_payment_id, amount_cents, currency FROM payments WHERE id = :id',
            ['id' => (string) $input->getArgument('paymentId')],
        );
        if (false === $payment || SandboxPaymentProvider::NAME !== $payment['provider'] || null === $payment['provider_payment_id']) {
            $output->writeln('<error>No sandbox payment with this id.</error>');

            return Command::FAILURE;
        }

        $amount = null !== $input->getOption('amount') ? (int) $input->getOption('amount') : (int) $payment['amount_cents'];
        $webhook = $this->sandbox->buildWebhook(
            (string) $payment['provider_payment_id'],
            'succeeded' === $status,
            $amount,
            (string) $payment['currency'],
            $input->getOption('reason'),
        );

        $request = Request::create('/api/payments/webhook/sandbox', 'POST', content: $webhook['body']);
        $request->headers->set(SandboxPaymentProvider::SIGNATURE_HEADER, $webhook['signatureHeader']);
        $response = ($this->webhook)(SandboxPaymentProvider::NAME, $request);

        $output->writeln(sprintf('HTTP %d %s', $response->getStatusCode(), $response->getContent()));

        return $response->isSuccessful() ? Command::SUCCESS : Command::FAILURE;
    }
}
