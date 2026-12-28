<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\ApiRequestLogRepository;
use App\Repository\LoginAttemptRepository;
use App\Repository\PasswordResetRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Retention cleanup cron: prunes rows past their retention window from the
 * ephemeral auth/log tables that have no other GC path – `login_attempts`,
 * `password_resets` (expired tokens) and `api_request_logs`. Without this each
 * table grows unbounded; `api_request_logs` in particular accumulates fast on a
 * busy API.
 * Lock-guarded (LockableTrait).
 *
 * Scheduled daily at 04:15 UTC (see docker/php/crontab.prod).
 *
 * @see LoginAttemptRepository deleteOlderThan()
 * @see PasswordResetRepository deleteExpired()
 * @see ApiRequestLogRepository deleteOlderThan()
 */
#[AsCommand(
    name: 'app:retention:cleanup',
    description: 'Purge expired auth and API-log rows past their retention window',
)]
class RetentionCleanupCommand extends Command
{
    use LockableTrait;

    public function __construct(
        private LoginAttemptRepository $loginAttemptRepository,
        private PasswordResetRepository $passwordResetRepository,
        private ApiRequestLogRepository $apiRequestLogRepository,
        private LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('login-days', null, InputOption::VALUE_REQUIRED, 'Delete login attempts older than N days', '30');
        $this->addOption('api-days', null, InputOption::VALUE_REQUIRED, 'Delete API request logs older than N days', '90');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->lock()) {
            $io->warning('Command is already running.');

            return Command::SUCCESS;
        }

        $loginDays = max(1, (int) $input->getOption('login-days'));
        $apiDays = max(1, (int) $input->getOption('api-days'));
        $apiCutoff = (new \DateTimeImmutable("-{$apiDays} days", new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        try {
            $loginDeleted = $this->loginAttemptRepository->deleteOlderThan($loginDays);
            $this->passwordResetRepository->deleteExpired();
            $apiDeleted = $this->apiRequestLogRepository->deleteOlderThan($apiCutoff);

            $this->logger->info('Retention cleanup complete.', [
                'login_attempts_deleted' => $loginDeleted,
                'api_request_logs_deleted' => $apiDeleted,
            ]);
            $io->success(sprintf(
                'Deleted %d login attempt(s) and %d API log row(s); expired password resets pruned.',
                $loginDeleted,
                $apiDeleted,
            ));

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->logger->error('Retention cleanup failed: {error}', ['error' => $e->getMessage()]);
            $io->error('Retention cleanup failed: ' . $e->getMessage());

            return Command::FAILURE;
        } finally {
            $this->release();
        }
    }
}
