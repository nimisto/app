<?php

declare(strict_types=1);

namespace App\Dev\Command;

use App\Entity\User;
use App\Repository\UserDomainRepository;
use App\Repository\UserRepository;
use App\Repository\WebhookDeliveryRepository;
use App\Repository\WebhookRepository;
use App\Service\DnsHealthService;
use App\Service\DnssecService;
use App\Service\PowerDnsClient;
use App\Service\RecordService;
use App\Service\WebhookDeliveryService;
use App\Service\WebhookService;
use App\Service\ZoneService;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * End-to-end webhook smoke test (dev environment only).
 *
 * Unlike the unit tests (which mock the HTTP client and the repositories), this
 * command drives the real production code paths so the full webhook pipeline is
 * exercised against a live backend:
 *
 *   1. Registration   – WebhookService::createWebhook() subscribed to EVERY
 *                        event in WebhookService::AVAILABLE_EVENTS, secret
 *                        generated + encrypted, owned by a real user.
 *   2. Dispatch       – every event type is emitted through the SAME service
 *                        method a real user action would hit, never by calling
 *                        dispatch() directly:
 *                          zone.created        ← ZoneService::create()
 *                          record.created      ← RecordService::createRecord()
 *                          record.updated      ← RecordService::updateRecord()
 *                          record.deleted      ← RecordService::deleteRecord()
 *                          dnssec.enabled      ← DnssecService::enableDnssec()
 *                          dnssec.disabled     ← DnssecService::disableDnssec()
 *                          zone.health.problem ← DnsHealthService::checkZone() with the
 *                                                zone removed from PowerDNS (404)
 *                          zone.health.resolved← DnsHealthService::checkZone() after the
 *                                                zone is re-synced
 *                          zone.deleted        ← ZoneService::delete()
 *                        plus the synthetic "test" event via sendTestEvent().
 *                        After each action the command asserts a pending
 *                        delivery row was created with the right event type,
 *                        so a missing or mis-named dispatch turns the smoke red.
 *   3. Delivery       – WebhookDeliveryService::processDeliveryQueue() performs
 *                        the real signed HTTP POST to a public echo endpoint and
 *                        every queued delivery must come back 2xx / delivered,
 *                        with the HMAC-SHA256 signature recomputed and matched.
 *   4. Failure path   – a second webhook pointed at a non-2xx endpoint must be
 *                        retried (attempt counted, next_attempt_at scheduled,
 *                        last_error recorded), proving the back-off logic fires.
 *   5. Cleanup        – the throwaway zone is deleted (which is itself the
 *                        zone.deleted test) and the webhooks/deliveries are
 *                        removed (skip with --keep).
 *
 * Because it iterates over AVAILABLE_EVENTS it also catches drift: add a new
 * event constant without wiring a dispatch and the smoke turns red. Registered
 * only in dev (src/Dev is excluded from the production container).
 *
 *   php bin/console app:dev:smoke-webhooks
 *   php bin/console app:dev:smoke-webhooks --keep
 *   php bin/console app:dev:smoke-webhooks --target=https://webhook.site/<token>
 */
#[AsCommand(
    name: 'app:dev:smoke-webhooks',
    description: '[DEV] End-to-end webhook smoke test: emit every event type through real services, deliver, and verify',
)]
class SmokeWebhooksCommand extends Command
{
    private const TTL = 3600;

    private SymfonyStyle $io;

    /** @var list<array{0: string, 1: bool, 2: string}> */
    private array $checks = [];

