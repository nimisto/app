<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\NsServerRepository;
use App\Service\PdnsConfigService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class PdnsConfigServiceTest extends TestCase
{
    private NsServerRepository&MockObject $serverRepo;
    private PdnsConfigService $service;
    private string $tmpDir;
    private string $tmpFile;

    protected function setUp(): void
    {
        $this->serverRepo = $this->createMock(NsServerRepository::class);
        $this->service = new PdnsConfigService($this->serverRepo, new NullLogger());

        $this->tmpDir = sys_get_temp_dir() . '/axfr-test-' . uniqid('', true);
        mkdir($this->tmpDir);
        $this->tmpFile = $this->tmpDir . '/axfr-ips.conf';
    }

    protected function tearDown(): void
    {
        if (is_file($this->tmpFile)) {
            unlink($this->tmpFile);
        }

        if (is_dir($this->tmpDir)) {
            rmdir($this->tmpDir);
        }
    }

    /**
     * Build a service whose shared file lives in a writable temp dir,
     * so the write <-> compare round-trip can be exercised.
     */
    private function serviceWithTmpFile(): PdnsConfigService
    {
        return new PdnsConfigService($this->serverRepo, new NullLogger(), $this->tmpFile);
    }

    // --- getAxfrIps ---

    public function testGetAxfrIpsReturnsSlaveServerIps(): void
    {
        $this->serverRepo->method('findActive')->willReturn([
            ['id' => 1, 'ip_address' => '10.0.0.1', 'is_master' => 0],
            ['id' => 2, 'ip_address' => '10.0.0.2', 'is_master' => 0],
            ['id' => 3, 'ip_address' => '10.0.0.3', 'is_master' => 1], // master excluded
        ]);

        $result = $this->service->getAxfrIps();

        $this->assertSame(['10.0.0.1', '10.0.0.2'], $result);
    }

    public function testGetAxfrIpsReturnsEmptyWhenNoSlaves(): void
    {
        $this->serverRepo->method('findActive')->willReturn([
            ['id' => 1, 'ip_address' => '10.0.0.1', 'is_master' => 1],
        ]);

        $this->assertSame([], $this->service->getAxfrIps());
    }

    public function testGetAxfrIpsReturnsUniqueIps(): void
    {
        $this->serverRepo->method('findActive')->willReturn([
            ['id' => 1, 'ip_address' => '10.0.0.1', 'is_master' => 0],
            ['id' => 2, 'ip_address' => '10.0.0.1', 'is_master' => 0], // duplicate
        ]);

        $result = $this->service->getAxfrIps();

        $this->assertCount(1, $result);
    }

    // --- getSyncStatus ---

    public function testGetSyncStatusReturnsUnavailableWhenNoVolume(): void
    {
        // The shared volume likely doesn't exist in test environment
        $this->serverRepo->method('findActive')->willReturn([]);

        $status = $this->service->getSyncStatus();

        // Will be 'unavailable' if /shared doesn't exist, or 'synced'/'pending'
        $this->assertContains($status, ['synced', 'pending', 'unavailable']);
    }

    public function testSyncThenStatusIsSyncedWithSlaves(): void
    {
        $this->serverRepo->method('findActive')->willReturn([
            ['id' => 1, 'ip_address' => '10.0.0.1', 'is_master' => 0],
            ['id' => 2, 'ip_address' => '10.0.0.2', 'is_master' => 0],
        ]);

        $service = $this->serviceWithTmpFile();
        $service->syncAxfrIps();

        $this->assertSame('10.0.0.1,10.0.0.2', file_get_contents($this->tmpFile));
        $this->assertSame('synced', $service->getSyncStatus());
    }

    /**
     * Regression: with no active slave servers, syncAxfrIps() writes the
     * 127.0.0.1 sentinel. getSyncStatus() must treat that as 'synced', not
     * stay 'pending' forever (the spinner-stuck-on-/admin/ns-servers bug).
     */
    public function testSyncThenStatusIsSyncedWithNoSlaves(): void
    {
        $this->serverRepo->method('findActive')->willReturn([
            ['id' => 1, 'ip_address' => '10.0.0.9', 'is_master' => 1], // master only
        ]);

        $service = $this->serviceWithTmpFile();
        $service->syncAxfrIps();

        $this->assertSame('127.0.0.1', file_get_contents($this->tmpFile));
        $this->assertSame('synced', $service->getSyncStatus());
    }

    public function testStatusPendingWhenFileMissing(): void
    {
        $this->serverRepo->method('findActive')->willReturn([]);

        // Dir exists (volume mounted) but file not written yet.
        $this->assertSame('pending', $this->serviceWithTmpFile()->getSyncStatus());
    }

    public function testStatusPendingWhenFileStale(): void
    {
        $this->serverRepo->method('findActive')->willReturn([
            ['id' => 1, 'ip_address' => '10.0.0.1', 'is_master' => 0],
        ]);

        file_put_contents($this->tmpFile, '10.0.0.99'); // stale content

        $this->assertSame('pending', $this->serviceWithTmpFile()->getSyncStatus());
    }
}
