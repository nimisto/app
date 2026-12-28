<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\WebhookDeliveryService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Webhook delivery worker: drains the pending `webhook_deliveries` queue,
 * performing the signed HTTP POST for each due delivery and applying the
 * retry/back-off schedule on failure. Outgoing webhooks are queue-only (the
 * panel/API never deliver inline), so this is the sole production path that
 * actually sends them. Bounded per run by `--batch-size` (default 50, capped
 * 1..500); lock-guarded (LockableTrait).
 *
 * Scheduled every minute in docker/php/crontab.prod
 * (lock-guarded, so overlapping runs no-op). This is the production path that
 * drains the queue; without it outgoing webhooks would never be sent.
 *
 * @see WebhookDeliveryService processDeliveryQueue() (the actual delivery)
 */
#[AsCommand(
    name: 'app:webhooks:deliver',
    description: 'Process pending webhook deliveries',
)]
class WebhookDeliverCommand extends Command
{
    use LockableTrait;

    public function __construct(
        private WebhookDeliveryService $deliveryService,
        private LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('batch-size', 'b', InputOption::VALUE_REQUIRED, 'Number of deliveries to process per run', '50');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->lock()) {
            $io->warning('Command is already running.');

            return Command::SUCCESS;
        }

        $batchSize = (int) $input->getOption('batch-size');
        if ($batchSize < 1 || $batchSize > 500) {
            $batchSize = 50;
        }

        try {
            $stats = $this->deliveryService->processDeliveryQueue($batchSize);

            if ($stats['processed'] > 0) {
                $io->success(sprintf(
                    'Processed %d deliveries: %d delivered, %d failed, %d cancelled',
                    $stats['processed'],
                    $stats['delivered'],
                    $stats['failed'],
                    $stats['cancelled'],
                ));
            }

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->logger->error('Webhook delivery command failed: {error}', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $io->error('Delivery processing failed: ' . $e->getMessage());

            return Command::FAILURE;
        } finally {
            $this->release();
        }
    }
}
