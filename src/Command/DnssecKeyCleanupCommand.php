<?php

declare(strict_types=1);

namespace App\Command;

use App\Exception\PowerDnsException;
use App\Repository\DnssecRetiredKeyRepository;
use App\Service\DnssecService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Retired DNSSEC key cleanup worker: deletes cryptokeys that a rotation
 * superseded more than `--days` ago (default 7). Each zone with due keys is
 * handed to {@see DnssecService::cleanupRetiredKeys()}, which re-checks the live
 * PowerDNS state before deleting anything (only a key that a newer active key of
 * its type has replaced). A PowerDNS failure on one zone is logged and skipped so
 * the rest still run. Lock-guarded (LockableTrait); `--dry-run` counts without
 * deleting.
 *
 * Scheduled daily at 05:30 UTC in docker/php/crontab.prod. The
 * grace window (default 7 days) dwarfs the DNSKEY/RRSIG/SOA TTLs and the DS TTL of the parent, so a resolver
 * has long stopped using the old key by the time it is removed; the cron must
 * not lower it.
 *
 * @see DnssecService cleanupRetiredKeys()
 * @see DnssecRetiredKeyRepository findZonesWithDueKeys()
 */
#[AsCommand(
    name: 'app:dns:cleanup-dnssec-keys',
    description: 'Delete DNSSEC keys superseded by a rotation past the grace period',
)]
class DnssecKeyCleanupCommand extends Command
{
    use LockableTrait;

    private const DEFAULT_GRACE_DAYS = 7;

    public function __construct(
        private DnssecRetiredKeyRepository $retiredKeyRepository,
        private DnssecService $dnssecService,
        private LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', 'd', InputOption::VALUE_REQUIRED, 'Delete keys retired more than N days ago', (string) self::DEFAULT_GRACE_DAYS);
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report what would be deleted without deleting anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->lock()) {
            $io->warning('Command is already running.');

            return Command::SUCCESS;
        }

        try {
            $days = (int) $input->getOption('days');
            if ($days < 1) {
                $days = self::DEFAULT_GRACE_DAYS;
            }
            $dryRun = (bool) $input->getOption('dry-run');

            $cutoff = (new \DateTimeImmutable("-{$days} days", new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

            $zones = $this->retiredKeyRepository->findZonesWithDueKeys($cutoff);
            if ($zones === []) {
                return Command::SUCCESS;
            }

            $totalDeleted = 0;
            foreach ($zones as $zone) {
                try {
                    $totalDeleted += $this->dnssecService->cleanupRetiredKeys(
                        $zone['user_domain_id'],
                        $zone['pdns_zone_name'],
                        $cutoff,
                        $dryRun,
                    );
                } catch (PowerDnsException $e) {
                    $this->logger->error('DNSSEC key cleanup failed for zone {zone}: {error}', [
                        'zone' => $zone['pdns_zone_name'],
                        'error' => $e->getMessage(),
                    ]);
                    $io->warning(sprintf('Skipped %s: %s', rtrim($zone['pdns_zone_name'], '.'), $e->getMessage()));
                }
            }

            if ($totalDeleted > 0) {
                $verb = $dryRun ? 'Would delete' : 'Deleted';
                $io->success(sprintf('%s %d retired DNSSEC key(s) older than %d days.', $verb, $totalDeleted, $days));
            }

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->logger->error('DNSSEC key cleanup failed: {error}', ['error' => $e->getMessage()]);
            $io->error('Cleanup failed: ' . $e->getMessage());

            return Command::FAILURE;
        } finally {
            $this->release();
        }
    }
}
