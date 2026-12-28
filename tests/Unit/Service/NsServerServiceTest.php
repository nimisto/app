<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\NsGroupServerRepository;
use App\Repository\NsServerRepository;
use App\Repository\UserDomainRepository;
use App\Service\AuditLogService;
use App\Service\CredentialEncryptionService;
use App\Service\NsServerService;
use App\Service\PdnsConfigService;
use App\Service\PowerDnsClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class NsServerServiceTest extends TestCase
{
    private NsServerRepository&MockObject $serverRepo;
    private NsGroupServerRepository&MockObject $groupServerRepo;
    private UserDomainRepository&MockObject $userDomainRepo;
    private AuditLogService&MockObject $auditLogService;
    private PdnsConfigService&MockObject $pdnsConfigService;
    private HttpClientInterface&MockObject $httpClient;
    private CredentialEncryptionService&MockObject $encryption;
    private NsServerService $service;

    /**
     * Every PowerDNS call the per-server clients made, as `METHOD url`. The
     * service builds real PowerDnsClient instances (createClientForServer is not
     * mockable from outside), so the shared HTTP client is where a drain becomes
     * observable.
     *
     * @var list<string>
     */
    private array $httpCalls = [];

    protected function setUp(): void
    {
        $this->serverRepo = $this->createMock(NsServerRepository::class);
        $this->groupServerRepo = $this->createMock(NsGroupServerRepository::class);
        $this->userDomainRepo = $this->createMock(UserDomainRepository::class);
        $this->auditLogService = $this->createMock(AuditLogService::class);
        $this->pdnsConfigService = $this->createMock(PdnsConfigService::class);
        $this->httpClient = $this->createMock(HttpClientInterface::class);

        $this->httpCalls = [];
        $this->httpClient->method('request')->willReturnCallback(
            function (string $method, string $url): ResponseInterface {
                $this->httpCalls[] = $method . ' ' . $url;

                // A server whose API base is http://dead is unreachable: the
                // transport throws, exactly as a down nameserver would.
                if (str_starts_with($url, 'http://dead')) {
                    throw new class ('connection refused') extends \RuntimeException implements TransportExceptionInterface {
                    };
                }

                // http://absent answers 404: PowerDNS saying it does not have
                // that zone.
                $response = $this->createMock(ResponseInterface::class);
                $response->method('getStatusCode')->willReturn(str_starts_with($url, 'http://absent') ? 404 : 204);
                $response->method('getContent')->willReturn('');

                return $response;
            }
        );

        $this->encryption = $this->createMock(CredentialEncryptionService::class);
        $this->encryption->method('encrypt')->willReturnCallback(static fn (array $c): string => 'sealed:' . $c['key']);
        $this->encryption->method('decrypt')->willReturnCallback(static fn (string $s): array => ['key' => str_replace('sealed:', '', $s)]);

        $this->service = new NsServerService(
            $this->serverRepo,
            $this->groupServerRepo,
            $this->userDomainRepo,
            $this->httpClient,
            $this->auditLogService,
            $this->pdnsConfigService,
            $this->createMock(LoggerInterface::class),
            $this->encryption,
        );
    }

    /**
     * The zone-delete calls recorded on the shared HTTP client, in order.
     *
     * @return list<string> `METHOD url` entries
     */
    private function recordedDeletes(): array
    {
        return array_values(array_filter(
            $this->httpCalls,
            static fn (string $call): bool => str_starts_with($call, 'DELETE ')
        ));
    }

    // --- getAllServers ---

    public function testGetAllServersDelegates(): void
    {
        $servers = [['id' => 1, 'hostname' => 'ns1.test.com']];
        $this->serverRepo->method('findAll')->willReturn($servers);

        $this->assertSame($servers, $this->service->getAllServers());
    }

    // --- getServerById ---

    public function testGetServerByIdReturnsServer(): void
    {
        $server = ['id' => 1, 'hostname' => 'ns1.test.com'];
        $this->serverRepo->expects($this->once())->method('findById')->with(1)->willReturn($server);

        $this->assertSame($server, $this->service->getServerById(1));
    }

    public function testGetServerByIdReturnsNull(): void
    {
        $this->serverRepo->method('findById')->willReturn(null);

        $this->assertNull($this->service->getServerById(999));
    }

    // --- createServer validation ---

    public function testCreateServerReturnsErrorsForEmptyName(): void
    {
        $result = $this->service->createServer('', 'ns1.test.com', '10.0.0.1', null, 'http://api:8081', 'key', null, true);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('name', $result);
    }

    public function testCreateServerReturnsErrorsForInvalidIp(): void
    {
        $result = $this->service->createServer('NS1', 'ns1.test.com', 'not-an-ip', null, 'http://api:8081', 'key', null, true);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('ip_address', $result);
    }

    public function testCreateServerRejectsIpv6InPrimaryField(): void
    {
        // The primary field is IPv4-strict – an IPv6 literal must be rejected.
        $result = $this->service->createServer('NS1', 'ns1.test.com', '2a01:4f8::1', null, 'http://api:8081', 'key', null, true);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('ip_address', $result);
    }

    public function testCreateServerRejectsInvalidIpv6(): void
    {
        $this->serverRepo->method('hostnameExists')->willReturn(false);

        $result = $this->service->createServer('NS1', 'ns1.test.com', '10.0.0.1', 'not-a-v6', 'http://api:8081', 'key', null, true);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('ipv6_address', $result);
    }

    public function testCreateServerSucceeds(): void
    {
        $this->serverRepo->method('hostnameExists')->willReturn(false);
        $this->serverRepo->method('create')->willReturn(10);

        $result = $this->service->createServer('NS1', 'ns1.test.com', '10.0.0.1', null, 'http://api:8081', 'secret-key', 'Frankfurt', true);

        $this->assertSame(10, $result);
    }

    public function testCreateServerPersistsIpv6Address(): void
    {
        $captured = null;
        $this->serverRepo->method('hostnameExists')->willReturn(false);
        $this->serverRepo->method('create')->willReturnCallback(function (array $data) use (&$captured): int {
            $captured = $data;

            return 11;
        });

        $result = $this->service->createServer('NS1', 'ns1.test.com', '10.0.0.1', '2a01:4f8:1c1c::5', 'http://api:8081', 'secret-key', 'Frankfurt', true);

        $this->assertSame(11, $result);
        $this->assertSame('2a01:4f8:1c1c::5', $captured['ipv6_address']);
    }

    public function testCreateServerPersistsSortOrder(): void
    {
        $captured = null;
        $this->serverRepo->method('hostnameExists')->willReturn(false);
        $this->serverRepo->method('create')->willReturnCallback(function (array $data) use (&$captured): int {
            $captured = $data;

            return 13;
        });

        $this->service->createServer('NS1', 'ns1.test.com', '10.0.0.1', null, 'http://api:8081', 'key', null, true, false, 20);

        $this->assertSame(20, $captured['sort_order']);
    }

    public function testCreateServerRejectsOutOfRangeSortOrder(): void
    {
        $this->serverRepo->method('hostnameExists')->willReturn(false);

        $result = $this->service->createServer('NS1', 'ns1.test.com', '10.0.0.1', null, 'http://api:8081', 'key', null, true, false, -1);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('sort_order', $result);
    }

    public function testCreateServerStoresBlankIpv6AsNull(): void
    {
        $captured = null;
        $this->serverRepo->method('hostnameExists')->willReturn(false);
        $this->serverRepo->method('create')->willReturnCallback(function (array $data) use (&$captured): int {
            $captured = $data;

            return 12;
        });

        $this->service->createServer('NS1', 'ns1.test.com', '10.0.0.1', '', 'http://api:8081', 'secret-key', null, true);

        $this->assertNull($captured['ipv6_address']);
    }

    public function testCreateMasterServerAllowsEmptyApiFieldsAndInheritsPanelCreds(): void
    {
        $captured = null;
        $this->serverRepo->method('hostnameExists')->willReturn(false);
        $this->serverRepo->method('create')->willReturnCallback(function (array $data) use (&$captured): int {
            $captured = $data;

            return 7;
        });

        // A master server with blank API fields must validate and inherit the
        // panel's own PDNS_API_URL/PDNS_API_KEY.
        $service = new NsServerService(
            $this->serverRepo,
            $this->groupServerRepo,
            $this->userDomainRepo,
            $this->createMock(HttpClientInterface::class),
            $this->auditLogService,
            $this->pdnsConfigService,
            $this->createMock(LoggerInterface::class),
            $this->encryption,
            'http://panel-pdns:8081',
            'env-key',
        );

        $result = $service->createServer('Panel', 'ns1.panel.test', '203.0.113.10', null, '', '', null, true, true);

        $this->assertSame(7, $result);
        $this->assertSame('http://panel-pdns:8081', $captured['api_url']);
        $this->assertSame('sealed:env-key', $captured['api_key']);
    }

    public function testCreateNonMasterStillRequiresApiUrl(): void
    {
        $result = $this->service->createServer('NS1', 'ns1.test.com', '10.0.0.1', null, '', 'key', null, true, false);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('api_url', $result);
    }

    // --- encryption of the API ---

    #[DataProvider('apiAddresses')]
    public function testTheApiKeyNeverCrossesAPublicNetworkInClear(string $apiUrl, bool $accepted): void
    {
        $this->serverRepo->method('create')->willReturn(1);

        $result = $this->service->createServer('NS1', 'ns1.test.com', '203.0.113.10', null, $apiUrl, 'key', null, true);

        $this->assertSame($accepted ? 1 : ['api_url' => 'admin.ns_server.api_url_not_encrypted'], $result);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function apiAddresses(): iterable
    {
        yield 'https' => ['https://8.8.8.8:8443', true];
        yield 'private IPv4' => ['http://10.0.1.5:8081', true];
        yield 'private IPv6' => ['http://[fd00::5]:8081', true];
        yield 'container name' => ['http://powerdns:8081', true];
        yield 'public IPv4' => ['http://8.8.8.8:8081', false];
        yield 'public IPv6' => ['http://[2001:4860:4860::8888]:8081', false];
        yield 'public name' => ['http://ns2.example.com:8081', false];
    }

    public function testThePinIsStoredWithoutTheCurlPrefixAndChecked(): void
    {
        $pin = base64_encode(str_repeat('a', 32));
        $captured = null;
        $this->serverRepo->method('create')->willReturnCallback(function (array $data) use (&$captured): int {
            $captured = $data;

            return 1;
        });

        $create = fn (string $url, string $value): int|array => $this->service->createServer('NS1', 'ns1.test.com', '203.0.113.10', null, $url, 'key', null, true, apiTlsPin: $value);

        $this->assertSame(1, $create('https://8.8.8.8:8443', ' sha256//' . $pin . ' '));
        $this->assertSame($pin, $captured['api_tls_pin']);
        $this->assertSame(['api_tls_pin' => 'admin.ns_server.api_tls_pin_invalid'], $create('https://8.8.8.8:8443', 'nonsense'));
        $this->assertSame(['api_tls_pin' => 'admin.ns_server.api_tls_pin_needs_https'], $create('http://10.0.1.5:8081', $pin));
    }

    // --- deleteServer ---

    public function testDeleteServerRemovesFromGroupsAndSyncsAxfr(): void
    {
        $this->groupServerRepo->expects($this->once())->method('removeServerFromAllGroups')->with(5);
        $this->serverRepo->expects($this->once())->method('delete')->with(5);
        $this->pdnsConfigService->expects($this->once())->method('syncAxfrIps');
        $this->auditLogService->expects($this->once())->method('logAction');

        $this->service->deleteServer(5);
    }

    // --- getServerDeletionImpact ---

    public function testGetServerDeletionImpactReturnsAffectedCounts(): void
    {
        // findGroupsByServerId returns ns_groups rows (SELECT g.*), keyed by id.
        $this->groupServerRepo->expects($this->once())->method('findGroupsByServerId')->with(1)->willReturn([
            ['id' => 10],
            ['id' => 20],
        ]);
        $this->userDomainRepo->method('countByNsGroup')
            ->willReturnCallback(fn(int $id) => $id === 10 ? 30 : 20);

        $result = $this->service->getServerDeletionImpact(1);

        $this->assertSame(2, $result['affected_groups']);
        $this->assertSame(50, $result['affected_zones']);
    }

    // --- updateServer hostname guard + re-sync ---

    public function testUpdateServerBlocksHostnameRenameWhenServerHasActiveZones(): void
    {
        $this->serverRepo->expects($this->once())->method('findById')->with(3)->willReturn([
            'id' => 3, 'hostname' => 'ns1.old.tech', 'ip_address' => '10.0.0.1', 'is_master' => 0,
        ]);
        $this->groupServerRepo->expects($this->once())->method('findGroupsByServerId')->with(3)->willReturn([['id' => 10]]);
        $this->userDomainRepo->expects($this->once())->method('countByNsGroup')->with(10)->willReturn(5);

        // Rename must be rejected and never persisted.
        $this->serverRepo->expects($this->never())->method('update');

        $result = $this->service->updateServer(3, 'NS1', 'ns1.new.tech', '10.0.0.1', null, 'http://api:8081', 'key', null, true, false);

        $this->assertArrayHasKey('hostname', $result);
    }

    public function testUpdateServerAllowsHostnameRenameWhenNoActiveZones(): void
    {
        $this->serverRepo->expects($this->once())->method('findById')->with(3)->willReturn([
            'id' => 3, 'hostname' => 'ns1.old.tech', 'ip_address' => '10.0.0.1', 'is_master' => 0,
        ]);
        $this->groupServerRepo->method('findGroupsByServerId')->willReturn([]);

        $this->serverRepo->expects($this->once())->method('update');

        $result = $this->service->updateServer(3, 'NS1', 'ns1.new.tech', '10.0.0.1', null, 'http://api:8081', 'key', null, true, false);

        $this->assertSame([], $result);
    }

    public function testUpdateServerMarksZonesPendingWhenIpChanges(): void
    {
        // Hostname unchanged: rename guard skipped, IP change triggers re-sync.
        $this->serverRepo->expects($this->once())->method('findById')->with(3)->willReturn([
            'id' => 3, 'hostname' => 'ns1.eu.tech', 'ip_address' => '10.0.0.1', 'is_master' => 0,
        ]);
        $this->groupServerRepo->expects($this->once())->method('findGroupsByServerId')->with(3)->willReturn([['id' => 10], ['id' => 20]]);

        $this->userDomainRepo->expects($this->exactly(2))->method('markGroupPending');

        $result = $this->service->updateServer(3, 'NS1', 'ns1.eu.tech', '10.0.0.9', null, 'http://api:8081', 'key', null, true, false);

        $this->assertSame([], $result);
    }

    public function testUpdateServerMarksZonesPendingWhenIpv6Changes(): void
    {
        // IPv4 and hostname unchanged; only the IPv6 changes – still a re-sync.
        $this->serverRepo->expects($this->once())->method('findById')->with(3)->willReturn([
            'id' => 3, 'hostname' => 'ns1.eu.tech', 'ip_address' => '10.0.0.1', 'ipv6_address' => '2a01:4f8::1', 'is_master' => 0,
        ]);
        $this->groupServerRepo->expects($this->once())->method('findGroupsByServerId')->with(3)->willReturn([['id' => 10]]);

        $this->userDomainRepo->expects($this->once())->method('markGroupPending');

        $result = $this->service->updateServer(3, 'NS1', 'ns1.eu.tech', '10.0.0.1', '2a01:4f8::2', 'http://api:8081', 'key', null, true, false);

        $this->assertSame([], $result);
    }

    public function testUpdateServerMarksZonesPendingWhenSortOrderChanges(): void
    {
        // Identity untouched: only the published order moves. The zones still
        // need a re-sync – their NS order and, for the new first server, the
        // SOA MNAME change.
        $this->serverRepo->expects($this->once())->method('findById')->with(3)->willReturn([
            'id' => 3, 'hostname' => 'ns1.eu.tech', 'ip_address' => '10.0.0.1', 'is_master' => 0, 'sort_order' => 0,
        ]);
        $this->groupServerRepo->expects($this->once())->method('findGroupsByServerId')->with(3)->willReturn([['id' => 10]]);

        $this->userDomainRepo->expects($this->once())->method('markGroupPending')->with(10);

        $result = $this->service->updateServer(3, 'NS1', 'ns1.eu.tech', '10.0.0.1', null, 'http://api:8081', 'key', null, true, false, 10);

        $this->assertSame([], $result);
    }

    public function testUpdateServerKeepsZonesUntouchedWhenSortOrderIsUnchanged(): void
    {
        $this->serverRepo->expects($this->once())->method('findById')->with(3)->willReturn([
            'id' => 3, 'hostname' => 'ns1.eu.tech', 'ip_address' => '10.0.0.1', 'is_master' => 0, 'sort_order' => 10,
        ]);
        // Not reached on this path; it only gives a regression a group to mark.
        $this->groupServerRepo->method('findGroupsByServerId')->willReturn([['id' => 10]]);

        $this->userDomainRepo->expects($this->never())->method('markGroupPending');

        $result = $this->service->updateServer(3, 'NS1 renamed', 'ns1.eu.tech', '10.0.0.1', null, 'http://api:8081', 'key', null, true, false, 10);

        $this->assertSame([], $result);
    }

    public function testDeleteServerDrainsZonesAndMarksGroupsPending(): void
    {
        $this->serverRepo->expects($this->once())->method('findById')->with(5)->willReturn([
            'id' => 5, 'name' => 'NS5', 'hostname' => 'ns5.eu.tech', 'is_master' => 0,
            'api_url' => 'http://ns5:8081', 'api_key' => 'k',
        ]);
        $this->groupServerRepo->expects($this->once())->method('findGroupsByServerId')->with(5)->willReturn([['id' => 10]]);
        $this->userDomainRepo->expects($this->once())->method('findActiveByNsGroup')->with(10)->willReturn([
            ['domain_name' => 'example.com'],
            ['domain_name' => 'secondary.example'],
        ]);

        $this->userDomainRepo->expects($this->once())->method('markGroupPending')->with(10);
        $this->groupServerRepo->expects($this->once())->method('removeServerFromAllGroups')->with(5);
        $this->serverRepo->expects($this->once())->method('delete')->with(5);

        $this->service->deleteServer(5);
    }

    // --- drainGroupFromServers ---

    public function testDrainGroupFromServersSkipsMasterAndProcessesSlaves(): void
    {
        $this->serverRepo->method('findById')->willReturnCallback(fn (int $id): ?array => match ($id) {
            20 => ['id' => 20, 'hostname' => 'ns-ex.tech', 'is_master' => 0, 'api_url' => 'http://a', 'api_key' => 'k'],
            30 => ['id' => 30, 'hostname' => 'ns-m.tech', 'is_master' => 1, 'api_url' => 'http://m', 'api_key' => 'k'],
            default => null,
        });

        // Only the slave (20) is drained: one lookup. The master
        // (30) is skipped, so no further lookup happens.
        $this->userDomainRepo->expects($this->once())
            ->method('findActiveByNsGroup')
            ->with(5)
            ->willReturn([['domain_name' => 'example.com']]);

        $this->service->drainGroupFromServers(5, [20, 30]);
    }

    // --- removeZoneFromGroupServers ---

    public function testRemoveZoneFromGroupServersDeletesOnlyThatZone(): void
    {
        $this->groupServerRepo->expects($this->once())->method('findSlaveServersByGroupId')->with(5)->willReturn([
            ['id' => 20, 'hostname' => 'ns-ex.tech', 'is_master' => 0, 'api_url' => 'http://a', 'api_key' => 'k'],
        ]);

        // The group holds a second customer's zone. drainGroupFromServers() –
        // the group-wide helper this must not be – would read exactly this list
        // and delete both.
        $this->userDomainRepo->method('findActiveByNsGroup')->willReturn([
            ['domain_name' => 'example.com'],
            ['domain_name' => 'other-customer.com'],
        ]);

        $this->assertSame(
            ['removed' => 1, 'failed' => 0],
            $this->service->removeZoneFromGroupServers('example.com.', 5),
        );
        $this->assertSame(
            ['DELETE http://a/api/v1/servers/localhost/zones/example.com.'],
            $this->recordedDeletes(),
        );
    }

    public function testRemoveZoneFromGroupServersSkipsExcludedServers(): void
    {
        // Two groups may share a member server. Draining the shared one would
        // remove the zone from a server that still has to answer for it.
        $this->groupServerRepo->expects($this->once())->method('findSlaveServersByGroupId')->with(5)->willReturn([
            ['id' => 20, 'hostname' => 'ns-old.tech', 'is_master' => 0, 'api_url' => 'http://old', 'api_key' => 'k'],
            ['id' => 21, 'hostname' => 'ns-shared.tech', 'is_master' => 0, 'api_url' => 'http://shared', 'api_key' => 'k'],
        ]);

        $this->assertSame(
            ['removed' => 1, 'failed' => 0],
            $this->service->removeZoneFromGroupServers('example.com.', 5, [21]),
        );
        $this->assertSame(
            ['DELETE http://old/api/v1/servers/localhost/zones/example.com.'],
            $this->recordedDeletes(),
        );
    }

    public function testRemoveZoneFromGroupServersSkipsMasters(): void
    {
        $this->groupServerRepo->expects($this->once())->method('findSlaveServersByGroupId')->with(5)->willReturn([
            ['id' => 30, 'hostname' => 'ns-m.tech', 'is_master' => 1, 'api_url' => 'http://m', 'api_key' => 'k'],
        ]);

        $this->assertSame(
            ['removed' => 0, 'failed' => 0],
            $this->service->removeZoneFromGroupServers('example.com.', 5),
        );
        $this->assertSame([], $this->recordedDeletes());
    }

    public function testRemoveZoneFromGroupServersSurvivesAFailingServer(): void
    {
        // An unreachable server must not stop the drain on the next one, and the
        // result must say so: `removed` counts the servers actually cleared,
        // `failed` the ones still holding a copy. A caller closing a tracking
        // row keys that on failed === 0 – the removal count cannot tell this
        // apart from a clean two-server drain.
        $this->groupServerRepo->expects($this->once())->method('findSlaveServersByGroupId')->with(5)->willReturn([
            ['id' => 20, 'hostname' => 'ns-dead.tech', 'is_master' => 0, 'api_url' => 'http://dead', 'api_key' => 'k'],
            ['id' => 21, 'hostname' => 'ns-ok.tech', 'is_master' => 0, 'api_url' => 'http://ok', 'api_key' => 'k'],
        ]);

        $this->assertSame(
            ['removed' => 1, 'failed' => 1],
            $this->service->removeZoneFromGroupServers('example.com.', 5),
        );
        $this->assertSame(
            [
                'DELETE http://dead/api/v1/servers/localhost/zones/example.com.',
                'DELETE http://ok/api/v1/servers/localhost/zones/example.com.',
            ],
            $this->recordedDeletes(),
        );
    }

    public function testRemoveZoneFromGroupServersTreatsAnAbsentZoneAsRemoved(): void
    {
        // PowerDNS answers 404 for a zone the server does not have – a server
        // that was added to the group after the move, or whose provisioning had
        // failed. That is the outcome the drain wants, reached early. Counting
        // it as a failure would keep the caller's tracking row open forever over
        // a server that never held a copy.
        $this->groupServerRepo->expects($this->once())->method('findSlaveServersByGroupId')->with(5)->willReturn([
            ['id' => 20, 'hostname' => 'ns-empty.tech', 'is_master' => 0, 'api_url' => 'http://absent', 'api_key' => 'k'],
        ]);

        $this->assertSame(
            ['removed' => 1, 'failed' => 0],
            $this->service->removeZoneFromGroupServers('example.com.', 5),
        );
        $this->assertSame(
            ['DELETE http://absent/api/v1/servers/localhost/zones/example.com.'],
            $this->recordedDeletes(),
        );
    }

    // --- createClientForServer ---

    public function testCreateClientForServerReturnsClient(): void
    {
        $server = [
            'api_url' => 'http://pdns:8081',
            'api_key' => 'test-key',
        ];

        $client = $this->service->createClientForServer($server);

        $this->assertInstanceOf(PowerDnsClient::class, $client);
    }

    public function testCreateClientForServerWithTimeout(): void
    {
        $server = [
            'api_url' => 'http://pdns:8081',
            'api_key' => 'test-key',
        ];

        $client = $this->service->createClientForServer($server, 5.0);

        $this->assertInstanceOf(PowerDnsClient::class, $client);
    }

    public function testABlankKeyKeepsTheStoredOneOnlyForTheSameAddress(): void
    {
        $this->serverRepo->method('findById')->willReturn([
            'id' => 1, 'name' => 'NS', 'hostname' => 'ns1.example.com', 'ip_address' => '203.0.113.10',
            'ipv6_address' => null, 'api_url' => 'https://203.0.113.10:8443', 'api_key' => 'sealed:stored',
            'is_master' => 0, 'sort_order' => 0,
        ]);
        $this->serverRepo->expects($this->once())->method('update')
            ->with(1, $this->callback(static fn (array $d): bool => $d['api_key'] === 'sealed:stored'));

        $save = fn (string $url): array => $this->service->updateServer(1, 'NS', 'ns1.example.com', '203.0.113.10', null, $url, '', null, true);

        $this->assertSame([], $save('https://203.0.113.10:8443'));
        $this->assertArrayHasKey('api_key', $save('https://198.51.100.7:8443'));
    }
}
