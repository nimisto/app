<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\ZoneService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * DNS sync cron: pushes zones flagged pending-sync to PowerDNS, in batches.
 * The panel/API mark a zone pending when an inline PowerDNS write fails or is
 * deferred; this command is the catch-up worker that drains that queue. Either
 * a bounded batch (`--limit`, default 50) or a single zone (`--zone <id>`).
 * Lock-guarded (LockableTrait) so overlapping ticks do not double-sync.
 *
 * Scheduled every 2 minutes (`app:dns:sync`, see
 * docker/php/crontab.prod). Exit FAILURE if any zone failed to
 * sync.
 *
 * @see ZoneService getZonesPendingSync() / syncZoneToPowerDns()
 */
#[AsCommand(
    name: 'app:dns:sync',
    description: 'Sync pending zones to PowerDNS servers',
)]
class DnsSyncCommand extends Command
{
    use LockableTrait;

    public function __construct(
        private ZoneService $zoneService,
        private LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Maximum number of zones to sync', '50')
            ->addOption('zone', 'z', InputOption::VALUE_REQUIRED, 'Sync a specific zone by ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->lock()) {
            $io->warning('The command is already running in another process.');

            return Command::SUCCESS;
        }

        try {
            $zoneId = $input->getOption('zone');

            if ($zoneId !== null) {
                return $this->syncSingleZone((int) $zoneId, $io);
            }

            return $this->syncPendingZones((int) $input->getOption('limit'), $io);
        } finally {
            $this->release();
        }
    }

    private function syncSingleZone(int $zoneId, SymfonyStyle $io): int
    {
        $zone = $this->zoneService->getZoneById($zoneId);

        if ($zone === null) {
            $io->error(sprintf('Zone with ID %d not found.', $zoneId));

            return Command::FAILURE;
        }

        $io->writeln(sprintf('Syncing zone: %s (ID: %d)', $zone['domain_name'], $zoneId));

        $success = $this->zoneService->syncZoneToPowerDns($zoneId);

        if ($success) {
            $io->success(sprintf('Zone %s synced successfully.', $zone['domain_name']));

            return Command::SUCCESS;
        }

        $io->error(sprintf('Failed to sync zone %s.', $zone['domain_name']));

        return Command::FAILURE;
    }

    private function syncPendingZones(int $limit, SymfonyStyle $io): int
    {
        $pendingZones = $this->zoneService->getZonesPendingSync($limit);

        if ($pendingZones === []) {
            $io->writeln('No zones pending sync.');

            return Command::SUCCESS;
        }

        $io->writeln(sprintf('Found %d zone(s) pending sync.', count($pendingZones)));

        $synced = 0;
        $failed = 0;

        foreach ($pendingZones as $zone) {
            $io->write(sprintf('Syncing %s... ', $zone['domain_name']));

            $success = $this->zoneService->syncZoneToPowerDns((int) $zone['id']);

            if ($success) {
                $io->writeln('<info>OK</info>');
                $synced++;
            } else {
                $io->writeln('<error>FAILED</error>');
                $failed++;
            }
        }

        $this->logger->info('DNS sync completed.', [
            'total' => count($pendingZones),
            'synced' => $synced,
            'failed' => $failed,
        ]);

        $io->writeln('');
        $io->writeln(sprintf('Synced: %d, Failed: %d', $synced, $failed));

        if ($failed > 0) {
            $io->warning('Some zones failed to sync. Check logs for details.');

            return Command::FAILURE;
        }

        $io->success('All pending zones synced successfully.');

        return Command::SUCCESS;
    }
}