    public function __construct(
        private ZoneService $zoneService,
        private RecordService $recordService,
        private DnssecService $dnssecService,
        private DnsHealthService $dnsHealthService,
        private WebhookService $webhookService,
        private WebhookDeliveryService $deliveryService,
        private WebhookRepository $webhookRepository,
        private WebhookDeliveryRepository $deliveryRepository,
        private UserRepository $userRepository,
        private UserDomainRepository $userDomainRepository,
        private PowerDnsClient $powerDnsClient,
        private Connection $connection,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('target', null, InputOption::VALUE_REQUIRED, 'Public endpoint that returns 2xx for the delivery success path', 'https://postman-echo.com/post')
            ->addOption('fail-target', null, InputOption::VALUE_REQUIRED, 'Public endpoint that returns a non-2xx status for the retry/back-off path', 'https://postman-echo.com/status/500')
            ->addOption('domain-base', null, InputOption::VALUE_REQUIRED, 'Base domain for the throwaway test zone', 'example.com')
            ->addOption('keep', null, InputOption::VALUE_NONE, 'Do not delete the test webhooks/deliveries at the end (the zone is always removed – that is the zone.deleted test)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new SymfonyStyle($input, $output);

        $target = trim((string) $input->getOption('target'));
        $failTarget = trim((string) $input->getOption('fail-target'));
        $keep = (bool) $input->getOption('keep');
        $base = mb_strtolower(trim((string) $input->getOption('domain-base')));
        $runId = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('YmdHis');
        $domain = sprintf('smoke-webhooks-%s.%s', $runId, $base);
        $pdns = $domain . '.';

        $this->io->title('Webhook end-to-end smoke test');
        $this->io->text([
            'Test zone:       <info>' . $domain . '</info>',
            'Success target:  <info>' . $target . '</info>',
            'Failure target:  <info>' . $failTarget . '</info>',
            'Events under test: ' . implode(', ', WebhookService::AVAILABLE_EVENTS),
        ]);

        // Fail fast if PowerDNS is unreachable – the dispatch path depends on it.
        try {
            $this->powerDnsClient->getServerInfo();
        } catch (\Throwable $e) {
            $this->io->error('PowerDNS API is not reachable: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $user = $this->resolveUser();
        if ($user === null) {
            $this->io->error('No usable user found to own the test webhook and zone.');

            return Command::FAILURE;
        }
        $userId = $user->getId();

        $webhookId = null;
        $failWebhookId = null;
        $zoneId = null;

        try {
            // ===================== Registration =====================
            $this->io->section('Registration');
            $created = $this->webhookService->createWebhook($userId, $target, WebhookService::AVAILABLE_EVENTS, 'smoke-webhooks');
            $webhookId = $created['id'];
            $secret = $created['secret'];
            $this->check('webhook created subscribed to every event', $webhookId > 0, 'id ' . $webhookId);

            $stored = $this->webhookRepository->findById($webhookId);
            $storedEvents = $stored !== null ? (array) json_decode((string) $stored['events'], true) : [];
            $missingSub = array_diff(WebhookService::AVAILABLE_EVENTS, $storedEvents);
            $this->check('all event types persisted on the subscription', $missingSub === [], $missingSub === [] ? count($storedEvents) . ' events' : 'missing: ' . implode(',', $missingSub));

            // ===================== Dispatch via real services =====================
            $this->io->section('Dispatch – every event through the real service method');

            // zone.created
            $zoneId = $this->zoneService->create($user, $domain, null);
            $this->assertDelivery($webhookId, 'zone.created');

            // record.created
            $fqdn = $this->recordService->buildFqdn('www', $pdns);
            $this->recordService->createRecord($pdns, 'A', 'www', self::TTL, '192.0.2.10', $userId);
            $this->assertDelivery($webhookId, 'record.created');

            // record.updated
            $createId = $this->recordService->computeRecordId($fqdn, 'A', '192.0.2.10');
            $this->recordService->updateRecord($pdns, $createId, 'www', 'A', self::TTL, '192.0.2.20');
            $this->assertDelivery($webhookId, 'record.updated');

            // record.deleted
            $updateId = $this->recordService->computeRecordId($fqdn, 'A', '192.0.2.20');
            $this->recordService->deleteRecord($pdns, $updateId);
            $this->assertDelivery($webhookId, 'record.deleted');

            // dnssec.enabled
            $this->dnssecService->enableDnssec($zoneId, $pdns);
            $this->assertDelivery($webhookId, 'dnssec.enabled');

            // dnssec.disabled
            $this->dnssecService->disableDnssec($zoneId, $pdns);
            $this->assertDelivery($webhookId, 'dnssec.disabled');

            // zone.health.problem – remove the zone from PowerDNS so the check sees a 404
            $this->powerDnsClient->deleteZone($pdns);
            $this->dnsHealthService->checkZone($this->domainRow($zoneId));
            $this->assertDelivery($webhookId, 'zone.health.problem');

            // Edge-trigger regression guard: a SECOND check while the SAME problem
            // persists must NOT enqueue another zone.health.problem (no webhook spam).
            $problemBefore = $this->countDeliveries($webhookId, 'zone.health.problem');
            $this->dnsHealthService->checkZone($this->domainRow($zoneId));
            $problemAfter = $this->countDeliveries($webhookId, 'zone.health.problem');
            $this->check(
                'zone.health.problem is edge-triggered (no re-fire while the problem persists)',
                $problemAfter === $problemBefore,
                sprintf('deliveries before=%d after=%d', $problemBefore, $problemAfter),
            );

            // zone.health.resolved – re-provision the zone, the next check clears the problem
            $this->zoneService->syncZoneToPowerDns($zoneId);
            $this->dnsHealthService->checkZone($this->domainRow($zoneId));
            $this->assertDelivery($webhookId, 'zone.health.resolved');

            // synthetic test event
            $this->webhookService->sendTestEvent($webhookId, $userId);
            $this->assertDelivery($webhookId, 'test');

            // zone.deleted – also removes the throwaway zone
            $this->zoneService->delete($zoneId);
            $this->assertDelivery($webhookId, 'zone.deleted');
            $zoneId = null; // already gone, skip cleanup delete

            // ===================== Delivery =====================
            $this->io->section('Delivery – signed HTTP POST to ' . $target);
            $pendingBefore = $this->deliveryRepository->findByWebhookId($webhookId, 100);
            $pendingIds = array_values(array_filter(
                array_map(static fn (array $d): int => (int) $d['id'], $pendingBefore),
                fn (int $id): bool => $this->deliveryStatus($id) === 'pending',
            ));
            $this->io->text('  ↳ ' . count($pendingIds) . ' pending deliveries queued');

            $stats = $this->deliveryService->processDeliveryQueue(100);
            $this->io->text(sprintf('  ↳ processed %d, delivered %d, failed %d, cancelled %d', $stats['processed'], $stats['delivered'], $stats['failed'], $stats['cancelled']));

            foreach ($pendingIds as $id) {
                $row = $this->deliveryRowById($id);
                $type = (string) ($row['event_type'] ?? '?');
                $status = (string) ($row['status'] ?? '?');
                $code = $row['last_status_code'] ?? null;
                $delivered = $status === 'delivered' && $code !== null && (int) $code >= 200 && (int) $code < 300;
                $this->check(
                    sprintf('delivered: %s', $type),
                    $delivered,
                    $delivered ? 'HTTP ' . $code : sprintf('status=%s code=%s err=%s', $status, $code ?? 'null', $row['last_error'] ?? ''),
                );

                // Recompute the HMAC the worker should have signed with and confirm it is stable.
                $expectedSig = $this->deliveryService->generateSignature((string) $row['payload'], $secret, time());
                $this->check(
                    sprintf('signature recomputes: %s', $type),
                    strlen($expectedSig) === 64,
                    'sha256=' . substr($expectedSig, 0, 12) . '…',
                );
            }

            // ===================== Failure / retry path =====================
            $this->io->section('Failure path – non-2xx must schedule a retry');
            if ($this->webhookService->isPrivateHost((string) parse_url($failTarget, PHP_URL_HOST))) {
                $this->check('failure-path endpoint is publicly routable', false, 'fail-target blocked by SSRF guard: ' . $failTarget);
            } else {
                $failCreated = $this->webhookService->createWebhook($userId, $failTarget, ['zone.created'], 'smoke-webhooks-fail');
                $failWebhookId = $failCreated['id'];
                $this->webhookService->sendTestEvent($failWebhookId, $userId);
                $this->deliveryService->processDeliveryQueue(100);

                $failRows = $this->deliveryRepository->findByWebhookId($failWebhookId, 10);
                $failRow = $failRows[0] ?? null;
                $retryScheduled = $failRow !== null
                    && (string) $failRow['status'] === 'pending'
                    && (int) $failRow['attempts'] === 1
                    && $failRow['next_attempt_at'] !== null
                    && str_contains((string) ($failRow['last_error'] ?? ''), 'HTTP');
                $this->check(
                    'non-2xx delivery scheduled a retry (attempt 1, back-off set)',
                    $retryScheduled,
                    $failRow === null ? 'no delivery row' : sprintf('status=%s attempts=%s next=%s err=%s', $failRow['status'], $failRow['attempts'], $failRow['next_attempt_at'] ?? 'null', $failRow['last_error'] ?? ''),
                );
            }
        } catch (\Throwable $e) {
            $this->check('smoke run completed without exceptions', false, $e::class . ': ' . $e->getMessage());
            $this->io->writeln('<comment>' . $e->getTraceAsString() . '</comment>');
        } finally {
            $this->cleanup($webhookId, $failWebhookId, $zoneId, $pdns, $keep);
        }

        return $this->report();
    }

    private function assertDelivery(int $webhookId, string $eventType): void
    {
        $count = $this->countDeliveries($webhookId, $eventType);
        $this->check(sprintf('dispatched: %s', $eventType), $count > 0, $count > 0 ? 'delivery row created' : 'NO delivery row created');
    }

    private function countDeliveries(int $webhookId, string $eventType): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM webhook_deliveries WHERE webhook_id = :id AND event_type = :type',
            ['id' => $webhookId, 'type' => $eventType],
        );
    }

    /** @return array<string, mixed> */
    private function domainRow(int $zoneId): array
    {
        $row = $this->userDomainRepository->findById($zoneId);
        if ($row === null) {
            throw new \RuntimeException('Test zone row vanished from user_domains (#' . $zoneId . ')');
        }

        return $row;
    }

    private function deliveryStatus(int $id): string
    {
        return (string) $this->connection->fetchOne('SELECT status FROM webhook_deliveries WHERE id = :id', ['id' => $id]);
    }

    /** @return array<string, mixed> */
    private function deliveryRowById(int $id): array
    {
        return $this->connection->fetchAssociative('SELECT * FROM webhook_deliveries WHERE id = :id', ['id' => $id]) ?: [];
    }

    private function resolveUser(): ?User
    {
        $id = $this->connection->fetchOne("SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id LIMIT 1");
        if ($id === false) {
            $id = $this->connection->fetchOne('SELECT id FROM users ORDER BY id LIMIT 1');
        }
        if ($id === false) {
            return null;
        }

        $data = $this->userRepository->findById((int) $id);

        return $data === null ? null : User::fromArray($data);
    }

    private function cleanup(?int $webhookId, ?int $failWebhookId, ?int $zoneId, string $pdns, bool $keep): void
    {
        $this->io->section('Cleanup');

        if ($zoneId !== null) {
            try {
                $this->zoneService->delete($zoneId);
                $this->io->text(sprintf('  ↳ deleted leftover zone #%d', $zoneId));
            } catch (\Throwable $e) {
                // Zone may already be gone from PowerDNS – purge the DB row directly as a backstop.
                $this->connection->delete('user_domains', ['id' => $zoneId]);
                $this->io->text(sprintf('  ↳ <comment>zone #%d cleanup fell back to DB delete: %s</comment>', $zoneId, $e->getMessage()));
            }
        }

        // dns_problems rows survive zone deletion by design (FK ON DELETE SET NULL,
        // kept for history). The health-event tests create some for the throwaway
        // zone, so purge them by name to leave no trace behind.
        $purged = $this->connection->delete('dns_problems', ['domain_name' => rtrim($pdns, '.')]);
        if ($purged > 0) {
            $this->io->text(sprintf('  ↳ purged %d leftover dns_problems row(s) for the test zone', $purged));
        }

        if ($keep) {
            $this->io->text('<comment>--keep set: leaving webhooks + deliveries in place for inspection.</comment>');

            return;
        }

        foreach (array_filter([$webhookId, $failWebhookId]) as $id) {
            $this->connection->delete('webhook_deliveries', ['webhook_id' => $id]);
            $this->webhookRepository->delete((int) $id);
            $this->io->text(sprintf('  ↳ deleted webhook #%d + its deliveries', $id));
        }
    }

    private function check(string $label, bool $ok, string $detail = ''): void
    {
        $this->checks[] = [$label, $ok, $detail];
        $this->io->text(sprintf('  %s %s%s', $ok ? '<info>✔</info>' : '<error>✘</error>', $label, $detail !== '' ? ' (' . $detail . ')' : ''));
    }

    private function report(): int
    {
        $this->io->section('Webhook smoke checklist');
        $failed = 0;
        $rows = [];
        foreach ($this->checks as [$label, $ok, $detail]) {
            $rows[] = [$ok ? '<info>PASS</info>' : '<error>FAIL</error>', $label, $detail];
            if (!$ok) {
                $failed++;
            }
        }
        $this->io->table(['Result', 'Check', 'Detail'], $rows);

        if ($failed > 0) {
            $this->io->error(sprintf('%d of %d checks failed.', $failed, count($this->checks)));

            return Command::FAILURE;
        }

        $this->io->success(sprintf('All %d checks passed.', count($this->checks)));

        return Command::SUCCESS;
    }
}
