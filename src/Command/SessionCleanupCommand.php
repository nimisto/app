<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Session cleanup cron: deletes expired rows from the `sessions` table (the
 * Symfony PDO session handler does not garbage-collect them itself). Operates
 * directly on the DBAL Connection with a single DELETE; no service layer.
 *
 * Scheduled daily at 04:00 UTC (`app:session:cleanup`, see
 * docker/php/crontab.prod).
 */
#[AsCommand(
    name: 'app:session:cleanup',
    description: 'Delete expired sessions from the database',
)]
class SessionCleanupCommand extends Command
{
    public function __construct(
        private Connection $connection,
        private LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $now = time();

        $deleted = $this->connection->executeStatement(
            // PdoSessionHandler stores the moment of expiry in `lifetime`, not a duration.
            'DELETE FROM sessions WHERE lifetime < :now',
            ['now' => $now]
        );

        $this->logger->info('Expired sessions cleaned up.', ['deleted' => $deleted]);
        $io->success(sprintf('Deleted %d expired session(s).', $deleted));

        return Command::SUCCESS;
    }
}
