<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Exception\DnssecStateException;
use App\Exception\PowerDnsException;
use App\Repository\DnssecRetiredKeyRepository;
use App\Repository\UserDomainRepository;
use App\Service\AuditLogService;
use App\Service\DnssecService;
use App\Service\NotificationService;
use App\Service\PowerDnsClient;
use App\Service\RecordService;
use App\Service\WebhookService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Contracts\Translation\TranslatorInterface;

class DnssecServiceTest extends TestCase
{
    private PowerDnsClient&MockObject $pdnsClient;
    private UserDomainRepository&MockObject $userDomainRepo;
    private AuditLogService&MockObject $auditLogService;
    private DnssecRetiredKeyRepository&MockObject $retiredKeyRepo;
    private DnssecService $service;

    protected function setUp(): void
    {
        $this->pdnsClient = $this->createMock(PowerDnsClient::class);
        $this->userDomainRepo = $this->createMock(UserDomainRepository::class);
        $this->auditLogService = $this->createMock(AuditLogService::class);
        $this->retiredKeyRepo = $this->createMock(DnssecRetiredKeyRepository::class);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $recordService = $this->createStub(RecordService::class);
        $recordService->method('withZoneLock')->willReturnCallback(static fn(string $zone, callable $change): mixed => $change());

        $this->service = new DnssecService(
            $this->pdnsClient,
            $this->userDomainRepo,
            $this->auditLogService,
            $this->createMock(NotificationService::class),
            $this->createMock(WebhookService::class),
            $translator,
            new NullLogger(),
            $this->retiredKeyRepo,
            $recordService,
        );
    }

    // --- getDnssecStatus ---

