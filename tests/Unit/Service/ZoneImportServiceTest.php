<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\User;
use App\Service\AuditLogService;
use App\Service\RecordService;
use App\Service\ZoneImportService;
use App\Service\ZoneService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Contracts\Translation\TranslatorInterface;

class ZoneImportServiceTest extends TestCase
{
    private ZoneService&MockObject $zoneService;
    private RecordService&MockObject $recordService;
    private AuditLogService&MockObject $auditLog;

    /** @var list<array{type: string, name: string, ttl: int, content: string}> */
    private array $created = [];

    /** @var ?string Domain name passed to ZoneService::create */
    private ?string $createdDomain = null;

    /** Record inputs (by "type name") that should throw when created. */
    private string $failOn = '';

    protected function setUp(): void
    {
        $this->created = [];
        $this->createdDomain = null;
        $this->failOn = '';

        $this->zoneService = $this->createMock(ZoneService::class);
        $this->recordService = $this->createMock(RecordService::class);
        $this->auditLog = $this->createMock(AuditLogService::class);

        $this->zoneService->method('create')->willReturnCallback(
            function (User $user, string $name, ?int $nsGroupId): int {
                $this->createdDomain = $name;

                return 100;
            },
        );

        $this->recordService->method('createRecord')->willReturnCallback(
            function (string $zone, string $type, string $name, int $ttl, string $content): void {
                if ($this->failOn !== '' && $this->failOn === $type . ' ' . $name) {
                    throw new \RuntimeException('rejected by validator');
                }
                $this->created[] = ['type' => $type, 'name' => $name, 'ttl' => $ttl, 'content' => $content];
            },
        );
    }

    private function service(): ZoneImportService
    {
        return new ZoneImportService($this->zoneService, $this->recordService, $this->auditLog, new NullLogger(), $this->translator());
    }

