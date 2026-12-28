<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\ApiKeyRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;

/**
 * Resolves the REST API budget for a request: which account the Bearer token
 * belongs to, and how many requests per minute that account's user group allows.
 *
 * The budget belongs to the user group (`user_groups.api_rate_limit`, NULL =
 * unlimited) rather than being one number for the whole installation, because
 * Infrastructure-as-Code traffic scales with the size of the managed zone: a
 * Terraform plan reads once per resource. Lookups are cached briefly so the
 * limiter does not add a query to every API request.
 *
 * @see \App\EventSubscriber\ApiRateLimitSubscriber the consumer
 * @see UserGroupService::getApiRateLimit() the owner of the limit
 * @see ApiKeyService the hashing scheme used to match a token to its key row
 */
class ApiRateLimitResolver
{
    /**
     * Long enough to keep the limiter off the database on a burst, short enough
     * that an edited limit takes effect within a minute.
     */
    private const CACHE_TTL = 60;

    public function __construct(
        private ApiKeyRepository $apiKeyRepository,
        private ApiKeyService $apiKeyService,
        private UserGroupService $userGroupService,
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
        // Mirrors the `api_default` limiter in config/packages/rate_limiter.yaml,
        // which still guards unauthenticated traffic.
        private int $defaultLimit,
    ) {
    }

    /**
     * The rate-limiter bucket for a token, or null when it matches no key. Keyed
     * by the owning user so a customer cannot multiply their budget by minting
     * more keys. An expired key counts as unknown: it cannot authenticate, so it
     * must not earn the budget of an unlimited account.
     */
    public function resolveUserId(string $token): ?int
    {
        $key = $this->findKey($token);

        if ($key === null) {
            return null;
        }

        $expiresAt = $key['expires_at'] ?? null;
        if ($expiresAt !== null && new \DateTimeImmutable($expiresAt, new \DateTimeZone('UTC')) < $this->clock->now()) {
            return null;
        }

        return (int) $key['user_id'];
    }

    /**
     * Requests per minute for a user, or null when their group sets no limit.
     */
    public function limitForUser(int $userId): ?int
    {
        $item = $this->cache->getItem('api_rate_limit.user.' . $userId);

        if ($item->isHit()) {
            return $item->get();
        }

        $limit = $this->userGroupService->getApiRateLimit($userId);

        $item->set($limit);
        $item->expiresAfter(self::CACHE_TTL);
        $this->cache->save($item);

        return $limit;
    }

    /**
     * The platform-wide fallback, used for unauthenticated and unknown-key
     * requests.
     */
    public function defaultLimit(): int
    {
        return $this->defaultLimit;
    }

    /**
     * Match a raw token to its `api_keys` row, as the authenticator does.
     *
     * @return array<string, mixed>|null an `api_keys` row – see ApiKeyRepository::findById()
     */
    private function findKey(string $token): ?array
    {
        return $this->apiKeyRepository->findByKeyHash($this->apiKeyService->hashKey($token));
    }
}
