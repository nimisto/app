<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\WebhookDeliveryRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Webhook delivery-record retention worker: deletes `webhook_deliveries` rows
 * older than `--days` (default 30). Lock-guarded (LockableTrait).
 *
 * Scheduled daily at 05:00 UTC in docker/php/crontab.prod
 * (lock-guarded). Prunes delivery records past the retention window so the
 * `webhook_deliveries` table does not grow unbounded.
 *
 * @see WebhookDeliveryRepository deleteOlderThan()
 */
#[AsCommand(
    name: 'app:webhooks:cleanup',
    description: 'Clean old webhook delivery records',
)]
class WebhookCleanupCommand extends Command
{
    use LockableTrait;
    public function __construct(
        private WebhookDeliveryRepository $deliveryRepository,
        private LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', 'd', InputOption::VALUE_REQUIRED, 'Delete deliveries older than N days', '30');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->lock()) {
            $io->warning('Command is already running.');

            return Command::SUCCESS;
        }

        $days = (int) $input->getOption('days');
        if ($days < 1) {
            $days = 30;
        }

        $cutoff = (new \DateTimeImmutable("-{$days} days", new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        try {
            $deleted = $this->deliveryRepository->deleteOlderThan($cutoff);

            if ($deleted > 0) {
                $io->success("Deleted {$deleted} webhook delivery records older than {$days} days.");
            }

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->logger->error('Webhook cleanup failed: {error}', ['error' => $e->getMessage()]);
            $io->error('Cleanup failed: ' . $e->getMessage());

            return Command::FAILURE;
        } finally {
            $this->release();
        }
    }
}
