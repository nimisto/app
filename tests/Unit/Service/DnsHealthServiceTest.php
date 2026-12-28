<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\DnsProblemRepository;
use App\Service\DnsHealthService;
use App\Service\NotificationService;
use App\Service\NsGroupService;
use App\Service\PowerDnsClient;
use App\Service\WebhookService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Guards the edge-triggered semantics of the zone.health.problem webhook:
 * the event must fire only when a problem is newly detected, never on every
 * health-check run while the same problem persists (which would spam the
 * subscriber's endpoint).
 */
class DnsHealthServiceTest extends TestCase
{
    private PowerDnsClient&MockObject $powerDnsClient;
    private DnsProblemRepository&MockObject $problemRepo;
    private NotificationService&MockObject $notificationService;
    private WebhookService&MockObject $webhookService;
    private NsGroupService&MockObject $nsGroupService;
    private DnsHealthService $service;

    protected function setUp(): void
    {
        $this->powerDnsClient = $this->createMock(PowerDnsClient::class);
        $this->problemRepo = $this->createMock(DnsProblemRepository::class);
        $this->notificationService = $this->createMock(NotificationService::class);
        $this->webhookService = $this->createMock(WebhookService::class);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturn('');
        $connection = $this->createMock(Connection::class);
        $this->nsGroupService = $this->createMock(NsGroupService::class);

        $this->service = new DnsHealthService(
            $this->powerDnsClient,
            $this->problemRepo,
            $this->notificationService,
            $this->webhookService,
            $translator,
            $connection,
            $this->nsGroupService,
        );
    }

    public function testHealthProblemWebhookFiresWhenProblemIsNewlyDetected(): void
    {
        // Zone missing from PowerDNS → 404.
        $this->powerDnsClient->method('getZone')->willThrowException(new \RuntimeException('not found', 404));
        // upsert reports the problem is new (no open problem of this type existed).
        $this->problemRepo->method('upsert')->willReturn(true);

        // The admin in-app notification is edge-triggered too: raised on first
        // detection only.
        $this->notificationService->expects($this->once())->method('notifyAdmins');

        $this->webhookService->expects($this->once())
            ->method('dispatch')
            ->with(
                'zone.health.problem',
                $this->callback(fn (array $data): bool => ($data['problems_found'] ?? 0) === 1),
                42,
            );

        $result = $this->service->checkZone($this->zoneRow());

        $this->assertSame(1, $result['problems_found']);
    }

    public function testHealthProblemWebhookDoesNotRefireWhileProblemPersists(): void
    {
        $this->powerDnsClient->method('getZone')->willThrowException(new \RuntimeException('not found', 404));
        // upsert reports an already-open problem was merely refreshed.
        $this->problemRepo->method('upsert')->willReturn(false);

        // A persistent problem must not re-raise the admin notification either.
        $this->notificationService->expects($this->never())->method('notifyAdmins');

        $this->webhookService->expects($this->never())->method('dispatch');

        $result = $this->service->checkZone($this->zoneRow());

        // The problem is still counted for reporting, it is just not re-notified.
        $this->assertSame(1, $result['problems_found']);
    }

    public function testSlaveZoneWithoutSoaReportsTransferProblemWithAxfrIps(): void
    {
        // A slave zone whose PowerDNS copy carries no SOA has not transferred from
        // its primary. The recorded problem must carry every AXFR source address of
        // the NS group - both families, since a primary reached over IPv6 is
        // transferred from our IPv6 - and the configured master IP, so the user is
        // told exactly what to allow.
        $this->powerDnsClient->method('getZone')->willReturn(['rrsets' => []]);
        $this->nsGroupService->method('getAxfrSourceIps')
            ->willReturn(['192.0.2.53', '2001:db8::53']);

        $this->problemRepo->expects($this->once())
            ->method('upsert')
            ->with(
                7,
                'example.com',
                'slave_no_transfer',
                $this->callback(fn (array $d): bool => ($d['axfr_source_ips'] ?? null) === ['192.0.2.53', '2001:db8::53']
                    && ($d['master_ip'] ?? null) === '203.0.113.9'),
                'high',
                $this->anything(),
            )
            ->willReturn(true);

        $result = $this->service->checkZone($this->slaveZoneRow());

        $this->assertSame(1, $result['problems_found']);
    }

    public function testSlaveZoneWithSoaDoesNotReportTransferProblem(): void
    {
        // A slave zone carrying an SOA has transferred - no problem is raised
        // (and the master-zone SOA/NS checks must not run against it).
        $this->powerDnsClient->method('getZone')->willReturn([
            'rrsets' => [['type' => 'SOA', 'records' => [['content' => 'a b 1 2 3 4 5']]]],
        ]);
        $this->problemRepo->expects($this->never())->method('upsert');
        $this->problemRepo->method('resolveByDomainAndType')->willReturn(0);

        $result = $this->service->checkZone($this->slaveZoneRow());

        $this->assertSame(0, $result['problems_found']);
    }

    /** @return array<string, mixed> */
    private function zoneRow(): array
    {
        return [
            'id' => 7,
            'domain_name' => 'example.com',
            'user_id' => 42,
            'dnssec_enabled' => 0,
        ];
    }

    /** @return array<string, mixed> */
    private function slaveZoneRow(): array
    {
        return [
            'id' => 7,
            'domain_name' => 'example.com',
            'user_id' => 42,
            'dnssec_enabled' => 0,
            'type' => 'slave',
            'ns_group_id' => 3,
            'master_ip' => '203.0.113.9',
        ];
    }
}