    private function translator(): TranslatorInterface
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return $translator;
    }

    public function testARecordThatFailsValidationIsReportedAndNotCreated(): void
    {
        $this->recordService->method('parseContent')->willReturnCallback(
            static fn (string $type, string $content): array => ['address' => $content],
        );
        $this->recordService->method('validateRecord')->willReturnCallback(
            static fn (string $type, string $name, ?int $ttl, array $fields): array => $fields['address'] === '10.0.0.1'
                ? ['address' => 'record.error.private_ip_not_allowed']
                : [],
        );

        $result = $this->service()->importZone($this->user(), "intra IN A 10.0.0.1\nwww IN A 203.0.113.5\n", 'example.com', null);

        $this->assertSame(['www'], array_column($this->created, 'name'));
        $this->assertSame(1, $result['records_imported']);
        $this->assertSame(['A intra: record.error.private_ip_not_allowed'], $result['errors']);
    }

    private function user(): User&MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(7);

        return $user;
    }

    /**
     * @return array{type: string, name: string, ttl: int, content: string}|null
     */
    private function record(string $type, string $name): ?array
    {
        foreach ($this->created as $r) {
            if ($r['type'] === $type && $r['name'] === $name) {
                return $r;
            }
        }

        return null;
    }

    public function testImportsBasicRecordsAndSkipsSoaAndNs(): void
    {
        $zone = <<<ZONE
        \$TTL 3600
        @   IN  SOA ns1.example.com. admin.example.com. ( 1 7200 3600 1209600 3600 )
        @   IN  NS  ns1.example.com.
        @   IN  A   192.0.2.1
        www IN  A   192.0.2.2
        mail IN MX  10 mail.example.com.
        ZONE;

        $result = $this->service()->importZone($this->user(), $zone, 'example.com', null);

        $this->assertSame(100, $result['zone_id']);
        $this->assertSame(3, $result['records_imported']);
        $this->assertSame([], $result['errors']);

        // SOA + NS are not imported.
        $this->assertNull($this->record('SOA', '@'));
        $this->assertNull($this->record('NS', '@'));

        $this->assertSame('192.0.2.1', $this->record('A', '@')['content']);
        $this->assertSame('192.0.2.2', $this->record('A', 'www')['content']);
        $this->assertSame('10 mail.example.com.', $this->record('MX', 'mail')['content']);
    }

    public function testDomainDetectedFromSoaWhenNoOverride(): void
    {
        $zone = <<<ZONE
        \$TTL 3600
        example.org. IN SOA ns1.example.org. admin.example.org. ( 1 7200 3600 1209600 3600 )
        @ IN A 192.0.2.5
        ZONE;

        $result = $this->service()->importZone($this->user(), $zone, null, null);

        $this->assertSame('example.org', $this->createdDomain);
        $this->assertSame(1, $result['records_imported']);
    }

    public function testThrowsWhenDomainCannotBeDetermined(): void
    {
        // No SOA with a concrete owner name and no override.
        $zone = "@ IN A 192.0.2.9\n";

        $this->zoneService->expects($this->never())->method('create');

        $this->expectException(\InvalidArgumentException::class);
        $this->service()->importZone($this->user(), $zone, null, null);
    }

    public function testThrowsWhenOriginIsSyntacticallyInvalid(): void
    {
        // A single-label origin (no TLD) is not a valid domain name.
        $zone = "@ IN A 192.0.2.1\n";

        $this->zoneService->expects($this->never())->method('create');

        $this->expectException(\InvalidArgumentException::class);
        $this->service()->importZone($this->user(), $zone, 'notadomain', null);
    }

    public function testAcceptsIdnOrigin(): void
    {
        $zone = "@ IN A 192.0.2.1\n";

        // PowerDNS knows the zone by its ACE name only.
        $result = $this->service()->importZone($this->user(), $zone, 'педсайт.рф', null);

        $this->assertSame('xn--80ahcs0aoj.xn--p1ai', $this->createdDomain);
        $this->assertSame(1, $result['records_imported']);
    }

    public function testDomainOverrideIsLowercasedAndTrailingDotStripped(): void
    {
        $zone = "@ IN A 192.0.2.1\n";

        $this->service()->importZone($this->user(), $zone, 'Example.COM.', null);

        $this->assertSame('example.com', $this->createdDomain);
    }

    public function testTtlDirectiveAndPerRecordTtlAreApplied(): void
    {
        $zone = <<<ZONE
        \$TTL 7200
        @    IN A 192.0.2.1
        slow 300 IN A 192.0.2.2
        ZONE;

        $this->service()->importZone($this->user(), $zone, 'example.com', null);

        $this->assertSame(7200, $this->record('A', '@')['ttl']);
        $this->assertSame(300, $this->record('A', 'slow')['ttl']);
    }

    public function testCommentsAreStripped(): void
    {
        $zone = <<<ZONE
        ; this is a comment
        @ IN A 192.0.2.1 ; inline comment
        ZONE;

        $this->service()->importZone($this->user(), $zone, 'example.com', null);

        $this->assertSame('192.0.2.1', $this->record('A', '@')['content']);
        $this->assertSame(1, count($this->created));
    }

    public function testQuotedTxtContentIsPreserved(): void
    {
        $zone = '@ IN TXT "v=spf1 include:example.net ~all"' . "\n";

        $this->service()->importZone($this->user(), $zone, 'example.com', null);

        $this->assertSame('"v=spf1 include:example.net ~all"', $this->record('TXT', '@')['content']);
    }

    public function testSemicolonsInsideQuotesBelongToTheValue(): void
    {
        $zone = <<<'ZONE'
        _dmarc IN TXT "v=DMARC1; p=reject; rua=mailto:a@example.com" ; policy
        k1._domainkey IN TXT ( "v=DKIM1; k=rsa; "
            "p=MIIB(x)" ) ; key
        ZONE;

        $result = $this->service()->importZone($this->user(), $zone, 'example.com', null);

        $this->assertSame([], $result['errors']);
        $this->assertSame('"v=DMARC1; p=reject; rua=mailto:a@example.com"', $this->record('TXT', '_dmarc')['content']);
        $this->assertSame('"v=DKIM1; k=rsa; " "p=MIIB(x)"', $this->record('TXT', 'k1._domainkey')['content']);
    }

    public function testTtlUnits(): void
    {
        $zone = "\$TTL 1h\n@ IN A 192.0.2.1\nw 1d12h IN A 192.0.2.2\nx IN 5M A 192.0.2.3\n";

        $this->service()->importZone($this->user(), $zone, 'example.com', null);

        $this->assertSame([3600, 129600, 300], array_column($this->created, 'ttl'));
    }

    public function testNamesAndTargetsFollowTheOrigin(): void
    {
        $zone = <<<'ZONE'
        $ORIGIN example.com.
        @ IN SOA ns1 admin 1 7200 3600 1209600 3600
        @ IN MX 10 mail
        www IN CNAME @
        $ORIGIN lab.example.com.
            IN TXT inherited
        @ IN A 192.0.2.1
        a IN CNAME b
        $ORIGIN deep
        c IN SRV 1 2 443 d
        ZONE;

        $result = $this->service()->importZone($this->user(), $zone, null, null);

        $this->assertSame('example.com', $this->createdDomain);
        $this->assertSame([], $result['errors']);
        $this->assertSame([
            ['MX', '@', '10 mail.example.com.'],
            ['CNAME', 'www', 'example.com.'],
            ['TXT', 'www', '"inherited"'],
            ['A', 'lab', '192.0.2.1'],
            ['CNAME', 'a.lab', 'b.lab.example.com.'],
            ['SRV', 'c.deep.lab', '1 2 443 d.deep.lab.example.com.'],
        ], array_map(static fn (array $r): array => [$r['type'], $r['name'], $r['content']], $this->created));
    }

    public function testNamesThatLookLikeATypeOrANumber(): void
    {
        $zone = "mx IN A 192.0.2.1\n10 IN PTR host.example.net.\nIN PTR other.example.net.\n";

        $this->service()->importZone($this->user(), $zone, '2.0.192.in-addr.arpa', null);

        $this->assertSame(['mx', '10', '10'], array_column($this->created, 'name'));
    }

    public function testWhatIsNotImportedIsReported(): void
    {
        $zone = "@ IN HINFO a b\nwww.example.net. IN A 192.0.2.1\n@ IN A 192.0.2.2\n@ IN TXT ( \"open\"\n";

        $result = $this->service()->importZone($this->user(), $zone, 'example.com', null);

        $this->assertSame(1, $result['records_imported']);
        $this->assertCount(3, $result['errors']);
    }

    public function testUnknownRecordTypesAreSkipped(): void
    {
        $zone = <<<ZONE
        @ IN A 192.0.2.1
        @ IN HINFO "Intel" "Linux"
        ZONE;

        $result = $this->service()->importZone($this->user(), $zone, 'example.com', null);

        $this->assertSame(1, $result['records_imported']);
        $this->assertNull($this->record('HINFO', '@'));
    }

    public function testFqdnRecordNameIsReducedToShortName(): void
    {
        $zone = "www.example.com. IN A 192.0.2.2\n";

        $this->service()->importZone($this->user(), $zone, 'example.com', null);

        $this->assertNotNull($this->record('A', 'www'));
    }

    public function testApexFqdnNameResolvesToAt(): void
    {
        $zone = "example.com. IN A 192.0.2.1\n";

        $this->service()->importZone($this->user(), $zone, 'example.com', null);

        $this->assertNotNull($this->record('A', '@'));
    }

    public function testInheritsNameFromPreviousRecord(): void
    {
        // Second line omits the owner name and must inherit "www".
        $zone = <<<ZONE
        www IN A 192.0.2.2
            IN A 192.0.2.3
        ZONE;

        $this->service()->importZone($this->user(), $zone, 'example.com', null);

        $names = array_column($this->created, 'name');
        $this->assertSame(['www', 'www'], $names);
    }

    public function testFailedRecordIsCollectedAsErrorAndDoesNotAbortImport(): void
    {
        $this->failOn = 'A www';

        $zone = <<<ZONE
        @   IN A 192.0.2.1
        www IN A 192.0.2.2
        ZONE;

        $result = $this->service()->importZone($this->user(), $zone, 'example.com', null);

        $this->assertSame(1, $result['records_imported']);
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('A www', $result['errors'][0]);
        $this->assertStringContainsString('rejected by validator', $result['errors'][0]);
    }

    public function testAuditLogRecordsImport(): void
    {
        $this->auditLog->expects($this->once())->method('logAction')
            ->with(
                'zone.import',
                'zone',
                '100',
                $this->callback(static fn(array $d): bool => $d['domain_name'] === 'example.com' && $d['records_imported'] === 1),
            );

        $zone = "@ IN A 192.0.2.1\n";
        $this->service()->importZone($this->user(), $zone, 'example.com', null);
    }

    /** @return iterable<string, array{string, ?string, list<string>}> */
    public static function writtenWithoutTheFinalDot(): iterable
    {
        yield 'owner' => ["example.com IN SOA ns. h. 1 2 3 4 5\n  IN A 192.0.2.1\n", null, ['@ A 192.0.2.1']];
        yield 'origin' => ["\$ORIGIN example.com\n@ IN A 192.0.2.1\n@ IN MX 10 mail\n", 'example.com', ['@ A 192.0.2.1', '@ MX 10 mail.example.com.']];
        yield 'origin and SOA' => ["\$ORIGIN example.com\nexample.com IN SOA ns. h. 1 2 3 4 5\nwww.example.com IN A 192.0.2.1\n", null, ['www A 192.0.2.1']];
        yield 'target' => ["www IN CNAME host.example.com\n", 'example.com', ['www CNAME host.example.com.']];
    }

    /** @param list<string> $expected */
    #[\PHPUnit\Framework\Attributes\DataProvider('writtenWithoutTheFinalDot')]
    public function testANameThatEndsWithTheZoneIsAbsolute(string $file, ?string $domain, array $expected): void
    {
        $this->service()->importZone($this->user(), $file, $domain, null);

        $this->assertSame('example.com', $this->createdDomain);
        $this->assertSame($expected, $this->summary());
    }

    public function testRecordsAfterAnUnsupportedLineBelongToItsName(): void
    {
        $result = $this->service()->importZone($this->user(), "a IN A 192.0.2.1\nhost2 IN HINFO x y\n  IN A 192.0.2.2\ntxt IN SPF \"v=spf1 -all\"\n", 'example.com', null);

        $this->assertSame(['a A 192.0.2.1', 'host2 A 192.0.2.2'], $this->summary());
        $this->assertCount(2, $result['errors']);
    }

    public function testDelegationsBelowTheZoneAreImported(): void
    {
        $this->service()->importZone($this->user(), "@ IN NS ns1.old.example.\nsub IN NS ns1.partner.example.\n", 'example.com', null);

        $this->assertSame(['sub NS ns1.partner.example.'], $this->summary());
    }

    public function testByteOrderMarkCurrentOriginAndQuotesInsideText(): void
    {
        $result = $this->service()->importZone($this->user(), "\u{FEFF}\$TTL 60\n\$ORIGIN sub.example.com.\n\$ORIGIN @\nx IN TXT foo\"bar\"\n", 'example.com', null);

        $this->assertSame(['x.sub TXT "foo\"bar\""'], $this->summary());
        $this->assertSame(60, $this->created[0]['ttl']);
        $this->assertSame([], $result['errors']);
    }

    /** @return list<string> */
    private function summary(): array
    {
        return array_map(static fn (array $r): string => $r['name'] . ' ' . $r['type'] . ' ' . $r['content'], $this->created);
    }
}
