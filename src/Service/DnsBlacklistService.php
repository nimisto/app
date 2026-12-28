<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\DomainBlacklistedException;
use App\Repository\DnsBlacklistRepository;
use App\Service\Dns\IdnNormalizer;
use App\Service\Dns\PublicSuffixList;

/**
 * The domain blacklist: glob patterns (fnmatch) that bar a domain from being
 * added as a zone. Admin CRUD over the patterns plus the checkDomain() guard
 * ZoneService calls before creating any zone, and the built-in ban on public suffixes.
 *
 * @see DomainBlacklistedException thrown when a domain matches
 * @see \App\Repository\DnsBlacklistRepository the `dns_blacklist` table
 * @see ZoneService the caller of checkDomain()
 */
class DnsBlacklistService
{
    private const DEFAULT_PER_PAGE = 25;

    public function __construct(
        private DnsBlacklistRepository $dnsBlacklistRepository,
        private AuditLogService $auditLogService,
        private SettingsService $settingsService,
        private PublicSuffixList $publicSuffixList,
    ) {
    }

    private function getPerPage(): int
    {
        return $this->settingsService->getInt('pagination.items_per_page', self::DEFAULT_PER_PAGE);
    }

    /**
     * Add a blacklist pattern (lowercased/trimmed) with an optional reason and
     * audit-log it.
     *
     * @return int the new pattern id
     * @throws \InvalidArgumentException if the pattern already exists
     */
    public function addPattern(string $pattern, ?string $reason): int
    {
        $pattern = mb_strtolower(trim($pattern));

        if ($this->dnsBlacklistRepository->existsByPattern($pattern)) {
            throw new \InvalidArgumentException('admin.blacklist.duplicate');
        }

        $id = $this->dnsBlacklistRepository->create($pattern, $reason);

        $this->auditLogService->logAction('blacklist.add', 'blacklist', (string) $id, [
            'pattern' => $pattern,
            'reason' => $reason,
        ]);

        return $id;
    }

    /**
     * Delete a blacklist pattern by id and audit-log it.
     */
    public function removePattern(int $id): void
    {
        $this->dnsBlacklistRepository->delete($id);

        $this->auditLogService->logAction('blacklist.remove', 'blacklist', (string) $id);
    }

    /**
     * Every blacklist entry. Each is a `dns_blacklist` row – see
     * docs/architecture/02-database-schema.md.
     *
     * @return list<array<string, mixed>>
     */
    public function getAll(): array
    {
        return $this->dnsBlacklistRepository->findAll();
    }

    /**
     * One page of blacklist entries with optional search and sort. Each item is
     * a `dns_blacklist` row – see getAll().
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, total_pages: int}
     */
    public function getPaginated(int $page, int $perPage, ?string $search, string $sort): array
    {
        if ($perPage <= 0) {
            $perPage = $this->getPerPage();
        }

        return $this->dnsBlacklistRepository->findPaginated($page, $perPage, $search, $sort);
    }

    private function isDomainBlacklisted(string $domainName): bool
    {
        // Match on the ACE (punycode) form so an internationalized domain and
        // patterns authored in either script both compare correctly: the domain
        // and each pattern are normalized to ACE, so `*.рф` and `*.xn--p1ai`
        // both block `xn--80ahcs0aoj.xn--p1ai`. Non-convertible values fall back
        // to their original string.
        $domainName = mb_strtolower(trim($domainName));
        $domainName = IdnNormalizer::toAscii($domainName) ?? $domainName;
        $patterns = $this->dnsBlacklistRepository->getAllPatterns();

        foreach ($patterns as $pattern) {
            $pattern = IdnNormalizer::toAscii($pattern) ?? $pattern;

            if (fnmatch($pattern, $domainName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Guard used before zone creation: throw if the domain matches any
     * blacklist pattern (fnmatch, case-insensitive).
     *
     * @throws DomainBlacklistedException
     */
    public function checkDomain(string $domainName): void
    {
        if ($this->isDomainBlacklisted($domainName)) {
            throw new DomainBlacklistedException($domainName);
        }
    }

    /**
     * Refuse a public suffix such as `co.uk`: as a zone it would keep every other account from adding a name below it.
     * ZoneService does not ask for administrators, who may have a reason.
     *
     * @throws DomainBlacklistedException
     */
    public function checkPublicSuffix(string $domainName): void
    {
        if ($this->publicSuffixList->contains($domainName)) {
            throw new DomainBlacklistedException($domainName);
        }
    }
}
