<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UserDomainRepository;
use App\Service\Dns\IdnNormalizer;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * One-off data-repair command for internationalized (national) domains stored
 * before the IDN-to-ACE storage boundary existed: rewrites any zone whose
 * `domain_name` still holds a raw non-ASCII UTF-8 name to its canonical ACE
 * (punycode) form and re-queues it for sync (`sync_status = pending`), so the
 * `app:dns:sync` worker recreates it in PowerDNS under the ACE name (the raw
 * UTF-8 name is what PowerDNS rejects with HTTP 422).
 *
 * Operational, not a migration: it rewrites data with a side effect (re-queue
 * sync), handles the unique-name collision, supports `--dry-run` / `--limit`,
 * and is safely re-runnable per environment (tech / ru / local). After a row is
 * converted it is pure ASCII and never re-matches the non-ASCII scan, so a
 * second run is a no-op.
 *
 * @see IdnNormalizer IDN -> ACE conversion
 * @see DnsSyncCommand the worker that syncs the re-queued zones
 */
#[AsCommand(
    name: 'app:dns:normalize-idn',
    description: 'Convert non-ASCII stored zone names to ACE and re-queue sync',
)]
class DnsNormalizeIdnCommand extends Command
{
    public function __construct(
        private UserDomainRepository $userDomainRepository,
        private Connection $connection,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List the planned conversions without writing')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Maximum number of rows to convert');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $limitOption = $input->getOption('limit');
        $limit = $limitOption !== null ? max(0, (int) $limitOption) : null;

        // Charset-agnostic scan: fetch every zone's id/name/status and keep the
        // rows whose stored name still holds a non-ASCII byte (raw UTF-8 IDN).
        $rows = $this->connection->fetchAllAssociative('SELECT id, domain_name, sync_status FROM user_domains');
        $nonAscii = array_values(array_filter(
            $rows,
            static fn (array $r): bool => preg_match('/[^\x00-\x7F]/', (string) $r['domain_name']) === 1,
        ));

        if ($nonAscii === []) {
            $io->success('No non-ASCII zone names found; nothing to convert.');

            return Command::SUCCESS;
        }

        $io->writeln(sprintf('Found %d zone(s) with a non-ASCII stored name.', count($nonAscii)));
        if ($dryRun) {
            $io->note('Dry run: no changes will be written.');
        }

        $converted = 0;
        $skipped = 0;

        foreach ($nonAscii as $row) {
            if ($limit !== null && $converted >= $limit) {
                break;
            }

            $id = (int) $row['id'];
            $original = (string) $row['domain_name'];
            $ace = IdnNormalizer::toAscii(mb_strtolower(rtrim($original, '.')));

            if ($ace === null) {
                $io->writeln(sprintf('  <comment>skip</comment> #%d "%s": not a convertible IDN.', $id, $original));
                $skipped++;

                continue;
            }

            // A row already stored under the target ACE name would break the
            // global uniqueness of domain_name; leave the duplicate untouched.
            if ($this->userDomainRepository->existsGlobally($ace)) {
                $io->writeln(sprintf('  <comment>skip</comment> #%d "%s": ACE name "%s" already exists.', $id, $original, $ace));
                $skipped++;

                continue;
            }

            $io->writeln(sprintf('  %s #%d "%s" -> "%s"', $dryRun ? 'would convert' : '<info>convert</info>', $id, $original, $ace));

            if (!$dryRun) {
                $this->connection->executeStatement(
                    "UPDATE user_domains SET domain_name = :ace, sync_status = 'pending', sync_error = NULL, updated_at = :now WHERE id = :id",
                    ['ace' => $ace, 'now' => $this->now(), 'id' => $id],
                );
            }

            $converted++;
        }

        $io->writeln('');
        $io->writeln(sprintf('%s: %d, Skipped: %d', $dryRun ? 'Would convert' : 'Converted', $converted, $skipped));

        if (!$dryRun && $converted > 0) {
            $io->success(sprintf('Re-queued %d zone(s) for sync. Run app:dns:sync to push them to PowerDNS.', $converted));
        }

        return Command::SUCCESS;
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
