<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\NsGroupServerRepository;
use App\Repository\UserDomainRepository;
use App\Repository\UserRepository;
use App\Repository\ZoneNsGroupMigrationRepository;
use App\Service\EmailService;
use App\Service\NotificationService;
use App\Service\NsServerService;
use App\Service\SettingsService;
use App\Service\ZoneService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Zone lifecycle cron, three steps. Step 1 marks `suspended` zones older than
 * `zone.delete_dns_after_days` as `pending_delete` (their DNS is removed from
 * PowerDNS); step 2 purges `pending_delete` zones older than
 * `zone.delete_data_after_days` from the database. Both walk the zones of
 * suspended accounts through the grace-to-deletion funnel, notify admins, and
 * email the affected customer the list of removed domains.
 *
 * Step 3 is unrelated to suspension: it drains the NS-group migrations whose
 * grace period has elapsed, removing a moved zone's copies from the group it
 * left once the customer has had time to update the delegation at their
 * registrar. A tracking row is closed only when the drain cleared every server
 * it asked about – one that could not be reached leaves the row open and due
 * again tomorrow, and the run reports how many were left that way. It lives here
 * rather than in a command of its own so the schedule gains no fourth daily
 * entry (and two already-drifted crontabs gain none).
 *
 * Scheduled daily at 03:00 UTC (`app:zone:lifecycle`, see
 * docker/php/crontab.prod). Lock-guarded (LockableTrait); takes
 * "now" from ClockInterface, so the dev simulated clock drives the drain too.
 * `--dry-run` reports the candidates of all three steps without changing
 * anything. The two cut-off windows are settings, defaulting to 7 and 0
 * days; the drain grace period is deliberately not a setting
 * ({@see ZoneService::changeNsGroup()}).
 *
 * @see ZoneService                      markZonesForDeletion() / purgeZones()
 * @see SettingsService                  the two retention windows
 * @see UserDomainRepository             findByStatus() candidate selection
 * @see ZoneNsGroupMigrationRepository   the due NS-group drains
 * @see NsServerService                  removeZoneFromGroupServers() – the drain primitive
 */
#[AsCommand(
    name: 'app:zone:lifecycle',
    description: 'Process zone lifecycle: suspended → pending_delete → delete from DB',
)]
class ZoneLifecycleCommand extends Command
{
    use LockableTrait;

    public function __construct(
        private UserDomainRepository $userDomainRepository,
        private UserRepository $userRepository,
        private ZoneService $zoneService,
        private SettingsService $settingsService,
        private NotificationService $notificationService,
        private EmailService $emailService,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private ClockInterface $clock,
        private ZoneNsGroupMigrationRepository $migrationRepository,
        private NsServerService $nsServerService,
        private NsGroupServerRepository $nsGroupServerRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be processed without actually changing anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->lock()) {
            $io->warning('The command is already running in another process.');

            return Command::SUCCESS;
        }

