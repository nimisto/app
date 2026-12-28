<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\EmailService;
use App\Service\NotificationService;
use App\Service\NsServerService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * NS-server health-check cron: probes every active NS server's PowerDNS API,
 * persists the result (so the admin NS-server list stays current), and, with
 * `--notify`, alerts admins on outages and recoveries. Probing + persistence
 * always run; only the alerting is gated behind `--notify` (quiet on manual
 * runs). An outage alert fires only after ALERT_THRESHOLD (2) consecutive
 * failed probes, filtering single-run blips. Lock-guarded (LockableTrait).
 *
 * Scheduled every 15 minutes with `--notify` (`app:ns-server:health-check`,
 * see docker/php/crontab.prod). Distinct from
 * `app:dns:health-check`, which checks zone-level consistency, not server
 * reachability.
 *
 * @see NsServerService runHealthChecks() (the probe + state transitions)
 * @see EmailService    sendNsServerHealthAlert()
 */
#[AsCommand(
    name: 'app:ns-server:health-check',
    description: 'Probe every active NS server\'s PowerDNS API, store the result, and alert admins on outages',
)]
class NsServerHealthCheckCommand extends Command
{
    use LockableTrait;

    /**
     * Consecutive failed probes before an admin alert is raised. Filters
     * transient single-run blips while still catching a real outage quickly.
     */
    private const ALERT_THRESHOLD = 2;

    public function __construct(
        private NsServerService $nsServerService,
        private NotificationService $notificationService,
        private EmailService $emailService,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('notify', null, InputOption::VALUE_NONE, 'Raise admin alerts (in-app + email to the alerts address) on outages and recoveries (for cron runs)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $notify = (bool) $input->getOption('notify');

        if (!$this->lock()) {
            $io->warning('Another health check is already running.');

            return Command::SUCCESS;
        }

        try {
            // Probing and persistence always run so the admin list stays current;
            // only the alerting is gated behind --notify (quiet on manual runs).
            $events = $this->nsServerService->runHealthChecks(self::ALERT_THRESHOLD);
            $locale = $this->emailService->alertLocale();

            $downNow = [];
            foreach ($events as $event) {
                /** @var array<string, mixed> $server */
                $server = $event['server'];
                $name = (string) ($server['name'] ?? '');
                $hostname = (string) ($server['hostname'] ?? '');

                if ($event['status'] === 'ok') {
                    $io->writeln(sprintf('OK   %s (%s)', $name, $hostname));
                } else {
                    $io->writeln(sprintf(
                        'FAIL %s (%s) – %s [failures: %d]',
                        $name,
                        $hostname,
                        (string) $event['error'],
                        $event['consecutive_failures'],
                    ));
                }

                if ($event['newly_down'] && $notify) {
                    $downNow[] = $event;
                    $this->notificationService->notifyAdmins(
                        'ns_server',
                        $this->translator->trans('notification.admin.ns_server_down_title', ['%name%' => $name], null, $locale),
                        $this->translator->trans('notification.admin.ns_server_down_message', [
                            '%name%' => $name,
                            '%hostname%' => $hostname,
                            '%error%' => (string) $event['error'],
                        ], null, $locale),
                    );
                    $this->logger->critical('NS server PowerDNS unreachable.', [
                        'ns_server_id' => $server['id'] ?? null,
                        'hostname' => $hostname,
                        'error' => $event['error'],
                    ]);
                }

                if ($event['recovered'] && $notify) {
                    $this->notificationService->notifyAdmins(
                        'ns_server',
                        $this->translator->trans('notification.admin.ns_server_recovered_title', ['%name%' => $name], null, $locale),
                        $this->translator->trans('notification.admin.ns_server_recovered_message', [
                            '%name%' => $name,
                            '%hostname%' => $hostname,
                        ], null, $locale),
                    );
                    $this->logger->info('NS server PowerDNS recovered.', [
                        'ns_server_id' => $server['id'] ?? null,
                        'hostname' => $hostname,
                    ]);
                }
            }

            // One consolidated email per run for servers that just crossed the threshold.
            if ($downNow !== []) {
                try {
                    $this->emailService->sendNsServerHealthAlert($downNow);
                } catch (\Throwable $e) {
                    $this->logger->error('Failed to send NS server health alert email.', ['error' => $e->getMessage()]);
                }
            }

            $io->success(sprintf('Checked %d active server(s), %d newly down.', count($events), count($downNow)));

            return Command::SUCCESS;
        } finally {
            $this->release();
        }
    }
}
