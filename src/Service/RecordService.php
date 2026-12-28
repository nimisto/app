<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\PowerDnsException;
use App\Exception\QuotaExceededException;
use App\Exception\RecordDuplicateException;
use App\Exception\RecordValidationException;
use App\Repository\UserDomainRepository;
use App\Service\Dns\IdnNormalizer;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * CRUD for the DNS records inside a zone, mediated entirely through the
 * PowerDNS rrset API (read-modify-write of whole rrsets, never direct SQL).
 * Every mutation is serialised per zone with a MySQL advisory lock, validates
 * record content per type and RFC rules (CNAME coexistence, apex-NS guard),
 * enforces the user group's record quota, and emits audit-log + webhook events.
 *
 * @see PowerDnsClient master PowerDNS HTTP API client
 * @see \App\Validator\DnsRecord\ValidRecord per-type record-content constraint
 * @see ZoneService zone-level operations
 */
class RecordService
{
    private const SUPPORTED_TYPES = [
        'A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SRV', 'CAA', 'PTR',
        'ALIAS', 'DNAME', 'DS', 'TLSA', 'SOA',
    ];

    private const LOCK_TIMEOUT = 5;

    /** TTL for a brand-new rrset whose creator did not ask for one. */
    public const DEFAULT_TTL = 3600;

    public function __construct(
        private PowerDnsClient $powerDnsClient,
        private UserGroupService $userGroupService,
        private AuditLogService $auditLogService,
        private WebhookService $webhookService,
        private UserDomainRepository $userDomainRepository,
        private LoggerInterface $logger,
        private Connection $connection,
        #[Autowire(service: 'doctrine.dbal.powerdns_connection')]
        private Connection $powerdnsConnection,
    ) {
    }

    /**
     * Runs $change while no record of the zone can be changed. For changes of the zone that
     * depend on its records or have to follow one another, such as signing it.
     *
     * @template T
     *
     * @param callable(): T $change must not lock the zone again
     *
     * @return T
     *
     * @throws PowerDnsException if the zone stays locked (503)
     */
    public function withZoneLock(string $pdnsZoneName, callable $change): mixed
    {
        if (!$this->acquireZoneLock($pdnsZoneName)) {
            throw new PowerDnsException('Could not acquire zone lock', 503);
        }

        try {
            return $change();
        } finally {
            $this->releaseZoneLock($pdnsZoneName);
        }
    }

    /**
     * Acquire a MySQL advisory lock for a zone to serialize record mutations.
     */
    private function acquireZoneLock(string $pdnsZoneName): bool
    {
        $lockName = 'nimisto_zone_' . md5($pdnsZoneName);
        $result = (int) $this->connection->fetchOne(
            'SELECT GET_LOCK(:name, :timeout)',
            ['name' => $lockName, 'timeout' => self::LOCK_TIMEOUT]
        );

        return $result === 1;
    }

    private function releaseZoneLock(string $pdnsZoneName): void
    {
        $lockName = 'nimisto_zone_' . md5($pdnsZoneName);
        $this->connection->fetchOne(
            'SELECT RELEASE_LOCK(:name)',
            ['name' => $lockName]
        );
    }

    /**
     * All records of a zone, flattened from PowerDNS rrsets to one entry per
     * record value. Unsupported rrset types are skipped. Each entry has keys:
     * `id` (stable 16-hex hash of name|type|content), `name` (FQDN),
     * `short_name` (name relative to the zone, "@" for apex), `type`, `ttl`,
     * `content` (raw PowerDNS content), `disabled`, and `fields` (the
     * parseContent() field breakdown).
     *
     * @return list<array<string, mixed>>
     * @throws PowerDnsException if the zone cannot be read from PowerDNS
     */
    public function getRecordsForZone(string $pdnsZoneName): array
    {
        $zone = $this->powerDnsClient->getZone($pdnsZoneName);

        return $this->buildRecordsFromRrsets($zone['rrsets'] ?? [], $pdnsZoneName);
    }

    /**
     * @param list<array<string, mixed>> $rrsets
     * @return list<array<string, mixed>>
     */
    private function buildRecordsFromRrsets(array $rrsets, string $pdnsZoneName): array
    {
        $records = [];

        foreach ($rrsets as $rrset) {
            $name = $rrset['name'] ?? '';
            $type = $rrset['type'] ?? '';
            $ttl = (int) ($rrset['ttl'] ?? 0);

            if (!in_array($type, self::SUPPORTED_TYPES, true)) {
                continue;
            }

            foreach ($rrset['records'] ?? [] as $record) {
                $content = $record['content'] ?? '';
                $disabled = $record['disabled'] ?? false;

                $records[] = [
                    'id' => $this->computeRecordId($name, $type, $content),
                    'name' => $name,
                    'short_name' => $this->computeShortName($name, $pdnsZoneName),
                    'type' => $type,
                    'ttl' => $ttl,
                    'content' => $content,
                    'disabled' => $disabled,
                    'fields' => $this->parseContent($type, $content),
                ];
            }
        }

        return $records;
    }

    /**
     * One record of a zone by its computed id, or null if absent. Entry shape
     * is the same as getRecordsForZone().
     *
     * @return array<string, mixed>|null
     * @throws PowerDnsException if the zone cannot be read from PowerDNS
     */
    public function getRecordById(string $pdnsZoneName, string $recordId): ?array
    {
        $records = $this->getRecordsForZone($pdnsZoneName);

        foreach ($records as $record) {
            if ($record['id'] === $recordId) {
                return $record;
            }
        }

        return null;
    }

    /**
     * The stored record for an fqdn/type/content triple, or null if absent.
     * Entry shape is the same as getRecordsForZone().
     *
     * Ids are derived from the stored content, and PowerDNS normalises some
     * values on write (it lowercases the hex digest of DS and TLSA records), so
     * an id computed from the submitted content can address a record that does
     * not exist. Callers that need the id of a record they just wrote must
     * resolve it through this method rather than {@see computeRecordId()}.
     *
     * @param string $fqdn    absolute record name, trailing dot included
     * @param string $content content as submitted, before backend normalisation
     *
     * @return array<string, mixed>|null
     * @throws PowerDnsException if the zone cannot be read from PowerDNS
     */
    public function findStoredRecord(string $pdnsZoneName, string $fqdn, string $type, string $content): ?array
    {
        $candidates = [];

        foreach ($this->getRecordsForZone($pdnsZoneName) as $record) {
            if ($record['name'] !== $fqdn || $record['type'] !== $type) {
                continue;
            }
            if ($record['content'] === $content) {
                return $record;
            }
            if (strcasecmp($record['content'], $content) === 0) {
                $candidates[] = $record;
            }
        }

        return $candidates[0] ?? null;
    }

