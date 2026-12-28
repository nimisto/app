<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Exception\QuotaExceededException;
use App\Exception\RecordDuplicateException;
use App\Exception\RecordValidationException;
use App\Repository\UserDomainRepository;
use App\Service\AuditLogService;
use App\Service\PowerDnsClient;
use App\Service\RecordService;
use App\Service\UserGroupService;
use App\Service\WebhookService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class RecordServiceTest extends TestCase
{
    private PowerDnsClient&MockObject $powerDnsClient;
    private UserGroupService&MockObject $userGroupService;
    private AuditLogService&MockObject $auditLogService;
    private WebhookService&MockObject $webhookService;
    private UserDomainRepository&MockObject $userDomainRepo;
    private Connection&MockObject $connection;
    private RecordService $service;

    protected function setUp(): void
    {
        $this->powerDnsClient = $this->createMock(PowerDnsClient::class);
        $this->userGroupService = $this->createMock(UserGroupService::class);
        $this->auditLogService = $this->createMock(AuditLogService::class);
        $this->webhookService = $this->createMock(WebhookService::class);
        $this->userDomainRepo = $this->createMock(UserDomainRepository::class);
        $connection = $this->createMock(Connection::class);
        $this->connection = $connection;

        // The service serializes record mutations behind a MySQL advisory lock
        // (SELECT GET_LOCK(...)) and gates quota checks behind a second one. Both
        // read the result via Connection::fetchOne and require it to equal 1 to
        // proceed. Default the mock to a successful lock acquisition so execution
        // reaches the behaviour under test; RELEASE_LOCK return values are ignored.
        $connection->method('fetchOne')->willReturn(1);
        // No "other" active domains for the user → quota counting never queries the
        // read-only PowerDNS connection.
        $connection->method('fetchFirstColumn')->willReturn([]);

        $this->service = new RecordService(
            $this->powerDnsClient,
            $this->userGroupService,
            $this->auditLogService,
            $this->webhookService,
            $this->userDomainRepo,
            new NullLogger(),
            $connection,
            $connection,
        );
    }

    public function testTheLimitAndTheWebhookBelongToTheOwnerOfTheZone(): void
    {
        $this->userDomainRepo->method('findByDomainName')->willReturn(['id' => 1, 'user_id' => 7, 'domain_name' => 'example.com']);
        $this->powerDnsClient->method('getZone')->willReturn(['rrsets' => []]);
        $this->userGroupService->expects($this->once())->method('getMaxRecords')->with(7)->willReturn(null);
        $this->webhookService->expects($this->once())->method('dispatch')->with('record.created', $this->anything(), 7);

        $this->service->createRecord('example.com.', 'A', 'www', 300, '192.0.2.1', 1);
    }

    public function testCreateRecordThrowsQuotaExceeded(): void
    {
        $this->userGroupService->method('getMaxRecords')->willReturn(2);

        $this->powerDnsClient->method('getZone')->willReturn([
            'rrsets' => [
                ['name' => 'example.com.', 'type' => 'A', 'ttl' => 3600, 'records' => [
                    ['content' => '1.2.3.4', 'disabled' => false],
                    ['content' => '5.6.7.8', 'disabled' => false],
                ]],
            ],
        ]);

        $this->expectException(QuotaExceededException::class);

        $this->service->createRecord('example.com.', 'A', '@', 3600, '9.10.11.12', 1);
    }

    public function testCreateRecordWithoutUserIdSkipsQuotaCheck(): void
    {
        $this->powerDnsClient->method('getZone')->willReturn([
            'rrsets' => [],
        ]);
        $this->powerDnsClient->method('updateRecords')->willReturn([]);

        $this->userGroupService->expects($this->never())->method('getMaxRecords');

        $this->service->createRecord('example.com.', 'A', '@', 3600, '1.2.3.4');
    }

    public function testUnlimitedGroupSkipsTheQuotaLockAndCount(): void
    {
        $this->userGroupService->expects($this->once())->method('getMaxRecords')->with(1)->willReturn(null);
        $this->powerDnsClient->method('getZone')->willReturn(['rrsets' => []]);
        $this->powerDnsClient->expects($this->once())->method('updateRecords')->willReturn([]);
        $this->connection->expects($this->never())->method('fetchFirstColumn');

        $this->service->createRecord('example.com.', 'A', '@', 3600, '1.2.3.4', 1);
    }

    // --- Apex NS is admin-only; subdomain NS delegation is open to users ---

    public function testCreateApexNsBlockedForRegularUser(): void
    {
        // Blocked before any PowerDNS call, so no mocks are needed.
        $this->powerDnsClient->expects($this->never())->method('updateRecords');

        $this->expectException(RecordValidationException::class);

        $this->service->createRecord('example.com.', 'NS', '@', 3600, 'ns1.other.com.', 1, false);
    }

    public function testCreateSubdomainNsAllowedForRegularUser(): void
    {
        $this->powerDnsClient->method('getZone')->willReturn(['rrsets' => []]);
        $this->powerDnsClient->expects($this->once())->method('updateRecords')->willReturn([]);

        // Subdomain NS (child-zone delegation), regular user (canManageNs=false),
        // userId null to isolate from the quota path.
        $this->service->createRecord('example.com.', 'NS', 'delegated', 3600, 'ns1.other.com.', null, false);
    }

    public function testCreateApexNsAllowedForAdmin(): void
    {
        $this->powerDnsClient->method('getZone')->willReturn(['rrsets' => []]);
        $this->powerDnsClient->expects($this->once())->method('updateRecords')->willReturn([]);

        $this->service->createRecord('example.com.', 'NS', '@', 3600, 'ns1.other.com.', null, true);
    }

    public function testUpdateApexNsBlockedForRegularUser(): void
    {
        $this->powerDnsClient->expects($this->never())->method('updateRecords');

        $this->expectException(RecordValidationException::class);

        $this->service->updateRecord('example.com.', 'someid', '@', 'NS', 3600, 'ns1.other.com.', false);
    }

    public function testDeleteApexNsBlockedForRegularUser(): void
    {
        $content = 'ns1.other.com.';
        $this->powerDnsClient->method('getZone')->willReturn([
            'rrsets' => [
                ['name' => 'example.com.', 'type' => 'NS', 'ttl' => 3600, 'records' => [
                    ['content' => $content, 'disabled' => false],
                ]],
            ],
        ]);
        $this->powerDnsClient->expects($this->never())->method('updateRecords');

        $recordId = $this->service->computeRecordId('example.com.', 'NS', $content);

        $this->expectException(RecordValidationException::class);

        $this->service->deleteRecord('example.com.', $recordId, false);
    }

    public function testDeleteSubdomainNsAllowedForRegularUser(): void
    {
        $content = 'ns1.other.com.';
        $this->powerDnsClient->method('getZone')->willReturn([
            'rrsets' => [
                ['name' => 'delegated.example.com.', 'type' => 'NS', 'ttl' => 3600, 'records' => [
                    ['content' => $content, 'disabled' => false],
                ]],
            ],
        ]);
        $this->powerDnsClient->expects($this->once())->method('updateRecords')->willReturn([]);

        $recordId = $this->service->computeRecordId('delegated.example.com.', 'NS', $content);

        $this->service->deleteRecord('example.com.', $recordId, false);
    }

    public function testValidateApexNsRejectedForRegularUser(): void
    {
        $errors = $this->service->validateRecord('NS', '@', 3600, ['hostname' => 'ns1.other.com.'], 'example.com.', false);

        $this->assertArrayHasKey('type', $errors);
        $this->assertSame('record.error.ns_at_apex_not_allowed', $errors['type']);
    }

    public function testValidateSubdomainNsAllowedForRegularUser(): void
    {
        $errors = $this->service->validateRecord('NS', 'delegated', 3600, ['hostname' => 'ns1.other.com.'], 'example.com.', false);

        $this->assertArrayNotHasKey('type', $errors);
    }

    public function testValidateApexNsAllowedForAdmin(): void
    {
        $errors = $this->service->validateRecord('NS', '@', 3600, ['hostname' => 'ns1.other.com.'], 'example.com.', true);

        $this->assertArrayNotHasKey('type', $errors);
    }

    public function testGetSupportedTypesIncludesNsExcludesSoa(): void
    {
        $types = $this->service->getSupportedTypes();

        $this->assertContains('NS', $types);
        $this->assertContains('A', $types);
        $this->assertNotContains('SOA', $types);
    }

    public function testValidateRecordCatchesInvalidType(): void
    {
        $errors = $this->service->validateRecord('INVALID', 'test', 3600, [], 'example.com.');

        $this->assertArrayHasKey('type', $errors);
    }

    public function testValidateRecordCatchesMissingName(): void
    {
        $errors = $this->service->validateRecord('A', '', 3600, ['address' => '1.2.3.4'], 'example.com.');

        $this->assertArrayHasKey('name', $errors);
    }

    public function testValidateRecordCatchesInvalidIpv4(): void
    {
        $errors = $this->service->validateRecord('A', 'test', 3600, ['address' => 'not-an-ip'], 'example.com.');

        $this->assertArrayHasKey('address', $errors);
    }

    public function testBuildContentA(): void
    {
        $result = $this->service->buildContent('A', ['address' => '1.2.3.4']);

        $this->assertSame('1.2.3.4', $result);
    }

    public function testBuildContentMx(): void
    {
        $result = $this->service->buildContent('MX', ['priority' => '10', 'host' => 'mail.example.com']);

        $this->assertSame('10 mail.example.com.', $result);
    }

    public function testBuildFqdn(): void
    {
        $this->assertSame('test.example.com.', $this->service->buildFqdn('test', 'example.com.'));
        $this->assertSame('example.com.', $this->service->buildFqdn('@', 'example.com.'));
        $this->assertSame('example.com.', $this->service->buildFqdn('', 'example.com.'));
    }

    // --- IDN (national) domains: names and hostname targets convert to ACE ---

    public function testBuildFqdnConvertsIdnLabelToAce(): void
    {
        // почта under xn--80ahcs0aoj.xn--p1ai -> the ACE subdomain FQDN.
        $this->assertSame(
            'xn--80a1acny.xn--80ahcs0aoj.xn--p1ai.',
            $this->service->buildFqdn('почта', 'xn--80ahcs0aoj.xn--p1ai.'),
        );
        // Sentinels still resolve to the apex.
        $this->assertSame('xn--80ahcs0aoj.xn--p1ai.', $this->service->buildFqdn('@', 'xn--80ahcs0aoj.xn--p1ai.'));
        $this->assertSame('xn--80ahcs0aoj.xn--p1ai.', $this->service->buildFqdn('', 'xn--80ahcs0aoj.xn--p1ai.'));
    }

    public function testBuildContentConvertsIdnHostnameTargets(): void
    {
        $this->assertSame('xn--e1am5a0a.xn--p1ai.', $this->service->buildContent('CNAME', ['hostname' => 'цель.рф']));
        $this->assertSame('10 xn--e1am5a0a.xn--p1ai.', $this->service->buildContent('MX', ['priority' => '10', 'host' => 'цель.рф']));
        $this->assertSame('0 0 5060 xn--e1am5a0a.xn--p1ai.', $this->service->buildContent('SRV', ['priority' => '0', 'weight' => '0', 'port' => '5060', 'target' => 'цель.рф']));
    }

    public function testBuildContentPreservesMxAndSrvSentinels(): void
    {
        // MX null (RFC 7505) and SRV no-service "." must not be IDN-mangled.
        $this->assertSame('0 .', $this->service->buildContent('MX', ['priority' => '0', 'host' => '.']));
        $this->assertSame('0 0 0 .', $this->service->buildContent('SRV', ['priority' => '0', 'weight' => '0', 'port' => '0', 'target' => '.']));
    }

    public function testBuildContentDoesNotMangleTxtOrCaaOrAddress(): void
    {
        // TXT/SPF and hex/base64 content that literally contains an xn-- token
        // must be byte-identical (never IDN-converted).
        $this->assertSame('"v=spf1 include:xn--test ~all"', $this->service->buildContent('TXT', ['value' => 'v=spf1 include:xn--test ~all']));
        $this->assertSame('0 issue "xn--ca.example"', $this->service->buildContent('CAA', ['flags' => '0', 'tag' => 'issue', 'value' => 'xn--ca.example']));
        $this->assertSame('192.0.2.1', $this->service->buildContent('A', ['address' => '192.0.2.1']));
    }

    public function testValidateRecordAcceptsIdnHostnameTarget(): void
    {
        $errors = $this->service->validateRecord('CNAME', 'www', 3600, ['hostname' => 'mail.педсайт.рф'], 'example.com.');

        $this->assertArrayNotHasKey('hostname', $errors);
    }

    public function testCnameConflictDetection(): void
    {
        $this->powerDnsClient->method('getZone')->willReturn([
            'rrsets' => [
                ['name' => 'test.example.com.', 'type' => 'CNAME', 'ttl' => 3600, 'records' => [
                    ['content' => 'other.example.com.', 'disabled' => false],
                ]],
            ],
        ]);

        $this->expectException(RecordValidationException::class);

        $this->service->createRecord('example.com.', 'A', 'test', 3600, '1.2.3.4');
    }

    // --- ALIAS and targets with underscores ---

    public function testAliasIsRefusedInASignedZone(): void
    {
        $this->powerDnsClient->method('getZone')->willReturn(['dnssec' => true, 'rrsets' => []]);
        $this->powerDnsClient->expects($this->never())->method('updateRecords');

        $this->expectException(RecordValidationException::class);

        $this->service->createRecord('example.com.', 'ALIAS', '@', 3600, 'target.example.net.');
    }

    public function testAliasIsAcceptedInAnUnsignedZone(): void
    {
        $this->powerDnsClient->method('getZone')->willReturn(['dnssec' => false, 'rrsets' => []]);
        $this->powerDnsClient->expects($this->once())->method('updateRecords');

        $this->service->createRecord('example.com.', 'ALIAS', '@', 3600, 'target.example.net.');
    }

    #[DataProvider('targets')]
    public function testTargetRulesByType(string $type, string $target, bool $valid): void
    {
        $errors = $this->service->validateRecord($type, 'www', 3600, ['hostname' => $target], 'example.com.');

        $this->assertSame($valid ? [] : ['hostname' => 'record.error.hostname_invalid'], $errors);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function targets(): iterable
    {
        yield 'DKIM key at a provider' => ['CNAME', 'selector1._domainkey.tenant.example.net', true];
        yield 'certificate check' => ['CNAME', '_abc.xyz.validations.example.net.', true];
        yield 'classless reverse delegation' => ['CNAME', '1.0/25.2.0.192.in-addr.arpa', true];
        yield 'name server is a host' => ['NS', '_ns.example.net', false];
        yield 'ALIAS to a host' => ['ALIAS', 'app.example.net', true];
        yield 'ALIAS to a name in the network of the server' => ['ALIAS', 'mysql', false];
        yield 'ALIAS to a container' => ['ALIAS', 'mysql.nimisto_nimisto', false];
    }

    // --- Duplicate values are a conflict, not a PowerDNS failure ---

    public function testCreateRecordRejectsDuplicateValue(): void
    {
        $this->powerDnsClient->method('getZone')->willReturn([
            'rrsets' => [
                ['name' => 'example.com.', 'type' => 'A', 'ttl' => 3600, 'records' => [
                    ['content' => '1.2.3.4', 'disabled' => false],
                ]],
            ],
        ]);
        $this->powerDnsClient->expects($this->never())->method('updateRecords');

        $this->expectException(RecordDuplicateException::class);

        $this->service->createRecord('example.com.', 'A', '@', 3600, '1.2.3.4');
    }

    public function testCreateRecordTreatsDifferentlyCasedContentAsDuplicate(): void
    {
        // PowerDNS lowercases the DS digest, so the same value submitted in upper
        // case is the same record and must not be appended a second time.
        $this->powerDnsClient->method('getZone')->willReturn([
            'rrsets' => [
                ['name' => 'child.example.com.', 'type' => 'DS', 'ttl' => 3600, 'records' => [
                    ['content' => '12345 13 2 2bb183af5f22588179a53b0a98631fad1a292118', 'disabled' => false],
                ]],
            ],
        ]);

        $this->expectException(RecordDuplicateException::class);

        $this->service->createRecord('example.com.', 'DS', 'child', 3600, '12345 13 2 2BB183AF5F22588179A53B0A98631FAD1A292118');
    }

    // --- Ids must come from stored content, not from what was submitted ---

    public function testFindStoredRecordMatchesNormalisedContent(): void
    {
        $this->powerDnsClient->method('getZone')->willReturn([
            'rrsets' => [
                ['name' => 'child.example.com.', 'type' => 'DS', 'ttl' => 3600, 'records' => [
                    ['content' => '12345 13 2 2bb183af5f22588179a53b0a98631fad1a292118', 'disabled' => false],
                ]],
            ],
        ]);

        $submitted = '12345 13 2 2BB183AF5F22588179A53B0A98631FAD1A292118';
        $stored = $this->service->findStoredRecord('example.com.', 'child.example.com.', 'DS', $submitted);

        $this->assertNotNull($stored);
        $this->assertSame(
            $this->service->computeRecordId('child.example.com.', 'DS', '12345 13 2 2bb183af5f22588179a53b0a98631fad1a292118'),
            $stored['id'],
            'the id must identify the stored value, not the submitted one'
        );
    }

    public function testFindStoredRecordReturnsNullWhenAbsent(): void
    {
        $this->powerDnsClient->method('getZone')->willReturn(['rrsets' => []]);

        $this->assertNull($this->service->findStoredRecord('example.com.', 'www.example.com.', 'A', '1.2.3.4'));
    }

    // --- A TTL belongs to the rrset: adding a value must not retime the others ---

    public function testCreateRecordWithoutTtlKeepsTheExistingRrsetTtl(): void
    {
        $this->powerDnsClient->method('getZone')->willReturn([
            'rrsets' => [
                ['name' => 'www.example.com.', 'type' => 'A', 'ttl' => 120, 'records' => [
                    ['content' => '1.2.3.4', 'disabled' => false],
                ]],
            ],
        ]);

        $captured = null;
        $this->powerDnsClient->method('updateRecords')
            ->willReturnCallback(function (string $zone, array $rrsets) use (&$captured): array {
                $captured = $rrsets;

                return [];
            });

        $this->service->createRecord('example.com.', 'A', 'www', null, '5.6.7.8');

        $this->assertSame(120, $captured[0]['ttl'], 'a second value must not push the rrset to the default TTL');
        $this->assertCount(2, $captured[0]['records']);
    }

    public function testCreateRecordWithoutTtlFallsBackToTheDefaultForANewRrset(): void
    {
        $this->powerDnsClient->method('getZone')->willReturn(['rrsets' => []]);

        $captured = null;
        $this->powerDnsClient->method('updateRecords')
            ->willReturnCallback(function (string $zone, array $rrsets) use (&$captured): array {
                $captured = $rrsets;

                return [];
            });

        $this->service->createRecord('example.com.', 'A', 'new', null, '5.6.7.8');

        $this->assertSame(RecordService::DEFAULT_TTL, $captured[0]['ttl']);
    }

    public function testCreateRecordWithAnExplicitTtlStillRetimesTheRrset(): void
    {
        $this->powerDnsClient->method('getZone')->willReturn([
            'rrsets' => [
                ['name' => 'www.example.com.', 'type' => 'A', 'ttl' => 120, 'records' => [
                    ['content' => '1.2.3.4', 'disabled' => false],
                ]],
            ],
        ]);

        $captured = null;
        $this->powerDnsClient->method('updateRecords')
            ->willReturnCallback(function (string $zone, array $rrsets) use (&$captured): array {
                $captured = $rrsets;

                return [];
            });

        $this->service->createRecord('example.com.', 'A', 'www', 900, '5.6.7.8');

        $this->assertSame(900, $captured[0]['ttl']);
    }

    // --- Rdata the nameserver cannot parse is caught here, not by a 500 ---

    public function testValidateRecordRejectsACaaValueThatIsNotABareValue(): void
    {
        $errors = $this->service->validateRecord('CAA', 'test', 3600, [
            'flags' => 0,
            'tag' => 'issue',
            'value' => '0 issue "letsencrypt.org"',
        ], 'example.com.');

        $this->assertArrayHasKey('value', $errors);
    }

    public function testValidateRecordAcceptsABareCaaValue(): void
    {
        $errors = $this->service->validateRecord('CAA', 'test', 3600, [
            'flags' => 0,
            'tag' => 'issue',
            'value' => 'letsencrypt.org',
        ], 'example.com.');

        $this->assertSame([], $errors);
    }

    public function testValidateRecordRejectsANonHexTlsaCertificate(): void
    {
        $errors = $this->service->validateRecord('TLSA', '_443._tcp.www', 3600, [
            'usage' => 3,
            'selector' => 1,
            'matching_type' => 1,
            'certificate' => '3 1 1 0123456789abcdef',
        ], 'example.com.');

        $this->assertArrayHasKey('certificate', $errors);
    }

    public function testValidateRecordRejectsANonHexDsDigest(): void
    {
        $errors = $this->service->validateRecord('DS', 'child', 3600, [
            'keytag' => 12345,
            'algorithm' => 13,
            'digest_type' => 2,
            'digest' => 'not a digest',
        ], 'example.com.');

        $this->assertArrayHasKey('digest', $errors);
    }

    /** The old record counts too, or the delegation could be edited away by changing its type. */
    public function testAnApexNsOrSoaCannotBeTurnedIntoAnotherRecord(): void
    {
        $this->powerDnsClient->method('getZone')->willReturn(['rrsets' => [
            ['name' => 'example.com.', 'type' => 'NS', 'ttl' => 3600, 'records' => [['content' => 'ns1.example.net.', 'disabled' => false]]],
            ['name' => 'example.com.', 'type' => 'SOA', 'ttl' => 3600, 'records' => [['content' => 'ns1.example.net. h.example.com. 1 1 1 1 1', 'disabled' => false]]],
        ]]);
        $this->powerDnsClient->expects($this->never())->method('updateRecords');
        $refused = 0;

        foreach ($this->service->getRecordsForZone('example.com.') as $record) {
            foreach ([
                fn () => $this->service->updateRecord('example.com.', $record['id'], 'x', 'TXT', 300, '"x"', $record['type'] === 'SOA'),
                fn () => $this->service->deleteRecord('example.com.', $record['id'], $record['type'] === 'SOA'),
            ] as $change) {
                try {
                    $change();
                } catch (RecordValidationException) {
                    $refused++;
                }
            }
        }

        $this->assertSame(4, $refused);
    }

    public function testBulkDeletionReportsEveryRecord(): void
    {
        $this->userDomainRepo->method('findByDomainName')->willReturn(['id' => 3, 'user_id' => 7, 'domain_name' => 'example.com']);
        $this->powerDnsClient->method('getZone')->willReturn(['rrsets' => [
            ['name' => 'a.example.com.', 'type' => 'A', 'ttl' => 300, 'records' => [['content' => '192.0.2.1', 'disabled' => false], ['content' => '192.0.2.2', 'disabled' => false]]],
        ]]);
        $this->webhookService->expects($this->exactly(2))->method('dispatch')
            ->with('record.deleted', $this->callback(static fn (array $d): bool => $d['zone'] === ['id' => '3', 'name' => 'example.com']), 7);

        $ids = array_column($this->service->getRecordsForZone('example.com.'), 'id');

        $this->assertSame(2, $this->service->deleteRecords('example.com.', $ids));
    }
}
