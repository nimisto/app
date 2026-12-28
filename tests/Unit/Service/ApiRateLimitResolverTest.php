<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\ApiKeyRepository;
use App\Service\ApiKeyService;
use App\Service\ApiRateLimitResolver;
use App\Service\UserGroupService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

class ApiRateLimitResolverTest extends TestCase
{
    private const DEFAULT_LIMIT = 60;
    private const TOKEN = 'nim_token';

    private ApiKeyRepository&MockObject $apiKeyRepository;
    private ApiKeyService&MockObject $apiKeyService;
    private UserGroupService&MockObject $userGroupService;
    private ApiRateLimitResolver $resolver;

    protected function setUp(): void
    {
        $this->apiKeyRepository = $this->createMock(ApiKeyRepository::class);
        $this->apiKeyService = $this->createMock(ApiKeyService::class);
        $this->userGroupService = $this->createMock(UserGroupService::class);

        $this->apiKeyService->method('hashKey')->willReturn('hmac-hash');

        $this->resolver = new ApiRateLimitResolver(
            $this->apiKeyRepository,
            $this->apiKeyService,
            $this->userGroupService,
            new ArrayAdapter(),
            new MockClock('2026-12-23 12:00:00', 'UTC'),
            self::DEFAULT_LIMIT,
        );
    }

    public function testResolvesTheOwnerFromTheCurrentHash(): void
    {
        // The subscriber used to hash the token with plain SHA256 while keys are
        // stored HMAC-hashed, so no key ever matched and every key got its own
        // budget instead of sharing the account's.
        $this->apiKeyRepository->method('findByKeyHash')
            ->willReturnMap([
                ['hmac-hash', ['id' => 1, 'user_id' => 42]],
            ]);

        $this->assertSame(42, $this->resolver->resolveUserId(self::TOKEN));
    }

    public function testAnExpiredKeyHasNoOwner(): void
    {
        $this->apiKeyRepository->method('findByKeyHash')->willReturnOnConsecutiveCalls(
            ['id' => 1, 'user_id' => 42, 'expires_at' => '2026-12-23 11:59:59'],
            ['id' => 1, 'user_id' => 42, 'expires_at' => '2026-12-23 12:00:01'],
        );

        $this->assertNull($this->resolver->resolveUserId(self::TOKEN));
        $this->assertSame(42, $this->resolver->resolveUserId(self::TOKEN));
    }

    public function testUnknownTokenHasNoOwner(): void
    {
        $this->apiKeyRepository->method('findByKeyHash')->willReturn(null);

        $this->assertNull($this->resolver->resolveUserId(self::TOKEN));
    }

    public function testGroupLimitWins(): void
    {
        $this->userGroupService->expects($this->once())->method('getApiRateLimit')->with(42)->willReturn(600);

        $this->assertSame(600, $this->resolver->limitForUser(42));
    }

    public function testTheLookupIsCached(): void
    {
        $this->userGroupService->expects($this->once())->method('getApiRateLimit')->willReturn(180);

        $this->assertSame(180, $this->resolver->limitForUser(42));
        $this->assertSame(180, $this->resolver->limitForUser(42), 'the second call must not query again');
    }

    public function testUnlimitedIsNullAndCachedToo(): void
    {
        $this->userGroupService->expects($this->once())->method('getApiRateLimit')->willReturn(null);

        $this->assertNull($this->resolver->limitForUser(42));
        $this->assertNull($this->resolver->limitForUser(42));
    }
}