    /**
     * Find a record by ID from pre-fetched rrsets (avoids extra API call).
     *
     * @param list<array<string, mixed>> $rrsets
     * @return array<string, mixed>|null
     */
    private function findRecordInRrsets(array $rrsets, string $pdnsZoneName, string $recordId): ?array
    {
        $records = $this->buildRecordsFromRrsets($rrsets, $pdnsZoneName);

        foreach ($records as $record) {
            if ($record['id'] === $recordId) {
                return $record;
            }
        }

        return null;
    }

    /**
     * Add a record to a zone. Builds the FQDN from $name, guards apex-NS edits
     * (only $canManageNs may touch the zone-root NS set), enforces the account
     * record quota when $userId is given, and rejects CNAME/other-type
     * coexistence per RFC 1035. Appends to the existing rrset under a per-zone
     * advisory lock, then audit-logs and dispatches the record.created webhook.
     *
     * @param int|null $ttl the record TTL, or null to inherit the TTL the rrset
     *                      already has (falling back to {@see DEFAULT_TTL} when
     *                      there is no rrset yet). A TTL lives on the rrset, not
     *                      on the single value, so passing one always rewrites it
     *                      for every value already at that name and type - null is
     *                      how a caller adding a value says it is not asking for
     *                      that.
     *
     * @throws RecordValidationException on a CNAME conflict, an apex-NS violation or an ALIAS in a signed zone
     * @throws RecordDuplicateException  if the rrset already holds this content
     * @throws QuotaExceededException    if the account record quota is reached
     * @throws PowerDnsException         on a PowerDNS API failure
     * @throws \RuntimeException         if the zone lock cannot be acquired
     */
    public function createRecord(string $pdnsZoneName, string $type, string $name, ?int $ttl, string $content, ?int $userId = null, bool $canManageNs = false): void
    {
        $fqdn = $this->buildFqdn($name, $pdnsZoneName);

        $this->assertCanManageRecord($type, $fqdn, $pdnsZoneName, $canManageNs);

        // The limit and the webhook belong to the owner, also when an administrator acts.
        if ($userId !== null) {
            $zoneRow = $this->userDomainRepository->findByDomainName(rtrim($pdnsZoneName, '.'));
            $userId = isset($zoneRow['user_id']) ? (int) $zoneRow['user_id'] : $userId;
        }

        $quotaLock = null;

        // Acquire advisory lock to serialize record mutations per zone
        $locked = $this->acquireZoneLock($pdnsZoneName);
        if (!$locked) {
            throw new \RuntimeException('Could not acquire zone lock. Please try again.');
        }

        try {
            // Single API call – reuse rrsets for quota check, CNAME validation, and record insertion
            $zone = $this->powerDnsClient->getZone($pdnsZoneName);
            $rrsets = $zone['rrsets'] ?? [];

            if ($userId !== null) {
                $quotaLock = $this->lockRecordQuota($rrsets, $userId, $pdnsZoneName);
            }

            // CNAME conflict detection per RFC 1035
            if ($type === 'CNAME') {
                if ($fqdn === $pdnsZoneName) {
                    throw new RecordValidationException(['name' => 'record.error.cname_at_apex']);
                }
                $this->checkCnameConflictFromRrsets($rrsets, $fqdn, null);
            } else {
                $this->checkCnameExistsFromRrsets($rrsets, $fqdn);
            }
            $this->assertAliasAllowed($type, $zone);

            // Find existing rrset for this name+type
            $existingRecords = [];
            $existingTtl = null;
            foreach ($rrsets as $rrset) {
                if ($rrset['name'] === $fqdn && $rrset['type'] === $type) {
                    $existingRecords = $rrset['records'] ?? [];
                    $existingTtl = isset($rrset['ttl']) ? (int) $rrset['ttl'] : null;
                    break;
                }
            }

            // A caller that did not ask for a TTL must not silently retime the
            // values already in the rrset: adding a second address to a 60-second
            // name used to push the whole set to the default hour.
            $effectiveTtl = $ttl ?? $existingTtl ?? self::DEFAULT_TTL;

            // PowerDNS rejects a duplicate value inside an rrset with a generic
            // API failure, which surfaced as a 500. Catch it here so the caller
            // can report a conflict instead. Compared case-insensitively: the
            // backend lowercases hex digests and hostnames anyway.
            foreach ($existingRecords as $existingRecord) {
                if (strcasecmp((string) ($existingRecord['content'] ?? ''), $content) === 0) {
                    throw new RecordDuplicateException(sprintf(
                        'Record %s %s %s already exists in zone %s',
                        $type,
                        $fqdn,
                        $content,
                        $pdnsZoneName
                    ));
                }
            }

            $existingRecords[] = ['content' => $content, 'disabled' => false];

            $this->powerDnsClient->updateRecords($pdnsZoneName, [
                [
                    'name' => $fqdn,
                    'type' => $type,
                    'ttl' => $effectiveTtl,
                    'changetype' => 'REPLACE',
                    'records' => $existingRecords,
                ],
            ]);
        } finally {
            if ($quotaLock !== null) {
                $this->releaseRecordQuota($quotaLock);
            }
            $this->releaseZoneLock($pdnsZoneName);
        }

        $this->logger->info('DNS record created: {type} {name} in zone {zone}', [
            'type' => $type,
            'name' => $fqdn,
            'zone' => $pdnsZoneName,
        ]);

        $this->auditLogService->logAction('record.create', 'record', null, [
            'zone' => $pdnsZoneName,
            'type' => $type,
            'name' => $fqdn,
            'content' => $content,
        ]);

        $this->dispatchRecordWebhook('record.created', $pdnsZoneName, $type, $fqdn, $content, $effectiveTtl, $userId);
    }

