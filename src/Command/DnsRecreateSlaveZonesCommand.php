<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\NsGroupService;
use App\Service\ZoneService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Manual ops tool: delete and recreate every slave zone on an NS group's
 * servers so they carry the correct master IP. Targeted recovery for when a
 * group's `master_server_ip` changed or slaves drifted; narrower than
 * `app:dns:reconcile-group`, which also rebuilds records and prunes orphans.
 * Requires the group slug and prompts for confirmation (it is destructive on
 * the slave side).
 *
 * Not scheduled (no crontab entry) – operator-run after an NS-group master-IP
 * change.
 *
 * @see ZoneService    recreateSlaveZonesForGroup()
 * @see NsGroupService getGroupBySlug()
 */
#[AsCommand(
    name: 'app:dns:recreate-slave-zones',
    description: 'Recreate slave zones on NS group servers with correct master IP',
)]
class DnsRecreateSlaveZonesCommand extends Command
{
    public function __construct(
        private ZoneService $zoneService,
        private NsGroupService $nsGroupService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('ns-group-slug', InputArgument::REQUIRED, 'NS group slug (e.g. "ru", "eu")');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $slug = $input->getArgument('ns-group-slug');
        $group = $this->nsGroupService->getGroupBySlug($slug);

        if ($group === null) {
            $io->error(sprintf('NS group "%s" not found.', $slug));

            return Command::FAILURE;
        }

        $masterIp = $group['master_server_ip'] ?? '';

        if ($masterIp === '') {
            $io->error('NS group has no master_server_ip configured. Set it in Admin > NS Groups first.');

            return Command::FAILURE;
        }

        $io->title(sprintf('Recreating slave zones for NS group "%s"', $group['name']));
        $io->writeln(sprintf('Master server IP: %s', $masterIp));

        if (!$io->confirm('This will delete and recreate all slave zones on the group servers. Continue?')) {
            return Command::SUCCESS;
        }

        try {
            $stats = $this->zoneService->recreateSlaveZonesForGroup(
                (int) $group['id'],
                function (string $domain, string $server, string $status, ?string $error) use ($io): void {
                    if ($status === 'ok') {
                        $io->writeln(sprintf('  <info>[OK]</info>    %s -> %s', $domain, $server));
                    } else {
                        $io->writeln(sprintf('  <error>[FAIL]</error>  %s -> %s: %s', $domain, $server, $error));
                    }
                }
            );
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->newLine();
        $io->writeln(sprintf('Total zones: %d', $stats['total']));
        $io->writeln(sprintf('Fixed: %d', $stats['fixed']));
        $io->writeln(sprintf('Failed: %d', $stats['failed']));

        if ($stats['failed'] > 0) {
            $io->warning('Some zones failed to recreate. Check the output above.');

            return Command::FAILURE;
        }

        $io->success('All slave zones recreated successfully.');

        return Command::SUCCESS;
    }
}
