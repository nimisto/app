<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\PdnsConfigService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Writes the AXFR allow-list (active slave NS-server IPs) from the database
 * into the PowerDNS shared-config file so zone transfers to the slaves are
 * permitted. Idempotent: a no-op when the file already matches the DB, and a
 * graceful SUCCESS when the shared volume is not mounted (AXFR then managed via
 * the `PDNS_AXFR_IPS` env var instead).
 *
 * Run once at container boot by docker-entrypoint.sh, and
 * again by the panel whenever NS servers change; safe to run manually. Not in
 * crontab. PowerDNS reloads the rewritten file automatically within ~10s.
 *
 * @see PdnsConfigService getAxfrIps() / syncAxfrIps() / getSyncStatus()
 */
#[AsCommand(
    name: 'app:pdns:sync-axfr',
    description: 'Sync AXFR allowed IPs from NS servers to PowerDNS shared config',
)]
class PdnsSyncAxfrCommand extends Command
{
    public function __construct(
        private PdnsConfigService $pdnsConfigService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $dbIps = $this->pdnsConfigService->getAxfrIps();
        $fileIps = $this->pdnsConfigService->getCurrentFileIps();

        $io->section('Current state');
        $io->writeln(sprintf('DB (active slave servers): %s', $dbIps !== [] ? implode(', ', $dbIps) : '(none)'));
        $io->writeln(sprintf('Shared file:              %s', $fileIps !== null ? implode(', ', $fileIps) : '(not found)'));

        $status = $this->pdnsConfigService->getSyncStatus();

        if ($status === 'unavailable') {
            $io->warning('Shared volume is not mounted. AXFR config is managed via PDNS_AXFR_IPS env var.');

            return Command::SUCCESS;
        }

        if ($status === 'synced') {
            $io->success('Already in sync. No changes needed.');

            return Command::SUCCESS;
        }

        $this->pdnsConfigService->syncAxfrIps();

        $written = $this->pdnsConfigService->getCurrentFileIps();
        $io->writeln('');
        $io->writeln(sprintf('Written to shared file: %s', $written !== null ? implode(', ', $written) : '(error)'));
        $io->success('AXFR config synced. PowerDNS will reload automatically within ~10 seconds.');

        return Command::SUCCESS;
    }
}