    /**
     * Change an existing record's content, ttl, or name/type (moving it across
     * rrsets when name/type change). Same apex-NS guard and CNAME-coexistence
     * checks as createRecord(), under the per-zone advisory lock; audit-logs and
     * dispatches record.updated.
     *
     * @throws RecordValidationException if the record is missing or a CNAME / apex-NS / ALIAS rule is violated
     * @throws PowerDnsException         if the lock cannot be acquired (503) or on a PowerDNS API failure
     */
    public function updateRecord(string $pdnsZoneName, string $recordId, string $name, string $type, int $ttl, string $content, bool $canManageNs = false): void
    {
        $fqdn = $this->buildFqdn($name, $pdnsZoneName);

        $this->assertCanManageRecord($type, $fqdn, $pdnsZoneName, $canManageNs);

        if (!$this->acquireZoneLock($pdnsZoneName)) {
            throw new PowerDnsException('Could not acquire zone lock for update', 503);
        }

        try {
            // Single API call – reuse for record lookup, CNAME checks, and rrset manipulation
            $zone = $this->powerDnsClient->getZone($pdnsZoneName);
            $rrsets = $zone['rrsets'] ?? [];

            $oldRecord = $this->findRecordInRrsets($rrsets, $pdnsZoneName, $recordId);

            if ($oldRecord === null) {
                throw new RecordValidationException(['general' => 'record.error.not_found']);
            }

            // The record being replaced counts too: turning an apex NS into a TXT removes the delegation.
            $this->assertCanManageRecord($oldRecord['type'], $oldRecord['name'], $pdnsZoneName, $canManageNs);

            // CNAME conflict detection per RFC 1035
            if ($type === 'CNAME') {
                if ($fqdn === $pdnsZoneName) {
                    throw new RecordValidationException(['name' => 'record.error.cname_at_apex']);
                }
                $this->checkCnameConflictFromRrsets($rrsets, $fqdn, $recordId);
            } else {
                $this->checkCnameExistsExcludingFromRrsets($rrsets, $fqdn, $recordId);
            }
            $this->assertAliasAllowed($type, $zone);

            $oldFqdn = $oldRecord['name'];
            $oldType = $oldRecord['type'];
            $oldContent = $oldRecord['content'];

            $sameFqdn = $oldFqdn === $fqdn;
            $sameType = $oldType === $type;

            if ($sameFqdn && $sameType) {
                // Same rrset – replace content in-place
                $newRecords = [];

                foreach ($rrsets as $rrset) {
                    if ($rrset['name'] === $fqdn && $rrset['type'] === $type) {
                        foreach ($rrset['records'] ?? [] as $rec) {
                            if ($rec['content'] === $oldContent) {
                                $newRecords[] = ['content' => $content, 'disabled' => false];
                            } else {
                                $newRecords[] = $rec;
                            }
                        }
                        break;
                    }
                }

                $this->powerDnsClient->updateRecords($pdnsZoneName, [
                    [
                        'name' => $fqdn,
                        'type' => $type,
                        'ttl' => $ttl,
                        'changetype' => 'REPLACE',
                        'records' => $newRecords,
                    ],
                ]);
            } else {
                // Cross-rrset move: delete from old, add to new
                $rrsetOps = [];

                // Remove from old rrset
                $oldRrsetRecords = [];
                foreach ($rrsets as $rrset) {
                    if ($rrset['name'] === $oldFqdn && $rrset['type'] === $oldType) {
                        foreach ($rrset['records'] ?? [] as $rec) {
                            if ($rec['content'] !== $oldContent) {
                                $oldRrsetRecords[] = $rec;
                            }
                        }
                        break;
                    }
                }

                if ($oldRrsetRecords === []) {
                    $rrsetOps[] = [
                        'name' => $oldFqdn,
                        'type' => $oldType,
                        'changetype' => 'DELETE',
                        'records' => [],
                    ];
                } else {
                    $rrsetOps[] = [
                        'name' => $oldFqdn,
                        'type' => $oldType,
                        'ttl' => $ttl,
                        'changetype' => 'REPLACE',
                        'records' => $oldRrsetRecords,
                    ];
                }

                // Add to new rrset
                $newRrsetRecords = [];
                foreach ($rrsets as $rrset) {
                    if ($rrset['name'] === $fqdn && $rrset['type'] === $type) {
                        $newRrsetRecords = $rrset['records'] ?? [];
                        break;
                    }
                }
                $newRrsetRecords[] = ['content' => $content, 'disabled' => false];

                $rrsetOps[] = [
                    'name' => $fqdn,
                    'type' => $type,
                    'ttl' => $ttl,
                    'changetype' => 'REPLACE',
                    'records' => $newRrsetRecords,
                ];

                $this->powerDnsClient->updateRecords($pdnsZoneName, $rrsetOps);
            }
        } finally {
            $this->releaseZoneLock($pdnsZoneName);
        }

        $this->logger->info('DNS record updated: {type} {name} in zone {zone}', [
            'type' => $type,
            'name' => $fqdn,
            'zone' => $pdnsZoneName,
        ]);

        $this->auditLogService->logAction('record.update', 'record', null, [
            'zone' => $pdnsZoneName,
            'type' => $type,
            'name' => $fqdn,
            'content' => $content,
        ]);

        $this->dispatchRecordWebhook('record.updated', $pdnsZoneName, $type, $fqdn, $content, $ttl);
    }

    /**
     * Remove one record from a zone (deleting the whole rrset when it was the
     * last value). No-op if the record id is not found. Apex-NS removal requires
     * $canManageNs. Audit-logs and dispatches record.deleted.
     *
     * @throws PowerDnsException         if the lock cannot be acquired (503) or on a PowerDNS API failure
     * @throws RecordValidationException on an apex-NS violation
     */
    public function deleteRecord(string $pdnsZoneName, string $recordId, bool $canManageNs = false): void
    {
        if (!$this->acquireZoneLock($pdnsZoneName)) {
            throw new PowerDnsException('Could not acquire zone lock for delete', 503);
        }

        try {
            // Single API call – reuse for record lookup and rrset manipulation
            $zone = $this->powerDnsClient->getZone($pdnsZoneName);
            $rrsets = $zone['rrsets'] ?? [];

            $record = $this->findRecordInRrsets($rrsets, $pdnsZoneName, $recordId);

            if ($record === null) {
                return;
            }

            // Apex NS records are the zone's delegation – only admins may remove them.
            $this->assertCanManageRecord($record['type'], $record['name'], $pdnsZoneName, $canManageNs);

            $rrsetRecords = [];
            $rrsetTtl = 0;

            foreach ($rrsets as $rrset) {
                if ($rrset['name'] === $record['name'] && $rrset['type'] === $record['type']) {
                    $rrsetTtl = (int) ($rrset['ttl'] ?? 0);
                    foreach ($rrset['records'] ?? [] as $rec) {
                        if ($rec['content'] !== $record['content']) {
                            $rrsetRecords[] = $rec;
                        }
                    }
                    break;
                }
            }

            if ($rrsetRecords === []) {
                // Last record in rrset – delete the whole rrset
                $this->powerDnsClient->updateRecords($pdnsZoneName, [
                    [
                        'name' => $record['name'],
                        'type' => $record['type'],
                        'changetype' => 'DELETE',
                        'records' => [],
                    ],
                ]);
            } else {
                // Replace without the deleted record
                $this->powerDnsClient->updateRecords($pdnsZoneName, [
                    [
                        'name' => $record['name'],
                        'type' => $record['type'],
                        'ttl' => $rrsetTtl,
                        'changetype' => 'REPLACE',
                        'records' => $rrsetRecords,
                    ],
                ]);
            }
        } finally {
            $this->releaseZoneLock($pdnsZoneName);
        }

        $this->logger->info('DNS record deleted: {type} {name} in zone {zone}', [
            'type' => $record['type'],
            'name' => $record['name'],
            'zone' => $pdnsZoneName,
        ]);

        $this->auditLogService->logAction('record.delete', 'record', null, [
            'zone' => $pdnsZoneName,
            'type' => $record['type'],
            'name' => $record['name'],
        ]);

        $this->dispatchRecordWebhook('record.deleted', $pdnsZoneName, $record['type'], $record['name'], $record['content'] ?? '');
    }

