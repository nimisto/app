<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\DnsProblemRepository;
use App\Service\DnsHealthService;
use App\Service\EmailService;
use App\Service\NotificationService;
use App\Service\PowerDnsClient;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * DNS health-check cron: verifies PowerDNS reachability, then runs the
 * per-zone consistency checks (SOA, NS, DNSSEC chain) over all active zones
 * (or one with `--zone`), recording open problems in `dns_problems`. Admin
 * alerting is edge-triggered: with `--notify` it raises an in-app
 * notification + alert email only for problems not yet flagged
 * (`notified_at IS NULL`), so the 30-minute cron does not re-spam a problem
 * that is still open from an earlier run.
 *
 * Scheduled every 30 minutes with `--notify` (`app:dns:health-check`, see
 * docker/php/crontab.prod). In dev the alert email is muted
 * unless `DEV_DNS_ALERT_EMAIL=1` (the in-app notification always fires). Exit
 * FAILURE when problems remain or PowerDNS is unreachable.
 *
 * @see DnsHealthService       checkAllZones() / checkZone() (the actual checks)
 * @see DnsProblemRepository   findUnnotified() / markNotified() edge-trigger
 * @see PowerDnsClient         reachability probe
 */
#[AsCommand(
    name: 'app:dns:health-check',
    description: 'Check DNS health: zone consistency, SOA validation, NS reachability, DNSSEC chain',
)]
class DnsHealthCheckCommand extends Command
{
    public function __construct(
        private DnsHealthService $dnsHealthService,
        private DnsProblemRepository $dnsProblemRepository,
        private PowerDnsClient $powerDnsClient,
        private Connection $connection,
        private NotificationService $notificationService,
        private EmailService $emailService,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        #[Autowire('%kernel.environment%')]
        private string $appEnv,
        #[Autowire('%env(bool:DEV_DNS_ALERT_EMAIL)%')]
        private bool $devDnsAlertEmail,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('zone', 'z', InputOption::VALUE_REQUIRED, 'Check a specific zone by domain name')
            ->addOption('notify', null, InputOption::VALUE_NONE, 'Raise admin alerts (in-app + email to the alerts address) when problems are found (for cron runs)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $notify = (bool) $input->getOption('notify');
        $locale = $this->emailService->alertLocale();

        // Check PowerDNS reachability first
        try {
            $serverInfo = $this->powerDnsClient->getServerInfo();
            $io->writeln(sprintf(
                'PowerDNS server: %s (version %s)',
                $serverInfo['id'] ?? 'localhost',
                $serverInfo['version'] ?? 'unknown'
            ));
        } catch (\Throwable $e) {
            $io->error('PowerDNS server unreachable: ' . $e->getMessage());
            $this->logger->critical('DNS health check: PowerDNS unreachable.', [
                'error' => $e->getMessage(),
            ]);

            if ($notify) {
                $this->notificationService->notifyAdmins(
                    'dns',
                    $this->translator->trans('notification.admin.powerdns_unreachable_title', [], null, $locale),
                    $this->translator->trans('notification.admin.powerdns_unreachable_message', [], null, $locale),
                );
                $this->sendAlert(
                    1,
                    $this->translator->trans('email.dns_health.powerdns_unreachable_label', [], 'emails', $locale),
                    [$e->getMessage()],
                    $locale,
                    $io,
                );
            }

            return Command::FAILURE;
        }

        $zoneName = $input->getOption('zone');

        if ($zoneName !== null) {
            $results = $this->checkSingleZone($zoneName, $io);
        } else {
            $results = $this->dnsHealthService->checkAllZones();
            $io->writeln(sprintf('Checked %d zone(s).', $results['checked']));
        }

        $io->writeln(sprintf('Problems found: %d', $results['problems_found']));
        $io->writeln(sprintf('Problems auto-resolved: %d', $results['problems_resolved']));

        $this->logger->info('DNS health check completed.', $results);

        // Edge-triggered admin alerting. We notify only about problems that have
        // not been alerted on yet (notified_at IS NULL); a problem still open
        // from an earlier run already carries notified_at and is skipped. This is
        // what stops the 30-minute cron from re-sending the same "DNS check"
        // email and re-raising the same in-app notification when nothing new
        // happened. Problems are stamped only after the alert is dispatched.
        $newProblems = $notify ? $this->dnsProblemRepository->findUnnotified() : [];

        if ($newProblems !== []) {
            $count = count($newProblems);

            $this->notificationService->notifyAdmins(
                'dns',
                $this->translator->trans('notification.admin.dns_problems_title', [], null, $locale),
                $this->translator->trans('notification.admin.dns_problems_message', [
                    '%count%' => (string) $count,
                ], null, $locale),
            );
            $this->sendAlert(
                $count,
                $this->translator->trans('email.dns_health.zone_problems_label', [], 'emails', $locale),
                $this->describeProblems($newProblems),
                $locale,
                $io,
            );

            $this->dnsProblemRepository->markNotified(
                array_map(static fn (array $problem): int => (int) $problem['id'], $newProblems),
                (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
            );

            $io->writeln(sprintf('Alerted on %d new problem(s).', $count));
        } elseif ($notify && $results['problems_found'] > 0) {
            $io->note('All current problems were already alerted on an earlier run – no duplicate notification sent.');
        }

        if ($results['problems_found'] > 0) {
            $io->warning(sprintf('Health check completed with %d problem(s).', $results['problems_found']));

            return Command::FAILURE;
        }

        $io->success('All zones healthy.');

        return Command::SUCCESS;
    }

    /**
     * Turn open DNS problem rows into human-readable alert lines.
     *
     * @param list<array<string, mixed>> $problems
     *
     * @return list<string>
     */
    private function describeProblems(array $problems): array
    {
        $lines = [];

        foreach ($problems as $problem) {
            $details = json_decode((string) ($problem['details'] ?? ''), true);
            $message = \is_array($details) && isset($details['message']) ? (string) $details['message'] : '';

            $lines[] = sprintf(
                '%s – %s [%s]%s',
                $problem['domain_name'],
                $problem['problem_type'],
                $problem['severity'],
                $message !== '' ? ': ' . $message : '',
            );
        }

        return $lines;
    }

    /**
     * @return array{total: int, checked: int, problems_found: int, problems_resolved: int}
     */
    private function checkSingleZone(string $zoneName, SymfonyStyle $io): array
    {
        $zone = $this->connection->fetchAssociative(
            'SELECT id, domain_name, pdns_domain_id, dnssec_enabled, type
             FROM user_domains WHERE domain_name = :name AND status = :status',
            ['name' => $zoneName, 'status' => 'active']
        );

        if ($zone === false) {
            $io->error(sprintf('Zone "%s" not found or not active.', $zoneName));

            return ['total' => 0, 'checked' => 0, 'problems_found' => 0, 'problems_resolved' => 0];
        }

        $io->writeln(sprintf('Checking zone: %s', $zoneName));
        $zoneResults = $this->dnsHealthService->checkZone($zone);

        return [
            'total' => 1,
            'checked' => 1,
            'problems_found' => $zoneResults['problems_found'],
            'problems_resolved' => $zoneResults['problems_resolved'],
        ];
    }

    /**
     * Email the configured alerts address about DNS problems.
     *
     * @param list<string> $lines
     */
    private function sendAlert(int $count, string $itemLabel, array $lines, string $locale, SymfonyStyle $io): void
    {
        // In dev the health check runs from cron every 30 minutes; the alert
        // email is muted by default so it does not spam the inbox. Flip
        // DEV_DNS_ALERT_EMAIL=1 (in .env.local) to receive it while debugging.
        // Production is unaffected – only the 'dev' environment is gated. The
        // in-app admin notification is always raised regardless of this flag.
        if ($this->appEnv === 'dev' && !$this->devDnsAlertEmail) {
            $io->note('DNS alert email suppressed in dev (set DEV_DNS_ALERT_EMAIL=1 to receive it).');
            $this->logger->info('DNS health alert email suppressed in dev.', [
                'flag' => 'DEV_DNS_ALERT_EMAIL',
            ]);

            return;
        }

        $date = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s') . ' UTC';

        try {
            $this->emailService->sendSystemAlert(
                $this->translator->trans('email.dns_health.subject', ['%count%' => (string) $count], 'emails', $locale),
                $this->translator->trans('email.dns_health.heading', [], 'emails', $locale),
                $this->translator->trans('email.dns_health.intro', ['%count%' => (string) $count, '%date%' => $date], 'emails', $locale),
                [['label' => $itemLabel, 'lines' => $lines]],
            );
            $io->writeln('Alert email sent to the configured alerts address.');
        } catch (\Throwable $e) {
            $this->logger->error('Failed to send DNS health alert email.', ['error' => $e->getMessage()]);
            $io->warning('Alert email could not be sent: ' . $e->getMessage());
        }
    }
}
