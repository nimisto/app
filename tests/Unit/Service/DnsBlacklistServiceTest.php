<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Exception\DomainBlacklistedException;
use App\Repository\DnsBlacklistRepository;
use App\Service\AuditLogService;
use App\Service\Dns\PublicSuffixList;
use App\Service\DnsBlacklistService;
use App\Service\SettingsService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class DnsBlacklistServiceTest extends TestCase
{
    private DnsBlacklistRepository&MockObject $repository;
    private AuditLogService&MockObject $auditLogService;
    private SettingsService&MockObject $settingsService;
    private DnsBlacklistService $service;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(DnsBlacklistRepository::class);
        $this->auditLogService = $this->createMock(AuditLogService::class);
        $this->settingsService = $this->createMock(SettingsService::class);
        $this->settingsService->method('getInt')->willReturn(25);

        $this->service = new DnsBlacklistService(
            $this->repository,
            $this->auditLogService,
            $this->settingsService,
            new PublicSuffixList(dirname(__DIR__, 3) . '/config/public-suffixes.txt'),
        );
    }

    // --- addPattern ---

    public function testAddPatternCreatesAndLogs(): void
    {
        $this->repository->method('existsByPattern')->willReturn(false);
        $this->repository->expects($this->once())->method('create')
            ->with('*.evil.com', 'Spam domain')
            ->willReturn(1);

        $this->auditLogService->expects($this->once())->method('logAction')
            ->with('blacklist.add', $this->anything(), $this->anything(), $this->anything());

        $id = $this->service->addPattern('*.EVIL.COM', 'Spam domain');

        $this->assertSame(1, $id);
    }

    public function testAddPatternThrowsOnDuplicate(): void
    {
        $this->repository->expects($this->once())->method('existsByPattern')->with('*.evil.com')->willReturn(true);

        $this->expectException(\InvalidArgumentException::class);

        $this->service->addPattern('*.evil.com', null);
    }

    public function testAddPatternNormalizesToLowercase(): void
    {
        $this->repository->method('existsByPattern')->willReturn(false);
        $this->repository->expects($this->once())->method('create')
            ->with('example.com', null);

        $this->service->addPattern('  EXAMPLE.COM  ', null);
    }

    // --- removePattern ---

    public function testRemovePatternDeletesAndLogs(): void
    {
        $this->repository->expects($this->once())->method('delete')->with(5);
        $this->auditLogService->expects($this->once())->method('logAction')
            ->with('blacklist.remove', 'blacklist', '5');

        $this->service->removePattern(5);
    }

    // --- checkDomain ---

    public function testCheckDomainPassesForCleanDomain(): void
    {
        $this->repository->method('getAllPatterns')->willReturn(['*.evil.com', 'spam.org']);

        $this->service->checkDomain('good.example.com');

        $this->addToAssertionCount(1);
    }

    public function testCheckDomainThrowsForBlacklistedExact(): void
    {
        $this->repository->method('getAllPatterns')->willReturn(['spam.org']);

        $this->expectException(DomainBlacklistedException::class);

        $this->service->checkDomain('spam.org');
    }

    public function testCheckDomainThrowsForWildcardMatch(): void
    {
        $this->repository->method('getAllPatterns')->willReturn(['*.evil.com']);

        $this->expectException(DomainBlacklistedException::class);

        $this->service->checkDomain('sub.evil.com');
    }

    public function testCheckDomainIsCaseInsensitive(): void
    {
        $this->repository->method('getAllPatterns')->willReturn(['spam.org']);

        $this->expectException(DomainBlacklistedException::class);

        $this->service->checkDomain('SPAM.ORG');
    }

    public function testCheckDomainBlocksIdnViaCyrillicPattern(): void
    {
        // Pattern authored in Cyrillic; the domain arrives already ACE (as the
        // zone service converts it before calling). Both sides normalize to ACE,
        // so `*.рф` blocks `xn--80ahcs0aoj.xn--p1ai`.
        $this->repository->method('getAllPatterns')->willReturn(['*.рф']);

        $this->expectException(DomainBlacklistedException::class);

        $this->service->checkDomain('xn--80ahcs0aoj.xn--p1ai');
    }

    public function testCheckDomainBlocksIdnViaAcePattern(): void
    {
        // Pattern authored as punycode; a Unicode domain still matches.
        $this->repository->method('getAllPatterns')->willReturn(['*.xn--p1ai']);

        $this->expectException(DomainBlacklistedException::class);

        $this->service->checkDomain('педсайт.рф');
    }

    // --- getAll ---

    public function testGetAllDelegatesToRepository(): void
    {
        $patterns = [['id' => 1, 'pattern' => '*.test']];
        $this->repository->method('findAll')->willReturn($patterns);

        $this->assertSame($patterns, $this->service->getAll());
    }

    // --- getPaginated ---

    public function testGetPaginatedDelegatesToRepository(): void
    {
        $this->repository->method('findPaginated')->willReturn([
            'items' => [], 'total' => 0,
        ]);

        $result = $this->service->getPaginated(1, 10, 'test', 'newest');

        $this->assertArrayHasKey('items', $result);
    }

    public function testGetPaginatedUsesDefaultPerPageWhenZero(): void
    {
        $this->repository->expects($this->once())->method('findPaginated')
            ->with(1, 25, null, 'newest')
            ->willReturn(['items' => [], 'total' => 0]);

        $this->service->getPaginated(1, 0, null, 'newest');
    }

    // --- checkPublicSuffix ---

    public function testAPublicSuffixIsRefusedAndTheNamesBelowItAreNot(): void
    {
        $this->service->checkPublicSuffix('example.co.uk');

        $this->expectException(DomainBlacklistedException::class);
        $this->service->checkPublicSuffix('co.uk');
    }
}