    /**
     * Bulk-remove records by id in one PowerDNS call, grouped per rrset. Rejects
     * the whole batch if any target is an apex-NS record the user may not manage.
     * Dispatches record.deleted for each.
     *
     * @param list<string> $recordIds
     * @return int number of records actually deleted
     * @throws PowerDnsException         if the lock cannot be acquired (503) or on a PowerDNS API failure
     * @throws RecordValidationException on an apex-NS violation
     */
    public function deleteRecords(string $pdnsZoneName, array $recordIds, bool $canManageNs = false): int
    {
        if ($recordIds === []) {
            return 0;
        }

        if (!$this->acquireZoneLock($pdnsZoneName)) {
            throw new PowerDnsException('Could not acquire zone lock for bulk delete', 503);
        }

        try {
            $records = $this->getRecordsForZone($pdnsZoneName);
            $toDelete = [];

            foreach ($records as $record) {
                if (in_array($record['id'], $recordIds, true)) {
                    $toDelete[] = $record;
                }
            }

            if ($toDelete === []) {
                return 0;
            }

            // Apex NS records are the zone's delegation – only admins may remove
            // them. Reject the whole batch rather than silently skipping.
            foreach ($toDelete as $record) {
                $this->assertCanManageRecord($record['type'], $record['name'], $pdnsZoneName, $canManageNs);
            }

            // Group by name+type to build efficient rrset operations
            $zone = $this->powerDnsClient->getZone($pdnsZoneName);
            $rrsetMap = [];
            foreach ($zone['rrsets'] ?? [] as $rrset) {
                $key = $rrset['name'] . '|' . $rrset['type'];
                $rrsetMap[$key] = $rrset;
            }

            // Track which records to remove per rrset
            $deleteMap = [];
            foreach ($toDelete as $record) {
                $key = $record['name'] . '|' . $record['type'];
                $deleteMap[$key][] = $record['content'];
            }

            $rrsetOps = [];
            foreach ($deleteMap as $key => $contentsToDelete) {
                if (!isset($rrsetMap[$key])) {
                    continue;
                }
                $rrset = $rrsetMap[$key];
                $remaining = [];
                foreach ($rrset['records'] ?? [] as $rec) {
                    if (!in_array($rec['content'], $contentsToDelete, true)) {
                        $remaining[] = $rec;
                    }
                }

                if ($remaining === []) {
                    $rrsetOps[] = [
                        'name' => $rrset['name'],
                        'type' => $rrset['type'],
                        'changetype' => 'DELETE',
                        'records' => [],
                    ];
                } else {
                    $rrsetOps[] = [
                        'name' => $rrset['name'],
                        'type' => $rrset['type'],
                        'ttl' => (int) ($rrset['ttl'] ?? 0),
                        'changetype' => 'REPLACE',
                        'records' => $remaining,
                    ];
                }
            }

            if ($rrsetOps !== []) {
                $this->powerDnsClient->updateRecords($pdnsZoneName, $rrsetOps);
            }
        } finally {
            $this->releaseZoneLock($pdnsZoneName);
        }

        $this->logger->info('Bulk deleted {count} DNS records in zone {zone}', [
            'count' => count($toDelete),
            'zone' => $pdnsZoneName,
        ]);

        $this->auditLogService->logAction('record.bulk_delete', 'record', null, [
            'zone' => $pdnsZoneName,
            'count' => count($toDelete),
        ]);

        foreach ($toDelete as $record) {
            $this->dispatchRecordWebhook('record.deleted', $pdnsZoneName, $record['type'], $record['name'], $record['content'] ?? '');
        }

        return count($toDelete);
    }

    /**
     * Assemble the PowerDNS content string for a record type from its form
     * fields (e.g. MX "priority host", CAA flags/tag/value, TXT quoting).
     * Hostname TARGETS (CNAME/NS/PTR/ALIAS/DNAME, MX host, SRV target) are
     * converted to their ACE (punycode) form so an internationalized target is
     * stored canonically; the MX null (".") and SRV no-service (".") sentinels
     * pass through unchanged. Non-hostname content (A/AAAA address, TXT, CAA,
     * DS digest, TLSA certificate) is never IDN-converted.
     *
     * @param array<string, mixed> $fields type-specific input fields
     * @throws \InvalidArgumentException for an unsupported record type
     */
    public function buildContent(string $type, array $fields): string
    {
        return match ($type) {
            'A', 'AAAA' => trim($fields['address'] ?? ''),
            'CNAME', 'NS', 'PTR', 'ALIAS', 'DNAME' => $this->ensureTrailingDot($this->aceTarget(trim($fields['hostname'] ?? ''))),
            'MX' => sprintf('%d %s', (int) ($fields['priority'] ?? 10), $this->ensureTrailingDot($this->aceTarget(trim($fields['host'] ?? '')))),
            'SRV' => sprintf(
                '%d %d %d %s',
                (int) ($fields['priority'] ?? 0),
                (int) ($fields['weight'] ?? 0),
                (int) ($fields['port'] ?? 0),
                $this->ensureTrailingDot($this->aceTarget(trim($fields['target'] ?? ''))),
            ),
            'CAA' => sprintf(
                '%d %s "%s"',
                (int) ($fields['flags'] ?? 0),
                trim($fields['tag'] ?? 'issue'),
                trim($fields['value'] ?? ''),
            ),
            'TXT' => $this->quoteTxt(trim($fields['value'] ?? '')),
            'DS' => sprintf(
                '%d %d %d %s',
                (int) ($fields['keytag'] ?? 0),
                (int) ($fields['algorithm'] ?? 0),
                (int) ($fields['digest_type'] ?? 0),
                trim($fields['digest'] ?? ''),
            ),
            'TLSA' => sprintf(
                '%d %d %d %s',
                (int) ($fields['usage'] ?? 0),
                (int) ($fields['selector'] ?? 0),
                (int) ($fields['matching_type'] ?? 0),
                trim($fields['certificate'] ?? ''),
            ),
            default => throw new \InvalidArgumentException(sprintf('Unsupported record type: %s', $type)),
        };
    }

