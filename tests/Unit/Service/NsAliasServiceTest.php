<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\NsGroupServerRepository;
use App\Repository\UserNsAliasRepository;
use App\Repository\UserRepository;
use App\Service\NsAliasService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class NsAliasServiceTest extends TestCase
{
    private UserNsAliasRepository&MockObject $aliasRepo;
    private NsGroupServerRepository&MockObject $serverRepo;
    private UserRepository&MockObject $userRepo;
    private NsAliasService $service;

    protected function setUp(): void
    {
        $this->aliasRepo = $this->createMock(UserNsAliasRepository::class);
        $this->serverRepo = $this->createMock(NsGroupServerRepository::class);
        $this->userRepo = $this->createMock(UserRepository::class);

        $this->service = new NsAliasService($this->aliasRepo, $this->serverRepo, $this->userRepo);
    }

    // --- getEffectiveSoaEmail (white-label SOA contact / RNAME) ---

    public function testEffectiveSoaEmailPrefersUserEmailWhenWhiteLabel(): void
    {
        $this->userRepo->expects($this->once())->method('findById')->with(1)
            ->willReturn(['soa_admin_email' => 'hostmaster@mycompany.com']);

        $result = $this->service->getEffectiveSoaEmail(1, 'hostmaster@example.com', true);

        $this->assertSame('hostmaster@mycompany.com', $result);
    }

    public function testEffectiveSoaEmailFallsBackToNsGroupWhenUserEmpty(): void
    {
        $this->userRepo->expects($this->once())->method('findById')->with(1)
            ->willReturn(['soa_admin_email' => null]);

        $result = $this->service->getEffectiveSoaEmail(1, 'hostmaster@example.com', true);

        $this->assertSame('hostmaster@example.com', $result);
    }

    public function testEffectiveSoaEmailIgnoresUserEmailWhenNotWhiteLabel(): void
    {
        // Without the white-label gate the user's column is never read.
        $this->userRepo->expects($this->never())->method('findById');

        $result = $this->service->getEffectiveSoaEmail(1, 'hostmaster@example.com', false);

        $this->assertSame('hostmaster@example.com', $result);
    }

    public function testEffectiveSoaEmailReturnsNullWhenNothingConfigured(): void
    {
        $this->userRepo->expects($this->once())->method('findById')->with(1)
            ->willReturn(['soa_admin_email' => '']);

        // null lets ZoneService::soaRname fall back to admin.{zone}
        $this->assertNull($this->service->getEffectiveSoaEmail(1, null, true));
    }

    // --- getEffectiveNsHostnames ---

    public function testGetEffectiveNsHostnamesWithoutAliases(): void
    {
        $this->aliasRepo->method('findByUserAndGroup')->willReturn([]);

        $servers = [
            ['id' => 1, 'hostname' => 'ns1.example.com'],
            ['id' => 2, 'hostname' => 'ns2.example.com'],
        ];

        $result = $this->service->getEffectiveNsHostnames(1, 1, $servers);

        $this->assertSame(['ns1.example.com.', 'ns2.example.com.'], $result);
    }

    public function testGetEffectiveNsHostnamesWithAliases(): void
    {
        // findByUserAndGroup returns [serverId => hostname]
        $this->aliasRepo->method('findByUserAndGroup')->willReturn([
            1 => 'ns1.mycompany.com',
        ]);

        $servers = [
            ['id' => 1, 'hostname' => 'ns1.example.com'],
            ['id' => 2, 'hostname' => 'ns2.example.com'],
        ];

        $result = $this->service->getEffectiveNsHostnames(1, 1, $servers);

        $this->assertSame(['ns1.mycompany.com.', 'ns2.example.com.'], $result);
    }

    public function testGetEffectiveNsHostnamesWithAliasesDisabled(): void
    {
        // With useAliases=false, aliases should not be loaded
        $this->aliasRepo->expects($this->never())->method('findByUserAndGroup');

        $servers = [
            ['id' => 1, 'hostname' => 'ns1.example.com'],
        ];

        $result = $this->service->getEffectiveNsHostnames(1, 1, $servers, false);

        $this->assertSame(['ns1.example.com.'], $result);
    }

    public function testGetEffectiveNsHostnamesAddsTrailingDot(): void
    {
        $this->aliasRepo->method('findByUserAndGroup')->willReturn([]);

        $servers = [
            ['id' => 1, 'hostname' => 'ns1.test.com.'], // already has dot
        ];

        $result = $this->service->getEffectiveNsHostnames(1, 1, $servers);

        $this->assertSame(['ns1.test.com.'], $result); // no double dot
    }

    // --- hasAliases ---

    public function testHasAliasesTrue(): void
    {
        $this->aliasRepo->expects($this->once())->method('hasAliases')->with(1)->willReturn(true);

        $this->assertTrue($this->service->hasAliases(1));
    }

    public function testHasAliasesFalse(): void
    {
        $this->aliasRepo->expects($this->once())->method('hasAliases')->with(1)->willReturn(false);

        $this->assertFalse($this->service->hasAliases(1));
    }

    // --- saveAliases ---

    public function testSaveAliasesAcceptsEmptyArray(): void
    {
        $this->aliasRepo->expects($this->once())->method('syncAliases')
            ->with(1, []);

        $errors = $this->service->saveAliases(1, []);

        $this->assertSame([], $errors);
    }

    public function testSaveAliasesAcceptsValidHostnames(): void
    {
        $this->aliasRepo->expects($this->once())->method('syncAliases');

        $errors = $this->service->saveAliases(1, [1 => 'ns1.example.com']);

        $this->assertSame([], $errors);
    }
}