        try {
            $dryRun = $input->getOption('dry-run');
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));

            if ($dryRun) {
                $io->note('Dry run mode – no changes will be made.');
            }

            // Step 1: suspended → pending_delete (remove DNS from PowerDNS)
            $deleteDnsAfterDays = (int) $this->settingsService->get('zone.delete_dns_after_days', '7');
            $suspendedCutoff = $now->modify(sprintf('-%d days', $deleteDnsAfterDays))->format('Y-m-d H:i:s');
            $suspendedZones = $this->userDomainRepository->findByStatus('suspended', $suspendedCutoff);

            $io->writeln(sprintf('Found %d suspended zone(s) eligible for DNS removal (after %d days).', count($suspendedZones), $deleteDnsAfterDays));

            $markedCount = 0;
            if (!$dryRun && $suspendedZones !== []) {
                $zoneIds = array_map(fn(array $z): int => (int) $z['id'], $suspendedZones);
                $markedCount = $this->zoneService->markZonesForDeletion($zoneIds);

                foreach ($suspendedZones as $zone) {
                    $this->notificationService->notifyAdmins(
                        'dns',
                        $this->translator->trans('notification.admin.zone_pending_delete_title'),
                        $this->translator->trans('notification.admin.zone_pending_delete_message', [
                            '%domain%' => $zone['domain_name'],
                        ]),
                    );
                }

                // Notify each affected customer once, with the full list of removed zones
                $this->sendZonesRemovedEmails($suspendedZones);
            } elseif ($dryRun) {
                foreach ($suspendedZones as $zone) {
                    $io->writeln(sprintf('  [dry-run] Would mark for deletion: %s (id: %d)', $zone['domain_name'], $zone['id']));
                }
                $markedCount = count($suspendedZones);
            }

            $io->writeln(sprintf('Marked %d zone(s) as pending_delete.', $markedCount));

            // Step 2: pending_delete → delete from DB
            $deleteDataAfterDays = (int) $this->settingsService->get('zone.delete_data_after_days', '0');
            $pendingDeleteCutoff = $now->modify(sprintf('-%d days', $deleteDataAfterDays))->format('Y-m-d H:i:s');
            $pendingDeleteZones = $this->userDomainRepository->findByStatus('pending_delete', $pendingDeleteCutoff);

            $io->writeln(sprintf('Found %d pending_delete zone(s) eligible for data removal (after %d days).', count($pendingDeleteZones), $deleteDataAfterDays));

            $purgedCount = 0;
            if (!$dryRun && $pendingDeleteZones !== []) {
                $zoneIds = array_map(fn(array $z): int => (int) $z['id'], $pendingDeleteZones);
                $purgedCount = $this->zoneService->purgeZones($zoneIds);

                foreach ($pendingDeleteZones as $zone) {
                    $this->notificationService->notifyAdmins(
                        'dns',
                        $this->translator->trans('notification.admin.zone_purged_title'),
                        $this->translator->trans('notification.admin.zone_purged_message', [
                            '%domain%' => $zone['domain_name'],
                        ]),
                    );
                }
            } elseif ($dryRun) {
                foreach ($pendingDeleteZones as $zone) {
                    $io->writeln(sprintf('  [dry-run] Would purge: %s (id: %d)', $zone['domain_name'], $zone['id']));
                }
                $purgedCount = count($pendingDeleteZones);
            }

            $io->writeln(sprintf('Purged %d zone(s) from database.', $purgedCount));

            // Step 3: drain the NS-group migrations past their grace period
            $drain = $this->drainDueNsGroupMigrations($io, $now->format('Y-m-d H:i:s'), $dryRun);

            $this->logger->info('Zone lifecycle process completed.', [
                'marked_pending_delete' => $markedCount,
                'purged_from_db' => $purgedCount,
                'ns_group_migrations_drained' => $drain['drained'],
                'ns_group_migrations_incomplete' => $drain['incomplete'],
                'dry_run' => $dryRun,
            ]);

            $io->success(sprintf(
                'Zone lifecycle: %d marked for deletion, %d purged, %d NS group migration(s) drained%s.%s',
                $markedCount,
                $purgedCount,
                $drain['drained'],
                $drain['incomplete'] > 0 ? sprintf(', %d still open', $drain['incomplete']) : '',
                $dryRun ? ' (dry run)' : ''
            ));

            return Command::SUCCESS;
        } finally {
            $this->release();
        }
    }

    /**
     * Remove the copies a moved zone left on its previous NS group, for every
     * tracking row whose `drain_after` has passed. The current group's member
     * servers are excluded, because two groups may share members and such a
     * server still has to answer for the zone.
     *
     * **A row is closed only when the drain cleared every server it asked
     * about.** The removal primitive is non-fatal per server – an unreachable
     * nameserver is logged, skipped and reported in the `failed` count – so
     * stamping `drained_at` regardless would retire the row while that server
     * kept answering authoritatively for a zone that no longer lists it, with
     * nothing left to bring anyone back. Left open, the row is due again on the
     * next nightly run and the drain completes by itself the moment the server
     * (or the operator) comes back. There is deliberately no attempt bound: a
     * permanently dead nameserver keeps one visible warning per night, which is
     * the honest state, and the alternative – giving up after N tries – is the
     * very defect this avoids, only later and quieter.
     *
     * Each row is additionally isolated in its own try/catch, so an unexpected
     * throw cannot stall the rest of the nightly run either.
     *
     * @param string $now UTC datetime string (`Y-m-d H:i:s`), from ClockInterface
     * @return array{drained: int, incomplete: int} `drained` = rows closed (or
     *         that would be, on a dry run); `incomplete` = rows left open
     *         because a server could not be reached
     */
    private function drainDueNsGroupMigrations(SymfonyStyle $io, string $now, bool $dryRun): array
    {
        $due = $this->migrationRepository->findDue($now, 200);

        $io->writeln(sprintf('Found %d NS group migration(s) past their drain date.', count($due)));

        $drained = 0;
        $incomplete = 0;

        foreach ($due as $migration) {
            if ($dryRun) {
                $io->writeln(sprintf(
                    '  [dry-run] Would drain: %s from NS group %d (migration id: %d)',
                    $migration['domain_name'],
                    $migration['old_ns_group_id'],
                    $migration['id'],
                ));
                $drained++;

                continue;
            }

            try {
                $keep = $this->nsGroupServerRepository->findServerIdsByGroupId($migration['new_ns_group_id']);

                $result = $this->nsServerService->removeZoneFromGroupServers(
                    $migration['domain_name'] . '.',
                    $migration['old_ns_group_id'],
                    $keep,
                );

                if ($result['failed'] > 0) {
                    $incomplete++;

                    $io->writeln(sprintf(
                        '  [open] %s: %d server(s) of NS group %d unreachable – left for the next run.',
                        $migration['domain_name'],
                        $result['failed'],
                        $migration['old_ns_group_id'],
                    ));

                    $this->logger->warning('NS group drain incomplete, tracking row left open', [
                        'migration_id' => $migration['id'],
                        'domain' => $migration['domain_name'],
                        'old_ns_group_id' => $migration['old_ns_group_id'],
                        'removed' => $result['removed'],
                        'failed' => $result['failed'],
                    ]);

                    continue;
                }

                $this->migrationRepository->markDrained($migration['id'], $now);
                $drained++;
            } catch (\Throwable $e) {
                $incomplete++;

                $this->logger->error('Failed to drain an NS group migration', [
                    'migration_id' => $migration['id'],
                    'domain' => $migration['domain_name'],
                    'old_ns_group_id' => $migration['old_ns_group_id'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $io->writeln(sprintf('Drained %d NS group migration(s).', $drained));

        if ($incomplete > 0) {
            $io->writeln(sprintf('Left open (a nameserver could not be reached): %d.', $incomplete));
        }

        return ['drained' => $drained, 'incomplete' => $incomplete];
    }

    /**
     * Email each affected customer the list of their zones that were just
     * removed from the name servers.
     *
     * @param list<array<string, mixed>> $zones
     */
    private function sendZonesRemovedEmails(array $zones): void
    {
        $domainsByUser = [];

        foreach ($zones as $zone) {
            if (empty($zone['user_id'])) {
                continue;
            }

            $domainsByUser[(int) $zone['user_id']][] = (string) ($zone['domain_name'] ?? '');
        }

        foreach ($domainsByUser as $userId => $domains) {
            try {
                $user = $this->userRepository->findById($userId);

                if ($user === null) {
                    continue;
                }

                $this->emailService->sendZonesRemovedNotice(
                    $user['email'],
                    $user['name'],
                    $domains,
                    $user['language'] ?? 'en',
                );
            } catch (\Throwable $e) {
                $this->logger->error('Failed to send zones removed email', [
                    'user_id' => $userId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