    /**
     * Inverse of buildContent(): split a PowerDNS content string into the
     * type-specific form fields used by the edit UI.
     *
     * @return array<string, mixed> type-specific fields
     */
    public function parseContent(string $type, string $content): array
    {
        return match ($type) {
            'A', 'AAAA' => ['address' => $content],
            'CNAME', 'NS', 'PTR', 'ALIAS', 'DNAME' => ['hostname' => $content],
            'MX' => $this->parseMx($content),
            'SRV' => $this->parseSrv($content),
            'CAA' => $this->parseCaa($content),
            'TXT' => ['value' => $this->unquoteTxt($content)],
            'DS' => $this->parseDs($content),
            'TLSA' => $this->parseTlsa($content),
            'SOA' => ['content' => $content],
            default => ['content' => $content],
        };
    }

    /**
     * Resolve a record name (relative, "@", or already qualified) to the
     * absolute FQDN with trailing dot within the given zone. An internationalized
     * label is converted to its ACE (punycode) form so the result matches the
     * ACE zone name; the "@"/empty apex and "*" wildcard sentinels pass through.
     */
    public function buildFqdn(string $name, string $zoneName): string
    {
        $name = trim($name);
        // Convert an IDN label to ACE before the apex/suffix comparisons below,
        // so `почта` under an ACE zone resolves ACE-to-ACE.
        $name = IdnNormalizer::toAscii($name) ?? $name;
        $zoneName = rtrim($zoneName, '.');

        if ($name === '@' || $name === '') {
            return $zoneName . '.';
        }

        $name = rtrim($name, '.');

        if (str_ends_with($name, '.' . $zoneName)) {
            return $name . '.';
        }

        return $name . '.' . $zoneName . '.';
    }

    /**
     * Stable synthetic record id: first 16 hex chars of
     * sha256(name|type|content). PowerDNS has no per-record id, so this
     * identifies a single record value across requests.
     */
    public function computeRecordId(string $name, string $type, string $content): string
    {
        return substr(hash('sha256', $name . '|' . $type . '|' . $content), 0, 16);
    }

    /**
     * Validate a record's name, ttl, type, and type-specific fields before a
     * create/update. Apex NS is rejected unless $canManageNs. Hostname targets
     * (CNAME/NS/PTR/ALIAS/DNAME, MX host, SRV target) accept internationalized
     * (IDN) names, validated in their ACE (punycode) form.
     *
     * @param int|null             $ttl    the requested TTL, or null when the caller
     *                                     did not ask for one (nothing to check)
     * @param array<string, mixed> $fields type-specific input fields
     *
     * @return array<string, string> field => translation-key error map (empty when valid)
     */
    public function validateRecord(string $type, string $name, ?int $ttl, array $fields, string $pdnsZoneName, bool $canManageNs = false): array
    {
        $errors = [];

        if ($name === '') {
            $errors['name'] = 'record.error.name_required';
        }

        if ($ttl !== null && ($ttl < 0 || $ttl > 2147483647)) {
            $errors['ttl'] = 'record.error.ttl_invalid';
        }

        if (!in_array($type, self::SUPPORTED_TYPES, true) || $type === 'SOA') {
            $errors['type'] = 'record.error.type_invalid';
        } elseif ($type === 'NS' && $this->buildFqdn($name, $pdnsZoneName) === $pdnsZoneName && !$canManageNs) {
            $errors['type'] = 'record.error.ns_at_apex_not_allowed';
        }

        match ($type) {
            'A' => $this->validateA($fields, $errors),
            'AAAA' => $this->validateAaaa($fields, $errors),
            'CNAME', 'DNAME' => $this->validateHostname($fields, $errors, true),
            'NS', 'PTR' => $this->validateHostname($fields, $errors),
            'ALIAS' => $this->validateAlias($fields, $errors),
            'MX' => $this->validateMx($fields, $errors),
            'TXT' => $this->validateTxt($fields, $errors),
            'SRV' => $this->validateSrv($fields, $errors),
            'CAA' => $this->validateCaa($fields, $errors),
            'DS' => $this->validateDs($fields, $errors),
            'TLSA' => $this->validateTlsa($fields, $errors),
            default => null,
        };

        return $errors;
    }

    /**
     * Record types a user may pick. SOA is always system-managed. NS is offered
     * to everyone (for subdomain delegation); apex NS is gated at validation /
     * mutation time, not by hiding the type.
     *
     * @return list<string>
     */
    public function getSupportedTypes(): array
    {
        return array_values(array_filter(self::SUPPORTED_TYPES, fn(string $t): bool => $t !== 'SOA'));
    }

    /**
     * Guard apex NS records: the zone-root NS set is the delegation owned by the
     * NS group, so a user adding/changing/removing it breaks the domain. Only an
     * admin (canManageNs=true) may touch apex NS. Subdomain NS delegation (a
     * child zone pointed at other nameservers) is allowed for everyone.
     *
     * @throws RecordValidationException
     */
    private function assertCanManageRecord(string $type, string $fqdn, string $pdnsZoneName, bool $canManageNs): void
    {
        if ($type === 'SOA') {
            throw new RecordValidationException(['type' => 'record.error.type_invalid']);
        }

        if ($type === 'NS' && $fqdn === $pdnsZoneName && !$canManageNs) {
            throw new RecordValidationException(['type' => 'record.error.ns_at_apex_not_allowed']);
        }
    }

    /**
     * ALIAS and DNSSEC exclude each other: PowerDNS cannot sign the addresses it looks up.
     * The other direction is guarded by {@see DnssecService::enableDnssec()}.
     *
     * @param array<string, mixed> $zone zone as PowerDNS returns it
     *
     * @throws RecordValidationException
     */
    private function assertAliasAllowed(string $type, array $zone): void
    {
        if ($type === 'ALIAS' && ($zone['dnssec'] ?? false) === true) {
            throw new RecordValidationException(['type' => 'record.error.alias_with_dnssec']);
        }
    }