    public function testGetDnssecStatusWhenEnabled(): void
    {
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 1, 'active' => true, 'keytype' => 'ksk', 'algorithm' => 'ECDSAP256SHA256', 'ds' => ['ds1']],
            ['id' => 2, 'active' => true, 'keytype' => 'zsk', 'algorithm' => 'ECDSAP256SHA256'],
            ['id' => 3, 'active' => false, 'keytype' => 'ksk'],
        ]);

        $result = $this->service->getDnssecStatus('example.com.');

        $this->assertTrue($result['enabled']);
        $this->assertCount(3, $result['keys']); // all keys returned, both active and inactive
        $this->assertNotEmpty($result['ds_records']);
    }

    public function testGetDnssecStatusWhenDisabled(): void
    {
        $this->pdnsClient->method('getCryptokeys')->willReturn([]);

        $result = $this->service->getDnssecStatus('example.com.');

        $this->assertFalse($result['enabled']);
        $this->assertSame([], $result['keys']);
        $this->assertSame([], $result['ds_records']);
    }

    // --- enableDnssec ---

    public function testEnableDnssecThrowsForSlaveZone(): void
    {
        $this->userDomainRepo->method('findById')->willReturn([
            'id' => 1, 'type' => 'slave',
        ]);

        $this->expectException(PowerDnsException::class);
        $this->expectExceptionMessage('slave');

        $this->service->enableDnssec(1, 'example.com.');
    }

    public function testEnableDnssecCreatesTwoKeys(): void
    {
        $this->userDomainRepo->method('findById')->willReturn([
            'id' => 1, 'type' => 'master', 'user_id' => 5,
        ]);

        $this->pdnsClient->expects($this->exactly(2))->method('createCryptokey')
            ->willReturn(['id' => 1, 'active' => true]);

        $this->userDomainRepo->expects($this->once())->method('updateDnssec')
            ->with(1, true);

        $this->pdnsClient->method('getZone')->willReturn($this->soaZone());

        // Enabling must propagate the signing change to the slaves:
        // rectify + SOA serial bump (re-PATCH the SOA) + NOTIFY.
        $this->pdnsClient->expects($this->once())->method('rectifyZone')->with('example.com.');
        $this->pdnsClient->expects($this->once())->method('updateRecords')
            ->with('example.com.', $this->callback(fn(array $rrsets): bool => ($rrsets[0]['type'] ?? null) === 'SOA'));
        $this->pdnsClient->expects($this->once())->method('notifySlaves')->with('example.com.');

        $this->service->enableDnssec(1, 'example.com.');
    }

    public function testEnableDnssecSwallowsPropagationFailure(): void
    {
        $this->userDomainRepo->method('findById')->willReturn([
            'id' => 1, 'type' => 'master', 'user_id' => 5,
        ]);
        $this->pdnsClient->method('createCryptokey')->willReturn(['id' => 1, 'active' => true]);

        // Both propagation legs blow up – neither may escape enableDnssec.
        $this->pdnsClient->method('rectifyZone')->willThrowException(new PowerDnsException('rectify boom', 500));
        $this->pdnsClient->method('getZone')->willReturn($this->soaZone());
        $this->pdnsClient->method('updateRecords')->willThrowException(new PowerDnsException('updateRecords boom', 500));

        // The flag write happened before propagation and must still stand.
        $this->userDomainRepo->expects($this->once())->method('updateDnssec')->with(1, true);

        $this->service->enableDnssec(1, 'example.com.');

        $this->addToAssertionCount(1);
    }

    // --- disableDnssec ---

    public function testDisableDnssecDeletesAllKeys(): void
    {
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 10], ['id' => 20], ['id' => 30],
        ]);

        $this->pdnsClient->expects($this->exactly(3))->method('deleteCryptokey');

        $this->userDomainRepo->method('findById')->willReturn([
            'id' => 1, 'user_id' => 5,
        ]);
        $this->userDomainRepo->expects($this->once())->method('updateDnssec')
            ->with(1, false);

        $this->pdnsClient->method('getZone')->willReturn($this->soaZone());

        // Disabling must also propagate, so the slaves drop the stale RRSIGs.
        $this->pdnsClient->expects($this->once())->method('rectifyZone')->with('example.com.');
        $this->pdnsClient->expects($this->once())->method('updateRecords')
            ->with('example.com.', $this->callback(fn(array $rrsets): bool => ($rrsets[0]['type'] ?? null) === 'SOA'));
        $this->pdnsClient->expects($this->once())->method('notifySlaves')->with('example.com.');

        $this->service->disableDnssec(1, 'example.com.');
    }

    // --- rotateKey ---

    public function testRotatingTheKskKeepsTheOldKeySigning(): void
    {
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 50, 'keytype' => 'ksk', 'active' => true],
            ['id' => 51, 'keytype' => 'zsk', 'active' => true],
        ]);
        $this->pdnsClient->method('getZone')->willReturn($this->soaZone());

        $this->pdnsClient->expects($this->once())->method('createCryptokey')
            ->with('example.com.', $this->callback(fn(array $key): bool => $key['keytype'] === 'ksk' && $key['active'] === true))
            ->willReturn(['id' => 99]);
        // The registrar still publishes the DS record of the old key.
        $this->pdnsClient->expects($this->never())->method('updateCryptokey');
        $this->pdnsClient->expects($this->never())->method('deleteCryptokey');
        $this->retiredKeyRepo->expects($this->never())->method('record');
        $this->pdnsClient->expects($this->once())->method('rectifyZone')->with('example.com.');
        $this->pdnsClient->expects($this->once())->method('updateRecords')
            ->with('example.com.', $this->callback(fn(array $rrsets): bool => ($rrsets[0]['type'] ?? null) === 'SOA'));
        $this->pdnsClient->expects($this->once())->method('notifySlaves')->with('example.com.');

        $this->service->rotateKey(1, 'example.com.', 'ksk');
    }

    public function testRotatingTheZskSchedulesTheOldKeyButKeepsItSigning(): void
    {
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 50, 'keytype' => 'ksk', 'active' => true],
            ['id' => 51, 'keytype' => 'zsk', 'active' => true],
        ]);
        $this->pdnsClient->method('getZone')->willReturn($this->soaZone());

        $this->pdnsClient->expects($this->never())->method('updateCryptokey');
        $this->retiredKeyRepo->expects($this->once())->method('record')
            ->with(1, 'example.com.', 51, 'zsk', $this->isString());

        $this->service->rotateKey(1, 'example.com.', 'zsk');
    }

    public function testASecondRotationOfTheSameTypeIsRefused(): void
    {
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 50, 'keytype' => 'ksk', 'active' => true],
            ['id' => 99, 'keytype' => 'ksk', 'active' => true],
        ]);
        $this->pdnsClient->expects($this->never())->method('createCryptokey');

        $this->expectException(DnssecStateException::class);
        $this->service->rotateKey(1, 'example.com.', 'ksk');
    }

    public function testCompletingTheKskRolloverSchedulesOnlyTheOldKey(): void
    {
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 50, 'keytype' => 'ksk', 'active' => true],
            ['id' => 99, 'keytype' => 'ksk', 'active' => true],
            ['id' => 51, 'keytype' => 'zsk', 'active' => true],
        ]);
        $this->pdnsClient->expects($this->never())->method('updateCryptokey');
        $this->retiredKeyRepo->expects($this->once())->method('record')
            ->with(1, 'example.com.', 50, 'ksk', $this->isString());

        $this->service->completeKskRollover(1, 'example.com.');
    }

    public function testCompletingIsRefusedWhenTheOldKeyIsScheduledAlready(): void
    {
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 50, 'keytype' => 'ksk', 'active' => true],
            ['id' => 99, 'keytype' => 'ksk', 'active' => true],
        ]);
        $this->retiredKeyRepo->method('findKeyIdsForZone')->willReturn([50]);
        $this->retiredKeyRepo->expects($this->never())->method('record');

        $this->expectException(DnssecStateException::class);
        $this->service->completeKskRollover(1, 'example.com.');
    }

    /**
     * @param list<int>    $retired
     * @param list<string> $ds
     */
    #[DataProvider('rolloverStates')]
    public function testStatusDuringAKskRollover(array $retired, string $state, array $ds): void
    {
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 50, 'keytype' => 'ksk', 'active' => true, 'ds' => ['1 13 2 AA']],
            ['id' => 51, 'keytype' => 'zsk', 'active' => true],
            ['id' => 99, 'keytype' => 'ksk', 'active' => true, 'ds' => ['2 13 2 BB']],
        ]);
        $this->retiredKeyRepo->method('findKeyIdsForZone')->willReturn($retired);

        $status = $this->service->getDnssecStatus('example.com.');

        $this->assertSame(['ksk' => $state, 'zsk' => 'none'], $this->service->getRolloverState($status));
        $this->assertSame($ds, $status['ds_records']);
        // The registrar page always shows the new key.
        $this->assertSame([2], array_column($this->service->buildRegistrarExport($status)['ds'], 'key_tag'));
    }

    /** @return iterable<string, array{list<int>, string, list<string>}> */
    public static function rolloverStates(): iterable
    {
        yield 'waits for the registrar' => [[], 'awaiting_ds', ['1 13 2 AA', '2 13 2 BB']];
        yield 'confirmed' => [[50], 'retiring', ['2 13 2 BB']];
    }

    // --- enableDnssec ---

    public function testEnablingIsRefusedForAZoneWithAliasRecords(): void
    {
        $this->pdnsClient->method('getZone')->willReturn(['rrsets' => [['name' => 'example.com.', 'type' => 'ALIAS']]]);
        $this->pdnsClient->expects($this->never())->method('createCryptokey');

        $this->expectException(DnssecStateException::class);
        $this->service->enableDnssec(1, 'example.com.');
    }

    public function testEnablingASignedZoneCreatesNoMoreKeys(): void
    {
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 50, 'keytype' => 'ksk', 'active' => true],
            ['id' => 51, 'keytype' => 'zsk', 'active' => true],
        ]);
        $this->pdnsClient->expects($this->never())->method('createCryptokey');

        $this->service->enableDnssec(1, 'example.com.');
    }

    public function testEnablingAgainAfterAHalfFailureCreatesTheMissingKeyAndPropagates(): void
    {
        // A KSK alone is reported as a CSK.
        $this->pdnsClient->method('getCryptokeys')->willReturn([['id' => 50, 'keytype' => 'csk', 'active' => true]]);
        $this->pdnsClient->method('getZone')->willReturn($this->soaZone());
        $this->pdnsClient->expects($this->once())->method('createCryptokey')
            ->with('example.com.', $this->callback(fn(array $key): bool => $key['keytype'] === 'zsk'));
        $this->pdnsClient->expects($this->once())->method('notifySlaves');

        $this->service->enableDnssec(1, 'example.com.');
    }

    public function testAZskRotationThatFailsHasRecordedTheOldKeyFirst(): void
    {
        $this->pdnsClient->method('getCryptokeys')->willReturn([['id' => 51, 'keytype' => 'zsk', 'active' => true]]);
        $this->pdnsClient->method('createCryptokey')->willThrowException(new PowerDnsException('timeout', 500));
        $this->retiredKeyRepo->expects($this->once())->method('record')->with(1, 'example.com.', 51, 'zsk', $this->isString());

        $this->expectException(PowerDnsException::class);
        $this->service->rotateKey(1, 'example.com.', 'zsk');
    }

    // --- cleanupRetiredKeys ---

    public function testCleanupDeletesPastGraceKeyDropsRowAndPropagatesOnce(): void
    {
        $this->retiredKeyRepo->method('findDueForZone')->willReturn([
            ['id' => 7, 'pdns_key_id' => 50, 'key_type' => 'ksk', 'retired_at' => '2026-07-01 00:00:00'],
        ]);
        // Live state: new KSK (99) plus the superseded one (50), which signs until now.
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 99, 'keytype' => 'ksk', 'active' => true],
            ['id' => 50, 'keytype' => 'ksk', 'active' => true],
        ]);
        $this->pdnsClient->method('getZone')->willReturn($this->soaZone());

        $this->pdnsClient->expects($this->once())->method('deleteCryptokey')->with('example.com.', 50);
        $this->retiredKeyRepo->expects($this->once())->method('delete')->with(7);
        // A real delete propagates the signing change exactly once.
        $this->pdnsClient->expects($this->once())->method('rectifyZone')->with('example.com.');
        $this->pdnsClient->expects($this->once())->method('notifySlaves')->with('example.com.');

        $deleted = $this->service->cleanupRetiredKeys(1, 'example.com.', '2026-07-14 00:00:00');

        $this->assertSame(1, $deleted);
    }

    public function testCleanupNeverDeletesTheNewestActiveKeyButDropsStaleRow(): void
    {
        $this->retiredKeyRepo->method('findDueForZone')->willReturn([
            ['id' => 7, 'pdns_key_id' => 50, 'key_type' => 'ksk', 'retired_at' => '2026-07-01 00:00:00'],
        ]);
        // No newer key has taken over from the recorded one.
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 40, 'keytype' => 'ksk', 'active' => true],
            ['id' => 50, 'keytype' => 'ksk', 'active' => true],
        ]);

        $this->pdnsClient->expects($this->never())->method('deleteCryptokey');
        // The stale tracking row is reconciled away; no propagation (nothing deleted).
        $this->retiredKeyRepo->expects($this->once())->method('delete')->with(7);
        $this->pdnsClient->expects($this->never())->method('rectifyZone');

        $this->assertSame(0, $this->service->cleanupRetiredKeys(1, 'example.com.', '2026-07-14 00:00:00'));
    }

    public function testCleanupNeverLeavesZeroLiveKeysOfAType(): void
    {
        $this->retiredKeyRepo->method('findDueForZone')->willReturn([
            ['id' => 7, 'pdns_key_id' => 50, 'key_type' => 'ksk', 'retired_at' => '2026-07-01 00:00:00'],
        ]);
        // The retired KSK is the ONLY live KSK (degenerate state) – must not be deleted.
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 50, 'keytype' => 'ksk', 'active' => false],
            ['id' => 60, 'keytype' => 'zsk', 'active' => true],
        ]);

        $this->pdnsClient->expects($this->never())->method('deleteCryptokey');
        $this->retiredKeyRepo->expects($this->never())->method('delete');

        $this->assertSame(0, $this->service->cleanupRetiredKeys(1, 'example.com.', '2026-07-14 00:00:00'));
    }

    public function testCleanupIsIdempotentWhenRecordedKeyIsAbsent(): void
    {
        $this->retiredKeyRepo->method('findDueForZone')->willReturn([
            ['id' => 7, 'pdns_key_id' => 50, 'key_type' => 'ksk', 'retired_at' => '2026-07-01 00:00:00'],
        ]);
        // The recorded key is already gone from PowerDNS.
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 99, 'keytype' => 'ksk', 'active' => true],
        ]);

        $this->pdnsClient->expects($this->never())->method('deleteCryptokey');
        // Stale row reconciled away, not counted as a delete, no propagation.
        $this->retiredKeyRepo->expects($this->once())->method('delete')->with(7);
        $this->pdnsClient->expects($this->never())->method('rectifyZone');

        $this->assertSame(0, $this->service->cleanupRetiredKeys(1, 'example.com.', '2026-07-14 00:00:00'));
    }

    public function testCleanupDryRunDeletesNothing(): void
    {
        $this->retiredKeyRepo->method('findDueForZone')->willReturn([
            ['id' => 7, 'pdns_key_id' => 50, 'key_type' => 'ksk', 'retired_at' => '2026-07-01 00:00:00'],
        ]);
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 99, 'keytype' => 'ksk', 'active' => true],
            ['id' => 50, 'keytype' => 'ksk', 'active' => false],
        ]);

        // Dry-run: no cryptokey delete, no row delete, no propagation, but it
        // still reports the one key that would be removed.
        $this->pdnsClient->expects($this->never())->method('deleteCryptokey');
        $this->retiredKeyRepo->expects($this->never())->method('delete');
        $this->pdnsClient->expects($this->never())->method('rectifyZone');

        $this->assertSame(1, $this->service->cleanupRetiredKeys(1, 'example.com.', '2026-07-14 00:00:00', true));
    }

    public function testCleanupNoDueRowsIsNoOp(): void
    {
        $this->retiredKeyRepo->method('findDueForZone')->willReturn([]);

        $this->pdnsClient->expects($this->never())->method('getCryptokeys');
        $this->pdnsClient->expects($this->never())->method('deleteCryptokey');

        $this->assertSame(0, $this->service->cleanupRetiredKeys(1, 'example.com.', '2026-07-14 00:00:00'));
    }

    public function testCleanupDeletesTwoSameTypeKeysWhileActiveSurvives(): void
    {
        // Two retired KSKs past grace (50, 51) plus one live active KSK (99).
        $this->retiredKeyRepo->method('findDueForZone')->willReturn([
            ['id' => 7, 'pdns_key_id' => 50, 'key_type' => 'ksk', 'retired_at' => '2026-07-01 00:00:00'],
            ['id' => 8, 'pdns_key_id' => 51, 'key_type' => 'ksk', 'retired_at' => '2026-07-02 00:00:00'],
        ]);
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 99, 'keytype' => 'ksk', 'active' => true],
            ['id' => 50, 'keytype' => 'ksk', 'active' => false],
            ['id' => 51, 'keytype' => 'ksk', 'active' => false],
        ]);
        $this->pdnsClient->method('getZone')->willReturn($this->soaZone());

        // Both retired keys are deleted; the active KSK (99) is never touched –
        // the running per-type count decrement (3 -> 2 -> 1) keeps letting the
        // second delete through without ever draining the type to zero.
        $deletedIds = [];
        $this->pdnsClient->expects($this->exactly(2))->method('deleteCryptokey')
            ->willReturnCallback(function (string $zone, int $id) use (&$deletedIds): void {
                $deletedIds[] = $id;
            });
        $deletedRows = [];
        $this->retiredKeyRepo->expects($this->exactly(2))->method('delete')
            ->willReturnCallback(function (int $id) use (&$deletedRows): void {
                $deletedRows[] = $id;
            });
        // A single propagation for the whole zone despite two deletes.
        $this->pdnsClient->expects($this->once())->method('rectifyZone')->with('example.com.');
        $this->pdnsClient->expects($this->once())->method('notifySlaves')->with('example.com.');

        $deleted = $this->service->cleanupRetiredKeys(1, 'example.com.', '2026-07-14 00:00:00');

        $this->assertSame(2, $deleted);
        $this->assertSame([50, 51], $deletedIds);
        $this->assertNotContains(99, $deletedIds);
        $this->assertSame([7, 8], $deletedRows);
    }

    public function testDisableDnssecWithNoKeysDoesNotFail(): void
    {
        $this->pdnsClient->method('getCryptokeys')->willReturn([]);
        $this->userDomainRepo->method('findById')->willReturn(['id' => 1, 'user_id' => 5]);

        $this->service->disableDnssec(1, 'example.com.');

        $this->addToAssertionCount(1);
    }

    // --- getDsRecords ---

    public function testGetDsRecordsReturnsDsArray(): void
    {
        $this->pdnsClient->method('getCryptokeys')->willReturn([
            ['id' => 1, 'active' => true, 'keytype' => 'ksk', 'ds' => ['ds-record-1', 'ds-record-2']],
        ]);

        $result = $this->service->getDsRecords('example.com.');

        $this->assertCount(2, $result);
    }

    public function testGetDsRecordsReturnsEmptyWhenNoDnssec(): void
    {
        $this->pdnsClient->method('getCryptokeys')->willReturn([]);

        $this->assertSame([], $this->service->getDsRecords('example.com.'));
    }

    // --- buildRegistrarExport ---

    public function testBuildRegistrarExportParsesDsFields(): void
    {
        $status = [
            'enabled' => true,
            'keys' => [
                [
                    'id' => 1, 'type' => 'ksk', 'active' => true,
                    'dnskey' => '257 3 13 AwEAAbcd',
                    'ds' => ['12345 13 2 ABCDEF0123456789', '12345 13 4 FEDCBA9876543210'],
                ],
            ],
            'ds_records' => ['12345 13 2 ABCDEF0123456789', '12345 13 4 FEDCBA9876543210'],
        ];

        $export = $this->service->buildRegistrarExport($status);

        $this->assertCount(2, $export['ds']);
        $this->assertSame(12345, $export['ds'][0]['key_tag']);
        $this->assertSame(13, $export['ds'][0]['algorithm']);
        $this->assertSame(2, $export['ds'][0]['digest_type']);
        $this->assertSame('ABCDEF0123456789', $export['ds'][0]['digest']);
        $this->assertSame('12345 13 2 ABCDEF0123456789', $export['ds'][0]['raw']);
        $this->assertSame(4, $export['ds'][1]['digest_type']);
    }

    public function testBuildRegistrarExportPutsSha256FirstAndSha1Last(): void
    {
        $ds = ['12345 13 1 AAAA', '12345 13 4 CCCC', '12345 13 2 BBBB'];
        $export = $this->service->buildRegistrarExport([
            'enabled' => true,
            'keys' => [['id' => 1, 'type' => 'ksk', 'active' => true, 'dnskey' => '257 3 13 AwEAAbcd', 'ds' => $ds]],
            'ds_records' => $ds,
        ]);

        $this->assertSame([2, 4, 1], array_column($export['ds'], 'digest_type'));
    }

    public function testBuildRegistrarExportParsesKskDnskeyOnly(): void
    {
        $status = [
            'enabled' => true,
            'keys' => [
                // ZSK first – it must never contribute DS or DNSKEY output.
                ['id' => 2, 'type' => 'zsk', 'active' => true, 'dnskey' => '256 3 13 zskpublickey', 'ds' => []],
                ['id' => 1, 'type' => 'ksk', 'active' => true, 'dnskey' => '257 3 13 kskpublickey', 'ds' => ['111 13 2 AAAA']],
            ],
            'ds_records' => ['111 13 2 AAAA'],
        ];

        $export = $this->service->buildRegistrarExport($status);

        $this->assertNotNull($export['dnskey']);
        $this->assertSame(257, $export['dnskey']['flags']);
        $this->assertSame(3, $export['dnskey']['protocol']);
        $this->assertSame(13, $export['dnskey']['algorithm']);
        $this->assertSame('kskpublickey', $export['dnskey']['public_key']);
        $this->assertSame('257 3 13 kskpublickey', $export['dnskey']['raw']);

        // DS comes only from the KSK; the ZSK is excluded entirely.
        $this->assertCount(1, $export['ds']);
        $this->assertSame(111, $export['ds'][0]['key_tag']);
    }

    public function testBuildRegistrarExportReturnsNullDnskeyWithoutActiveKsk(): void
    {
        $status = [
            'enabled' => false,
            'keys' => [
                ['id' => 1, 'type' => 'ksk', 'active' => false, 'dnskey' => '257 3 13 inactivekey', 'ds' => ['1 13 2 AA']],
                ['id' => 2, 'type' => 'zsk', 'active' => true, 'dnskey' => '256 3 13 zskkey', 'ds' => []],
            ],
            'ds_records' => [],
        ];

        $export = $this->service->buildRegistrarExport($status);

        $this->assertNull($export['dnskey']);
        $this->assertSame([], $export['ds']);
    }

    /**
     * A minimal PowerDNS zone payload carrying an apex SOA rrset, as returned
     * by `getZone()` and consumed by the internal SOA-serial bump.
     *
     * @return array{rrsets: list<array{name: string, type: string, ttl: int, records: list<array{content: string, disabled: bool}>}>}
     */
    private function soaZone(): array
    {
        return [
            'rrsets' => [
                [
                    'name' => 'example.com.',
                    'type' => 'SOA',
                    'ttl' => 3600,
                    'records' => [
                        ['content' => 'ns1.example.com. hostmaster.example.com. 1 10800 3600 604800 3600', 'disabled' => false],
                    ],
                ],
            ],
        ];
    }
}
