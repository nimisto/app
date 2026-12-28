<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\NsGroupService;
use App\Service\ZoneService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Manual ops tool: reconcile an NS group's zones to its current server set
 * after the group membership changes. Rebuilds SOA/NS records, recreates slave
 * zones on the current members, and prunes orphan zones left on ex-members.
 * Takes a single group slug or `--all`; `--dry-run` reports drift without
 * writing. Prompts for confirmation on interactive TTYs before applying.
 *
 * A copy covered by an open NS-group migration is reported as `deferred` and
 * left alone: it belongs to the group a zone has just left and is removed by
 * app:zone:lifecycle once the registrar-delegation grace period elapses.
 *
 * Not scheduled (no crontab entry) – an operator runs it after editing an NS
 * group in the admin panel. The heavy lifting lives in ZoneService; this
 * command is the CLI entry point and progress renderer.
 *
 * @see ZoneService    reconcileGroup() / reconcileAllGroups()
 * @see NsGroupService getGroupBySlug()
 */
#[AsCommand(
    name: 'app:dns:reconcile-group',
    description: 'Reconcile an NS group\'s zones to its current server set: rebuild SOA/NS records, recreate slave zones on members, prune orphan zones on ex-members',
)]
class DnsReconcileGroupCommand extends Command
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
            ->addArgument('ns-group-slug', InputArgument::OPTIONAL, 'NS group slug (e.g. "ru", "eu"). Omit with --all.')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Reconcile every NS group')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report drift without changing anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $dryRun = (bool) $input->getOption('dry-run');
        $all = (bool) $input->getOption('all');
        $slug = $input->getArgument('ns-group-slug');

        if ($all && $slug !== null) {
            $io->error('Pass either a group slug or --all, not both.');

            return Command::FAILURE;
        }

        if (!$all && $slug === null) {
            $io->error('Provide an NS group slug, or use --all.');

            return Command::FAILURE;
        }

        $group = null;

        if (!$all) {
            $group = $this->nsGroupService->getGroupBySlug((string) $slug);

            if ($group === null) {
                $io->error(sprintf('NS group "%s" not found.', $slug));

                return Command::FAILURE;
            }
        }

        $io->title($dryRun ? 'NS reconcile (dry-run)' : 'NS reconcile');

        if (!$dryRun && $input->isInteractive()
            && !$io->confirm('Apply reconcile? This recreates slave zones on members and prunes orphan zones on ex-members.', true)
        ) {
            return Command::SUCCESS;
        }

        $onProgress = function (string $domain, string $server, string $status, ?string $detail) use ($io): void {
            match ($status) {
                'synced' => $io->writeln(sprintf('  <info>[synced]</info>  %s', $domain)),
                'fail' => $io->writeln(sprintf('  <error>[fail]</error>    %s', $domain)),
                'missing' => $io->writeln(sprintf('  <comment>[missing]</comment> %s on %s', $domain, $server)),
                'orphan' => $io->writeln(sprintf('  <comment>[orphan]</comment>  %s on %s%s', $domain, $server, $detail === 'pruned' ? ' (pruned)' : '')),
                // Not an orphan: the zone moved into this group and its copy on
                // the group it left is deliberately kept until the drain is due.
                'deferred' => $io->writeln(sprintf('  <comment>[deferred]</comment> %s on %s (NS group migration in progress)', $domain, $server)),
                default => null,
            };
        };

        try {
            $results = $all
                ? $this->zoneService->reconcileAllGroups($dryRun, $onProgress)
                : [(string) $group['slug'] => $this->zoneService->reconcileGroup((int) $group['id'], $dryRun, $onProgress)];
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $failed = 0;

        foreach ($results as $groupSlug => $stats) {
            $io->section($groupSlug);
            $io->writeln(sprintf('Zones: %d', $stats['total']));

            if ($dryRun) {
                $io->writeln(sprintf('Missing on members: %d', count($stats['missing'])));
                $io->writeln(sprintf('Orphans on ex-members: %d', count($stats['orphans'])));
            } else {
                $io->writeln(sprintf('Synced: %d, failed: %d, orphans pruned: %d', $stats['synced'], $stats['failed'], $stats['pruned']));
                $failed += $stats['failed'];
            }

            // Always reported, in both modes: it is the answer to "why is this
            // copy still on a server that is not a member of the group?".
            if ($stats['deferred'] !== []) {
                $io->writeln(sprintf('Left in place (NS group migration in progress): %d', count($stats['deferred'])));
            }
        }

        if ($failed > 0) {
            $io->warning('Some zones failed to sync. Check the output above.');

            return Command::FAILURE;
        }

        $io->success($dryRun ? 'Drift report complete.' : 'Reconcile complete.');

        return Command::SUCCESS;
    }
}