    /**
     * Runs $write if the records of a new zone fit into the limit of its owner. The quota
     * stays locked until $write returns, so parallel requests cannot pass the limit together.
     *
     * @template T
     *
     * @param array<int, array<string, mixed>> $rrsets PowerDNS rrsets the zone is going to have
     * @param callable(): T                    $write  creates the zone and its records
     *
     * @return T
     *
     * @throws QuotaExceededException if they do not fit; $write has not run
     * @throws \RuntimeException      if the quota lock cannot be acquired
     */
    public function withinRecordQuota(array $rrsets, int $userId, string $pdnsZoneName, callable $write): mixed
    {
        $lock = $this->lockRecordQuota($rrsets, $userId, $pdnsZoneName, 0);

        try {
            return $write();
        } finally {
            if ($lock !== null) {
                $this->releaseRecordQuota($lock);
            }
        }
    }

    /**
     * Checks that $adding more records fit and keeps the quota of the user locked, so that
     * parallel requests for different zones cannot pass the limit together.
     *
     * @param array<int, array<string, mixed>> $rrsets
     *
     * @return string|null the lock to release after the write; null without a limit
     */
    private function lockRecordQuota(array $rrsets, int $userId, string $currentZoneName, int $adding = 1): ?string
    {
        $maxRecords = $this->userGroupService->getMaxRecords($userId);

        if ($maxRecords === null) {
            return null;
        }

        $userLock = 'nimisto_quota_' . $userId;
        $acquired = (int) $this->connection->fetchOne(
            'SELECT GET_LOCK(:name, :timeout)',
            ['name' => $userLock, 'timeout' => self::LOCK_TIMEOUT]
        );

        if ($acquired !== 1) {
            throw new \RuntimeException('Could not acquire quota lock. Please try again.');
        }

        try {
            $this->doCheckRecordQuota($rrsets, $userId, $currentZoneName, $maxRecords, $adding);
        } catch (\Throwable $e) {
            $this->releaseRecordQuota($userLock);

            throw $e;
        }

        return $userLock;
    }

    private function releaseRecordQuota(string $userLock): void
    {
        $this->connection->fetchOne('SELECT RELEASE_LOCK(:name)', ['name' => $userLock]);
    }

    /**
     * @param list<array<string, mixed>> $rrsets
     */
    private function doCheckRecordQuota(array $rrsets, int $userId, string $currentZoneName, int $maxRecords, int $adding): void
    {
        // Count records in current zone from already-loaded rrsets
        $currentZoneCount = 0;
        foreach ($rrsets as $rrset) {
            if (in_array($rrset['type'] ?? '', self::SUPPORTED_TYPES, true)) {
                $currentZoneCount += count($rrset['records'] ?? []);
            }
        }

        // Get all other zone domain names for this user
        $currentDomain = rtrim($currentZoneName, '.');
        $otherDomains = $this->connection->fetchFirstColumn(
            "SELECT domain_name FROM user_domains
             WHERE user_id = :userId AND domain_name != :currentDomain AND status = 'active'",
            ['userId' => $userId, 'currentDomain' => $currentDomain],
        );

        // Count records in other zones via PowerDNS read-only DB
        $otherZonesCount = 0;
        if ($otherDomains !== []) {
            $placeholders = implode(',', array_fill(0, count($otherDomains), '?'));
            $types = implode(',', array_map(fn (string $t): string => "'" . $t . "'", self::SUPPORTED_TYPES));
            $otherZonesCount = (int) $this->powerdnsConnection->fetchOne(
                "SELECT COUNT(*) FROM records r
                 JOIN domains d ON d.id = r.domain_id
                 WHERE d.name IN ({$placeholders}) AND r.type IN ({$types})",
                array_values($otherDomains),
            );
        }

        $totalCount = $currentZoneCount + $otherZonesCount;

        if ($totalCount + $adding > $maxRecords) {
            throw new QuotaExceededException('records', $maxRecords);
        }
    }

    private function computeShortName(string $name, string $zoneName): string
    {
        $zoneName = rtrim($zoneName, '.');
        $fqdnZone = $zoneName . '.';

        if ($name === $fqdnZone) {
            return '@';
        }

        $suffix = '.' . $fqdnZone;
        if (str_ends_with($name, $suffix)) {
            return substr($name, 0, -strlen($suffix));
        }

        return $name;
    }

    private function ensureTrailingDot(string $hostname): string
    {
        if ($hostname === '') {
            return $hostname;
        }

        return str_ends_with($hostname, '.') ? $hostname : $hostname . '.';
    }

    /**
     * Convert a hostname record target to its ACE (punycode) form for storage,
     * leaving a non-convertible value unchanged. The MX null / SRV no-service
     * "." sentinel is pure ASCII and therefore passes through untouched.
     */
    private function aceTarget(string $value): string
    {
        return IdnNormalizer::toAscii($value) ?? $value;
    }

    /**
     * Validate that a hostname is a valid DNS name.
     * Allows trailing dot (FQDN format). Internationalized targets are accepted:
     * the name is converted to ACE first, then the ASCII label rules apply.
     *
     * @param bool $allowSpecial    `_` and `/`, for the target of a CNAME or DNAME, which need not be a host:
     *                              DKIM and certificate checks point at names such as `_x.example.net`,
     *                              classless reverse delegation (RFC 2317) at `1.0/25.2.0.192.in-addr.arpa`
     */
    private function isValidHostname(string $hostname, bool $allowSpecial = false): bool
    {
        // Remove trailing dot if present, then convert an IDN target to ACE so
        // the ASCII label checks below validate it; a non-convertible value is
        // rejected.
        $hostname = rtrim($hostname, '.');

        $ascii = IdnNormalizer::toAscii($hostname);
        if ($ascii === null) {
            return false;
        }
        $hostname = $ascii;

        if ($hostname === '') {
            return false;
        }

        // Max total length 253 characters (without trailing dot)
        if (strlen($hostname) > 253) {
            return false;
        }

        // Split into labels
        $labels = explode('.', $hostname);

        foreach ($labels as $label) {
            $len = strlen($label);
            if ($allowSpecial) {
                $label = strtr($label, '_/', 'aa');
            }

            // Each label must be 1-63 characters
            if ($len < 1 || $len > 63) {
                return false;
            }

            // Label must start with alphanumeric
            if (!preg_match('/^[a-zA-Z0-9]/', $label)) {
                return false;
            }

            // Label must end with alphanumeric
            if (!preg_match('/[a-zA-Z0-9]$/', $label)) {
                return false;
            }

            // Label can only contain alphanumeric and hyphens
            if (!preg_match('/^[a-zA-Z0-9-]+$/', $label)) {
                return false;
            }
        }

        return true;
    }

    private function quoteTxt(string $value): string
    {
        if ($value === '') {
            return '""';
        }

        // Already quoted
        if (str_starts_with($value, '"') && str_ends_with($value, '"')) {
            return $value;
        }

        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }

    private function unquoteTxt(string $content): string
    {
        // Remove surrounding quotes
        if (str_starts_with($content, '"') && str_ends_with($content, '"')) {
            $content = substr($content, 1, -1);
        }

        return str_replace(['\\\\', '\\"'], ['\\', '"'], $content);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseMx(string $content): array
    {
        $parts = explode(' ', $content, 2);

        return [
            'priority' => (int) ($parts[0] ?? 10),
            'host' => $parts[1] ?? '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseSrv(string $content): array
    {
        $parts = explode(' ', $content, 4);

        return [
            'priority' => (int) ($parts[0] ?? 0),
            'weight' => (int) ($parts[1] ?? 0),
            'port' => (int) ($parts[2] ?? 0),
            'target' => $parts[3] ?? '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseCaa(string $content): array
    {
        // Format: flags tag "value"
        if (preg_match('/^(\d+)\s+(\S+)\s+"(.*)"$/', $content, $m)) {
            return [
                'flags' => (int) $m[1],
                'tag' => $m[2],
                'value' => $m[3],
            ];
        }

        $parts = explode(' ', $content, 3);

        return [
            'flags' => (int) ($parts[0] ?? 0),
            'tag' => $parts[1] ?? 'issue',
            'value' => trim($parts[2] ?? '', '"'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseDs(string $content): array
    {
        $parts = explode(' ', $content, 4);

        return [
            'keytag' => (int) ($parts[0] ?? 0),
            'algorithm' => (int) ($parts[1] ?? 0),
            'digest_type' => (int) ($parts[2] ?? 0),
            'digest' => $parts[3] ?? '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseTlsa(string $content): array
    {
        $parts = explode(' ', $content, 4);

        return [
            'usage' => (int) ($parts[0] ?? 0),
            'selector' => (int) ($parts[1] ?? 0),
            'matching_type' => (int) ($parts[2] ?? 0),
            'certificate' => $parts[3] ?? '',
        ];
    }

    /**
     * @param array<string, mixed>  $fields
     * @param array<string, string> $errors
     */
    private function validateA(array $fields, array &$errors): void
    {
        $address = trim($fields['address'] ?? '');
        if ($address === '' || filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) === false) {
            $errors['address'] = 'record.error.ipv4_invalid';
        } elseif (filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4 | \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE) === false) {
            $errors['address'] = 'record.error.private_ip_not_allowed';
        }
    }

    /**
     * @param array<string, mixed>  $fields
     * @param array<string, string> $errors
     */
    private function validateAaaa(array $fields, array &$errors): void
    {
        $address = trim($fields['address'] ?? '');
        if ($address === '' || filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) === false) {
            $errors['address'] = 'record.error.ipv6_invalid';
        } elseif (filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6 | \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE) === false) {
            $errors['address'] = 'record.error.private_ip_not_allowed';
        }
    }

    /**
     * @param array<string, mixed>  $fields
     * @param array<string, string> $errors
     */
    private function validateHostname(array $fields, array &$errors, bool $allowSpecial = false): void
    {
        $hostname = trim($fields['hostname'] ?? '');
        if ($hostname === '') {
            $errors['hostname'] = 'record.error.hostname_required';
        } elseif (!$this->isValidHostname($hostname, $allowSpecial)) {
            $errors['hostname'] = 'record.error.hostname_invalid';
        }
    }

    /**
     * The server resolves an ALIAS target itself, so a name without a dot would be looked up
     * in its own network.
     *
     * @param array<string, mixed>  $fields
     * @param array<string, string> $errors
     */
    private function validateAlias(array $fields, array &$errors): void
    {
        $this->validateHostname($fields, $errors);
        if (!isset($errors['hostname']) && !str_contains(rtrim(trim($fields['hostname'] ?? ''), '.'), '.')) {
            $errors['hostname'] = 'record.error.hostname_invalid';
        }
    }

    /**
     * @param array<string, mixed>  $fields
     * @param array<string, string> $errors
     */
    private function validateMx(array $fields, array &$errors): void
    {
        $priority = $fields['priority'] ?? null;
        if ($priority === null || $priority === '' || (int) $priority < 0 || (int) $priority > 65535) {
            $errors['priority'] = 'record.error.priority_invalid';
        }

        $host = trim($fields['host'] ?? '');
        if ($host === '') {
            $errors['host'] = 'record.error.hostname_required';
        } elseif ($host === '.') {
            // Null MX (RFC 7505) - only valid with priority 0
            if ((int) ($priority ?? 0) !== 0) {
                $errors['host'] = 'record.error.null_mx_priority';
            }
        } elseif (!$this->isValidHostname($host)) {
            $errors['host'] = 'record.error.hostname_invalid';
        }
    }

    /**
     * @param array<string, mixed>  $fields
     * @param array<string, string> $errors
     */
    private function validateTxt(array $fields, array &$errors): void
    {
        $value = trim($fields['value'] ?? '');

        if ($value === '') {
            $errors['value'] = 'record.error.value_required';

            return;
        }

        // RFC 4408: single TXT string max 255 bytes; PowerDNS auto-chunks but we validate input
        if (strlen($value) > 4096) {
            $errors['value'] = 'record.error.txt_too_long';

            return;
        }

        // Reject null bytes and other control chars (except tab)
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
            $errors['value'] = 'record.error.txt_invalid_chars';
        }
    }

    /**
     * @param array<string, mixed>  $fields
     * @param array<string, string> $errors
     */
    private function validateSrv(array $fields, array &$errors): void
    {
        $priority = $fields['priority'] ?? null;
        if ($priority === null || $priority === '' || (int) $priority < 0 || (int) $priority > 65535) {
            $errors['priority'] = 'record.error.priority_invalid';
        }

        $weight = $fields['weight'] ?? null;
        if ($weight === null || $weight === '' || (int) $weight < 0 || (int) $weight > 65535) {
            $errors['weight'] = 'record.error.weight_invalid';
        }

        $port = $fields['port'] ?? null;
        if ($port === null || $port === '' || (int) $port < 0 || (int) $port > 65535) {
            $errors['port'] = 'record.error.port_invalid';
        }

        $target = trim($fields['target'] ?? '');
        if ($target === '') {
            $errors['target'] = 'record.error.hostname_required';
        } elseif ($target !== '.' && !$this->isValidHostname($target)) {
            // "." is valid for SRV (means "no service available")
            $errors['target'] = 'record.error.hostname_invalid';
        }
    }

    /**
     * @param array<string, mixed>  $fields
     * @param array<string, string> $errors
     */
    private function validateCaa(array $fields, array &$errors): void
    {
        $flags = $fields['flags'] ?? null;
        if ($flags === null || $flags === '' || (int) $flags < 0 || (int) $flags > 255) {
            $errors['flags'] = 'record.error.flags_invalid';
        }

        $tag = trim($fields['tag'] ?? '');
        if (!in_array($tag, ['issue', 'issuewild', 'iodef'], true)) {
            $errors['tag'] = 'record.error.caa_tag_invalid';
        }

        $value = trim($fields['value'] ?? '');
        if ($value === '') {
            $errors['value'] = 'record.error.value_required';
        } elseif (preg_match('/^[^\s";]*(?:\s*;\s*[^\s";]*)*$/', $value) !== 1) {
            // A value may carry parameters after a semicolon, `ca.example; validationmethods=dns-01`.
            // Other whitespace or a quote means that the caller sent the whole `0 issue "ca"`
            // string as the value, which the nameserver refuses.
            $errors['value'] = 'record.error.caa_value_invalid';
        }
    }

    /**
     * @param array<string, mixed>  $fields
     * @param array<string, string> $errors
     */
    private function validateDs(array $fields, array &$errors): void
    {
        $keytag = $fields['keytag'] ?? null;
        if ($keytag === null || $keytag === '' || (int) $keytag < 0 || (int) $keytag > 65535) {
            $errors['keytag'] = 'record.error.keytag_invalid';
        }

        $algorithm = $fields['algorithm'] ?? null;
        if ($algorithm === null || $algorithm === '' || (int) $algorithm < 0 || (int) $algorithm > 255) {
            $errors['algorithm'] = 'record.error.algorithm_invalid';
        }

        $digestType = $fields['digest_type'] ?? null;
        if ($digestType === null || $digestType === '' || (int) $digestType < 0 || (int) $digestType > 255) {
            $errors['digest_type'] = 'record.error.digest_type_invalid';
        }

        $digest = trim($fields['digest'] ?? '');
        if ($digest === '') {
            $errors['digest'] = 'record.error.value_required';
        } elseif (preg_match('/^[0-9a-fA-F]+$/', $digest) !== 1) {
            $errors['digest'] = 'record.error.hex_invalid';
        }
    }

    /**
     * @param array<string, mixed>  $fields
     * @param array<string, string> $errors
     */
    private function validateTlsa(array $fields, array &$errors): void
    {
        $usage = $fields['usage'] ?? null;
        if ($usage === null || $usage === '' || (int) $usage < 0 || (int) $usage > 3) {
            $errors['usage'] = 'record.error.usage_invalid';
        }

        $selector = $fields['selector'] ?? null;
        if ($selector === null || $selector === '' || (int) $selector < 0 || (int) $selector > 1) {
            $errors['selector'] = 'record.error.selector_invalid';
        }

        $matchingType = $fields['matching_type'] ?? null;
        if ($matchingType === null || $matchingType === '' || (int) $matchingType < 0 || (int) $matchingType > 2) {
            $errors['matching_type'] = 'record.error.matching_type_invalid';
        }

        $cert = trim($fields['certificate'] ?? '');
        if ($cert === '') {
            $errors['certificate'] = 'record.error.value_required';
        } elseif (preg_match('/^[0-9a-fA-F]+$/', $cert) !== 1) {
            $errors['certificate'] = 'record.error.hex_invalid';
        }
    }

    /**
     * Check if a CNAME record already exists at this name (when adding a non-CNAME record).
     *
     * @param list<array<string, mixed>> $rrsets Pre-fetched rrsets
     */
    private function checkCnameExistsFromRrsets(array $rrsets, string $fqdn): void
    {
        foreach ($rrsets as $rrset) {
            if ($rrset['name'] === $fqdn && $rrset['type'] === 'CNAME' && !empty($rrset['records'])) {
                throw new RecordValidationException(['name' => 'record.error.cname_conflict']);
            }
        }
    }

    /**
     * Check that no other records exist at this name (when adding a CNAME).
     * Per RFC 1035, CNAME cannot coexist with any other record type at the same name.
     *
     * @param list<array<string, mixed>> $rrsets Pre-fetched rrsets
     */
    private function checkCnameConflictFromRrsets(array $rrsets, string $fqdn, ?string $excludeRecordId): void
    {
        foreach ($rrsets as $rrset) {
            if ($rrset['name'] !== $fqdn) {
                continue;
            }
            if ($rrset['type'] === 'CNAME') {
                continue;
            }
            foreach ($rrset['records'] ?? [] as $rec) {
                $recId = $this->computeRecordId($rrset['name'], $rrset['type'], $rec['content']);
                if ($excludeRecordId !== null && $recId === $excludeRecordId) {
                    continue;
                }
                throw new RecordValidationException(['name' => 'record.error.cname_conflict']);
            }
        }
    }

    /**
     * Check CNAME conflict for non-CNAME records, excluding a specific record being updated.
     *
     * @param list<array<string, mixed>> $rrsets Pre-fetched rrsets
     */
    private function checkCnameExistsExcludingFromRrsets(array $rrsets, string $fqdn, string $excludeRecordId): void
    {
        foreach ($rrsets as $rrset) {
            if ($rrset['name'] === $fqdn && $rrset['type'] === 'CNAME') {
                foreach ($rrset['records'] ?? [] as $rec) {
                    $recId = $this->computeRecordId($rrset['name'], $rrset['type'], $rec['content']);
                    if ($recId === $excludeRecordId) {
                        continue;
                    }
                    throw new RecordValidationException(['name' => 'record.error.cname_conflict']);
                }
            }
        }
    }

    private function dispatchRecordWebhook(string $eventType, string $pdnsZoneName, string $type, string $name, string $content, int $ttl = 0, ?int $userId = null): void
    {
        $zone = $this->userDomainRepository->findByDomainName(rtrim($pdnsZoneName, '.'));
        $userId ??= $zone !== null ? (int) $zone['user_id'] : null;

        if ($zone === null || $userId === null) {
            return;
        }

        $this->webhookService->dispatch($eventType, [
            'zone' => ['id' => (string) $zone['id'], 'name' => $zone['domain_name']],
            'record' => ['type' => $type, 'name' => $name, 'content' => $content, 'ttl' => $ttl],
        ], $userId);
    }
}
