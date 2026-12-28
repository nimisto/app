<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Exception\DomainBlacklistedException;
use App\Exception\DomainConflictException;
use App\Exception\FeatureNotAvailableException;
use App\Exception\InvalidMasterIpException;
use App\Exception\NsGroupUnavailableException;
use App\Exception\PowerDnsException;
use App\Exception\QuotaExceededException;
use App\Exception\ZoneAlreadyExistsException;
use App\Exception\ZoneExistsOnServerException;
use App\Repository\NsGroupRepository;
use App\Repository\NsGroupServerRepository;
use App\Repository\UserDomainRepository;
use App\Repository\UserRepository;
use App\Repository\ZoneNsGroupMigrationRepository;
use App\Service\Dns\IdnNormalizer;
use App\Validator\DomainNameValidator;
use App\Validator\ValidationHelper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Manages a user's DNS zones: create (master/slave), list, clone, suspend,
 * reactivate, delete, and the lifecycle of synchronising zones to PowerDNS and
 * the slave nameservers of their NS group. Entry point for all zone operations
 * from the panel controllers, the API, and the dns:sync / lifecycle commands.
 *
 * Zones are created in the panel DB with sync_status = pending and pushed to
 * PowerDNS (SOA + NS rrsets, then slave provisioning) by syncZoneToPowerDns(),
 * which runs inline on create and via the app:dns:sync worker afterwards.
 *
 * @see PowerDnsClient PowerDNS HTTP API client (master server)
 * @see NsServerService per-slave-server PowerDNS clients
 * @see NsAliasService effective NS hostnames and SOA email per user
 * @see RecordService record-level operations within a zone
 * @see UserGroupService zone quota (max_domains) and feature checks
 * @see \App\Repository\UserDomainRepository the user_domains table
 */
class ZoneService
{
    private const DEFAULT_PER_PAGE = 25;

    /**
     * How long a zone's copies stay on the NS group it has left, so the old
     * nameservers keep answering while the customer updates the delegation at
     * their registrar. A constant, not a setting: it is an operational safety
     * margin tied to registrar propagation, not a per-instance business policy.
     * Matches DnssecKeyCleanupCommand::DEFAULT_GRACE_DAYS.
     *
     * Public because the panel states the window to the customer in the
     * change-NS-group modal, and a second literal in a template would drift.
     */
    public const NS_GROUP_DRAIN_GRACE_DAYS = 7;

    public function __construct(
        private UserDomainRepository $userDomainRepository,
        private NsGroupRepository $nsGroupRepository,
        private NsGroupServerRepository $nsGroupServerRepository,
        private NsServerService $nsServerService,
        private PowerDnsClient $powerDnsClient,
        private DnsBlacklistService $dnsBlacklistService,
        private UserGroupService $userGroupService,
        private AuditLogService $auditLogService,
        private NsAliasService $nsAliasService,
        private SettingsService $settingsService,
        private NotificationService $notificationService,
        private WebhookService $webhookService,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private Connection $connection,
        private UserRepository $userRepository,
        private ZoneNsGroupMigrationRepository $migrationRepository,
        private RecordService $recordService,
    ) {
    }

    private function getPerPage(): int
    {
        return $this->settingsService->getInt('pagination.items_per_page', self::DEFAULT_PER_PAGE);
    }

    /**
     * Zone names are stored in ACE form, so a Unicode search term (`тест-зона`,
     * or just `тест`) matches nothing as typed. Convert it to ACE before the
     * LIKE, which is what makes `?search=тест-цли.рф` resolve the zone for API
     * clients and the panel search box alike. ASCII terms pass through unchanged.
     */
    private function normalizeSearchTerm(?string $search): ?string
    {
        if ($search === null || trim($search) === '') {
            return $search;
        }

        return IdnNormalizer::toAscii(trim($search)) ?? $search;
    }

    /**
     * Paginated list of a single user's zones, with optional search / status /
     * type filters and sort. Page and per-page are clamped to valid ranges.
     * Each entry in `zones` is a `user_domains` row (see getZoneById()).
     *
     * @return array{zones: list<array<string, mixed>>, page: int, per_page: int, total: int, total_pages: int}
     */
    public function getZonesForUser(int $userId, int $page, int $perPage, ?string $search, ?string $status = null, ?string $type = null, string $sort = 'newest'): array
    {
        if ($perPage <= 0) {
            $perPage = $this->getPerPage();
        }
        if ($page < 1) {
            $page = 1;
        }

        $search = $this->normalizeSearchTerm($search);

        $total = $this->userDomainRepository->countByUserId($userId, $search, $status, $type);
        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;

        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $zones = $this->userDomainRepository->findByUserId($userId, $page, $perPage, $search, $status, $type, $sort);

        return [
            'zones' => $zones,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * Paginated list of every user's zones (admin zone index). Same filters and
     * range clamping as getZonesForUser(). Each entry in `zones` is a
     * `user_domains` row (see getZoneById()).
     *
     * @return array{zones: list<array<string, mixed>>, page: int, per_page: int, total: int, total_pages: int}
     */
    public function getAllZones(int $page, int $perPage, ?string $search, ?string $status = null, ?string $type = null, string $sort = 'newest'): array
    {
        if ($perPage <= 0) {
            $perPage = $this->getPerPage();
        }
        if ($page < 1) {
            $page = 1;
        }

        $search = $this->normalizeSearchTerm($search);

        $total = $this->userDomainRepository->countAll($search, $status, $type);
        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;

        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $zones = $this->userDomainRepository->findAllPaginated($page, $perPage, $search, $status, $type, $sort);

        return [
            'zones' => $zones,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * Fetch a single zone row by its panel id, or null if it does not exist.
     *
     * @return array<string, mixed>|null a `user_domains` row (columns incl. id,
     *         user_id, domain_name, type, status, sync_status, sync_error,
     *         synced_at, pdns_domain_id, ns_group_id, master_ip, dnssec_enabled,
     *         created_at, updated_at) – see docs/architecture/02-database-schema.md
     */
    public function getZoneById(int $id): ?array
    {
        return $this->userDomainRepository->findById($id);
    }

    /**
     * Create the zone row (sync_status = pending) and sync it to PowerDNS inline;
     * the app:dns:sync worker retries the sync on failure.
     *
     * @param User     $user      zone owner
     * @param string   $name      domain name (normalised to lowercase, trailing
     *                            dot stripped, IDN converted to ACE/punycode)
     * @param int|null $nsGroupId NS group to use, or null for the first group
     *                            available to the user
     * @return int the new zone id
     *
     * @throws \InvalidArgumentException  if the name is not a convertible domain (empty/over-long/invalid IDN)
     * @throws DomainBlacklistedException
     * @throws ZoneAlreadyExistsException
     * @throws QuotaExceededException
     * @throws ZoneExistsOnServerException
     * @throws NsGroupUnavailableException if $nsGroupId is not one of the user's available groups
     * @throws \RuntimeException if no NS group is available
     */
    public function create(User $user, string $name, ?int $nsGroupId): int
    {
        $name = $this->normalizeDomainName($name);

        $this->dnsBlacklistService->checkDomain($name);
        if (!$user->isAdmin()) {
            $this->dnsBlacklistService->checkPublicSuffix($name);
        }

        if ($this->userDomainRepository->existsGlobally($name)) {
            throw new ZoneAlreadyExistsException($name);
        }

        $this->checkNoCrossUserConflict($name, $user->getId());

        $nsGroup = $this->resolveNsGroupForUser($user, $nsGroupId);

        // A zone that no account owns is never taken over from a DNS server
        $this->checkZoneNotExistsOnServers($name, (int) $nsGroup['id']);

        // Atomic quota check + insert: use FOR UPDATE lock to prevent TOCTOU race
        $this->connection->beginTransaction();
        try {
            $this->checkDomainQuotaLocked($user->getId());

            $zoneId = $this->userDomainRepository->create([
                'user_id' => $user->getId(),
                'domain_name' => $name,
                'pdns_domain_id' => null,
                'ns_group_id' => (int) $nsGroup['id'],
                'type' => 'master',
                'status' => 'active',
                'sync_status' => 'pending',
                'sync_error' => null,
                'synced_at' => null,
                'created_at' => $this->now(),
                'updated_at' => $this->now(),
            ]);

            $this->connection->commit();
        } catch (UniqueConstraintViolationException $e) {
            $this->connection->rollBack();
            throw new ZoneAlreadyExistsException($name, $e);
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }

        $this->auditLogService->logAction('zone.create', 'zone', (string) $zoneId, [
            'domain_name' => $name,
            'ns_group' => $nsGroup['name'] ?? null,
        ]);

        $this->webhookService->dispatch('zone.created', [
            'zone' => ['id' => (string) $zoneId, 'name' => $name],
        ], $user->getId());

        // Sync immediately to create SOA and NS records
        $this->syncZoneToPowerDns($zoneId);

        return $zoneId;
    }

    /**
     * Sync a zone to PowerDNS servers.
     * Called by the dns:sync console command. A failure notifies the owner and the administrators,
     * unless the zone had already failed before: then they know.
     */
    public function syncZoneToPowerDns(int $zoneId): bool
    {
        $zone = $this->userDomainRepository->findById($zoneId);

        if ($zone === null) {
            return false;
        }

        // Mark as syncing
        $this->userDomainRepository->updateSyncStatus($zoneId, 'syncing', null);

        try {
            if ($zone['type'] === 'slave') {
                return $this->syncSlaveZone($zone);
            }

            return $this->syncMasterZone($zone);
        } catch (\Throwable $e) {
            $this->userDomainRepository->updateSyncStatus($zoneId, 'failed', $e->getMessage());
            $this->logger->error('Zone sync failed: {error}', [
                'zone_id' => $zoneId,
                'domain' => $zone['domain_name'],
                'error' => $e->getMessage(),
            ]);

            // The cron job tries a failed zone again on every run: tell people once, when it starts failing.
            if ($zone['sync_status'] === 'failed') {
                return false;
            }

            $this->notificationService->notify(
                (int) $zone['user_id'],
                'dns',
                $this->translator->trans('notification.dns.zone_sync_failed_title'),
                $this->translator->trans('notification.dns.zone_sync_failed_message', [
                    '%domain%' => $zone['domain_name'],
                    '%error%' => $e->getMessage(),
                ]),
            );

            $this->notificationService->notifyAdmins(
                'dns',
                $this->translator->trans('notification.admin.zone_sync_failed_title'),
                $this->translator->trans('notification.admin.zone_sync_failed_message', [
                    '%domain%' => $zone['domain_name'],
                    '%error%' => $e->getMessage(),
                ]),
            );

            return false;
        }
    }

    /**
     * Write a master zone's SOA + NS rrsets, (re)provision it on the group's
     * slave servers, then NOTIFY them so they pull the new serial immediately.
     *
     * @param array<string, mixed> $zone
     */
    private function syncMasterZone(array $zone): bool
    {
        $zoneId = (int) $zone['id'];
        $pdnsName = $zone['domain_name'] . '.';

        $nsGroup = $zone['ns_group_id'] !== null
            ? $this->nsGroupRepository->findById((int) $zone['ns_group_id'])
            : null;

        $servers = $zone['ns_group_id'] !== null
            ? $this->nsGroupServerRepository->findServersByGroupId((int) $zone['ns_group_id'])
            : [];

        // Use NS group's default TTL, fallback to 3600
        $defaultTtl = (int) ($nsGroup['default_ttl'] ?? 3600);

        $userId = (int) $zone['user_id'];
        $nsGroupId = (int) $zone['ns_group_id'];
        $useAliases = $this->resolveUseAliases($userId, $zoneId);
        $nsHostnames = $this->nsAliasService->getEffectiveNsHostnames($userId, $nsGroupId, $servers, $useAliases);

        // Load the existing zone first: we need its current SOA serial to send
        // it back unchanged. PowerDNS (SOA-EDIT-API=DEFAULT) increments the
        // serial WE supply, so sending a constant like 1 makes it pin the serial
        // to the day's YYYYMMDD01 – and roll it backwards once organic edits
        // pushed it higher – so existing slaves never AXFR same-day changes.
        // Sending the current serial lets DEFAULT bump it monotonically.
        $existingZone = $this->powerDnsClient->zoneExists($pdnsName)
            ? $this->powerDnsClient->getZone($pdnsName)
            : null;
        $serial = $existingZone !== null ? (int) ($existingZone['serial'] ?? 0) : 1;

        // SOA MNAME = the group's first nameserver, i.e. the member with the
        // lowest ns_servers.sort_order (hostname breaks ties). Taking it from
        // the same list that builds the NS rrset below keeps the MNAME inside
        // the published NS set, and makes "which server is announced as the
        // primary" an explicit admin setting rather than a naming accident.
        $firstNs = $nsHostnames[0] ?? ('ns1.' . $pdnsName);
        $rname = $this->soaRname(
            $this->nsAliasService->getEffectiveSoaEmail($userId, $nsGroup['admin_email'] ?? null, $useAliases),
            $pdnsName
        );
        $soaContent = sprintf(
            '%s %s %d 10800 3600 604800 3600',
            $firstNs,
            $rname,
            $serial
        );

        $rrsets = [
            [
                'name' => $pdnsName,
                'type' => 'SOA',
                'ttl' => $defaultTtl,
                'changetype' => 'REPLACE',
                'records' => [
                    ['content' => $soaContent, 'disabled' => false],
                ],
            ],
        ];

        if ($nsHostnames !== []) {
            $nsRecords = array_map(
                fn(string $hostname): array => ['content' => $hostname, 'disabled' => false],
                $nsHostnames
            );

            $rrsets[] = [
                'name' => $pdnsName,
                'type' => 'NS',
                'ttl' => $defaultTtl,
                'changetype' => 'REPLACE',
                'records' => $nsRecords,
            ];
        }

        $pdnsDomainId = 0;
        if ($existingZone !== null) {
            // Zone already exists – update rrsets only.
            $this->powerDnsClient->updateRecords($pdnsName, $rrsets);
            $pdnsDomainId = (int) ($existingZone['id'] ?? 0);
        } else {
            $pdnsResult = $this->powerDnsClient->createZone([
                'name' => $pdnsName,
                'kind' => 'Master',
                'nameservers' => [],
                // Keep PowerDNS owning the serial (DEFAULT) so user record edits
                // via RecordService – which never send the SOA – still bump it.
                'soa_edit_api' => 'DEFAULT',
                'rrsets' => $rrsets,
            ]);
            $pdnsDomainId = (int) ($pdnsResult['id'] ?? 0);
        }

        // Create slave zones on slave servers only (skip master)
        $masterIps = $this->resolveMasterIps((int) $zone['ns_group_id'], $nsGroup);
        $slaveServers = $this->nsGroupServerRepository->findSlaveServersByGroupId((int) $zone['ns_group_id']);

        if ($slaveServers !== [] && $masterIps !== []) {
            foreach ($slaveServers as $server) {
                try {
                    $client = $this->nsServerService->createClientForServer($server);

                    // Idempotent: if the slave zone already exists, update its
                    // master IPs in place (a plain create would 409 and leave a
                    // stale master after a group's master IP changes); otherwise
                    // create it. Avoids the delete+create downtime window.
                    if ($client->zoneExists($pdnsName)) {
                        $client->updateZoneMasters($pdnsName, $masterIps);
                    } else {
                        $client->createSlaveZone($pdnsName, $masterIps);
                    }
                } catch (\Throwable $e) {
                    $this->logger->warning('Failed to provision slave zone on server {server}: {error}', [
                        'server' => $server['hostname'],
                        'zone' => $pdnsName,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // Push the new serial to the slaves. PowerDNS notifies on its own after
        // an API change, but that NOTIFY races the slave-provisioning above: a
        // slave that was still being (re)created misses it and then sits on the
        // previous serial until the SOA refresh interval (hours) elapses. An
        // explicit NOTIFY after every member is in place closes that window.
        // Skipped when the group has no slave servers – there is nobody to tell,
        // and the master would still spend its NOTIFY attempt (and our HTTP
        // timeout) resolving the NS names. Best-effort otherwise: the zone is
        // already correct on the master, so a failure is logged, never fatal.
        if ($slaveServers !== []) {
            try {
                $this->powerDnsClient->notifySlaves($pdnsName);
            } catch (\Throwable $e) {
                $this->logger->warning('NOTIFY to slaves failed for zone {zone}: {error}', [
                    'zone' => $pdnsName,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Update zone with PowerDNS ID and mark as synced
        $this->userDomainRepository->update($zoneId, [
            'pdns_domain_id' => $pdnsDomainId,
            'updated_at' => $this->now(),
        ]);
        $this->userDomainRepository->updateSyncStatus($zoneId, 'synced', null);

        $this->logger->info('Zone synced to PowerDNS: {domain}', [
            'zone_id' => $zoneId,
            'domain' => $zone['domain_name'],
            'pdns_id' => $pdnsDomainId,
        ]);

        return true;
    }

    /**
     * (Re)provision an existing slave zone: `kind: Slave` + its master on the panel
     * master, then fan it out to the group's other nameservers.
     *
     * **Deliberately not gated on `slave_zones`.** This is what app:dns:sync calls
     * every two minutes for zones marked pending, i.e. continued operation of a zone
     * the account already owns. Gating it would silently stop replicating a live
     * zone, with no user action to explain it and no error the customer can see –
     * the failure mode the DNSSEC precedent exists to avoid. Creation is gated in
     * createSlaveZone(); operation is not.
     *
     * Idempotent, like syncMasterZone(): the worker re-runs it for every row it
     * finds pending **or failed**, and an operator action (an NS-group or NS-server
     * edit) marks whole sets of zones pending at once.
     *
     * @param array<string, mixed> $zone
     */
    private function syncSlaveZone(array $zone): bool
    {
        $zoneId = (int) $zone['id'];
        $pdnsName = $zone['domain_name'] . '.';
        $masterIp = $zone['master_ip'] ?? '';

        if ($masterIp === '') {
            throw new \RuntimeException('Slave zone requires master IP');
        }

        // Update in place when the zone is already there. An unconditional create
        // answers 409 for every re-sync of a live secondary zone, which marks the
        // row failed – and findPendingSync() selects failed rows, so the worker
        // would retry the same 409 every two minutes forever. The 409 also aborted
        // the method before the fan-out below, so a secondary zone could never be
        // re-provisioned onto a changed NS group.
        $existingZone = $this->powerDnsClient->zoneExists($pdnsName)
            ? $this->powerDnsClient->getZone($pdnsName)
            : null;

        if ($existingZone !== null) {
            $this->powerDnsClient->updateZoneMasters($pdnsName, [$masterIp]);
            $pdnsDomainId = (int) ($existingZone['id'] ?? 0);
        } else {
            $pdnsResult = $this->powerDnsClient->createZone([
                'name' => $pdnsName,
                'kind' => 'Slave',
                'masters' => [$masterIp],
                'nameservers' => [],
            ]);

            $pdnsDomainId = (int) ($pdnsResult['id'] ?? 0);
        }

        // Fan the secondary zone out to the group's other nameservers so the
        // whole NS group serves it, not just the panel master. They are slaves
        // of the panel master (which itself AXFRs from $masterIp), mirroring how
        // master zones replicate – so the upstream master (e.g. ISPmanager) only
        // needs to allow zone transfers to the panel master's IP, not to every
        // NS server. Per-server failures are non-fatal (logged, like master).
        if ($zone['ns_group_id'] !== null) {
            $nsGroup = $this->nsGroupRepository->findById((int) $zone['ns_group_id']);
            $panelMasterIps = $this->resolveMasterIps((int) $zone['ns_group_id'], $nsGroup);
            $slaveServers = $this->nsGroupServerRepository->findSlaveServersByGroupId((int) $zone['ns_group_id']);

            if ($slaveServers !== [] && $panelMasterIps !== []) {
                foreach ($slaveServers as $server) {
                    try {
                        $client = $this->nsServerService->createClientForServer($server);
                        if ($client->zoneExists($pdnsName)) {
                            $client->updateZoneMasters($pdnsName, $panelMasterIps);
                        } else {
                            $client->createSlaveZone($pdnsName, $panelMasterIps);
                        }
                    } catch (\Throwable $e) {
                        $this->logger->warning('Failed to provision secondary zone on server {server}: {error}', [
                            'server' => $server['hostname'],
                            'zone' => $pdnsName,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        $this->userDomainRepository->update($zoneId, [
            'pdns_domain_id' => $pdnsDomainId,
            'updated_at' => $this->now(),
        ]);
        $this->userDomainRepository->updateSyncStatus($zoneId, 'synced', null);

        $this->logger->info('Slave zone synced to PowerDNS: {domain}', [
            'zone_id' => $zoneId,
            'domain' => $zone['domain_name'],
            'pdns_id' => $pdnsDomainId,
        ]);

        return true;
    }

    /**
     * Zones awaiting sync to PowerDNS (sync_status pending or failed, or abandoned
     * in syncing), capped at $limit. Drained by the app:dns:sync worker. Each is a `user_domains` row
     * (see getZoneById()).
     *
     * @return list<array<string, mixed>>
     */
    public function getZonesPendingSync(int $limit = 50): array
    {
        return $this->userDomainRepository->findPendingSync($limit);
    }

    /**
     * Mark all of a user's active master zones for re-sync.
     *
     * Used by the "apply NS aliases to existing zones" action: the zones are
     * flagged pending and the async worker (app:dns:sync) rebuilds their SOA/NS
     * rrsets from the user's current effective hostnames. Returns the number of
     * zones queued so the UI can report how many will be updated.
     */
    public function markUserZonesPending(int $userId): int
    {
        return $this->userDomainRepository->markUserZonesPending($userId);
    }

    /**
     * Count a user's active master zones – the zones eligible for an NS-alias
     * re-apply. Used to decide whether to surface the "apply to existing zones"
     * action.
     */
    public function countUserMasterZones(int $userId): int
    {
        return $this->userDomainRepository->countByUserId($userId, null, 'active', 'master');
    }

    /**
     * Create a slave zone row (sync_status = pending) and sync it to PowerDNS
     * inline; the app:dns:sync worker retries the sync on failure.
     *
     * @param User     $user      zone owner
     * @param string   $name      domain name (normalised to lowercase, trailing
     *                            dot stripped, IDN converted to ACE/punycode)
     * @param string   $masterIp  master server IP to AXFR the zone from
     * @param int|null $nsGroupId NS group to use, or null for the first group
     *                            available to the user
     * @return int the new zone id
     *
     * @throws FeatureNotAvailableException if the owner's user group does not grant `slave_zones` (admins exempt)
     * @throws InvalidMasterIpException   if $masterIp is not a public address
     * @throws \InvalidArgumentException  if the name is not a convertible domain (empty/over-long/invalid IDN)
     * @throws DomainBlacklistedException
     * @throws ZoneAlreadyExistsException
     * @throws QuotaExceededException
     * @throws ZoneExistsOnServerException
     * @throws NsGroupUnavailableException if $nsGroupId is not one of the user's available groups
     * @throws \RuntimeException if no NS group is available
     */
    public function createSlaveZone(User $user, string $name, string $masterIp, ?int $nsGroupId): int
    {
        // Secondary DNS is an optional feature, checked here, at
        // the one method all three create surfaces go through, rather than once
        // per entry point: the panel and the compat channel each had their own
        // check and the v1 API - the surface the CLI, Terraform and OctoDNS use -
        // had none. The surface checks stay in place for their better-worded
        // refusals; this is the backstop that makes a new caller safe by default.
        if (!$user->isAdmin() && !$this->userGroupService->hasFeature($user->getId(), 'slave_zones')) {
            throw new FeatureNotAvailableException('slave_zones');
        }

        // The public-address rule lives at the same choke point, for the same reason: the master IP
        // becomes an AXFR target for our nameservers, and the rule had already
        // been re-opened twice by a new entry point that validated nothing. All
        // three current callers validate first (so this is inert today) and word
        // their own field error; this is what makes the fourth one safe.
        if (!ValidationHelper::isPublicIpAddress($masterIp)) {
            throw new InvalidMasterIpException();
        }

        $name = $this->normalizeDomainName($name);

        $this->dnsBlacklistService->checkDomain($name);
        if (!$user->isAdmin()) {
            $this->dnsBlacklistService->checkPublicSuffix($name);
        }

        if ($this->userDomainRepository->existsGlobally($name)) {
            throw new ZoneAlreadyExistsException($name);
        }

        $this->checkNoCrossUserConflict($name, $user->getId());

        $nsGroup = $this->resolveNsGroupForUser($user, $nsGroupId);

        // A zone that no account owns is never taken over from a DNS server
        $this->checkZoneNotExistsOnServers($name, (int) $nsGroup['id']);

        // Atomic quota check + insert
        $this->connection->beginTransaction();
        try {
            $this->checkDomainQuotaLocked($user->getId());

            $zoneId = $this->userDomainRepository->create([
                'user_id' => $user->getId(),
                'domain_name' => $name,
                'pdns_domain_id' => null,
                'ns_group_id' => (int) $nsGroup['id'],
                'type' => 'slave',
                'master_ip' => $masterIp,
                'status' => 'active',
                'sync_status' => 'pending',
                'sync_error' => null,
                'synced_at' => null,
                'created_at' => $this->now(),
                'updated_at' => $this->now(),
            ]);

            $this->connection->commit();
        } catch (UniqueConstraintViolationException $e) {
            $this->connection->rollBack();
            throw new ZoneAlreadyExistsException($name, $e);
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }

        $this->auditLogService->logAction('zone.create_slave', 'zone', (string) $zoneId, [
            'domain_name' => $name,
            'master_ip' => $masterIp,
            'ns_group' => $nsGroup['name'] ?? null,
        ]);

        $this->webhookService->dispatch('zone.created', [
            'zone' => ['id' => (string) $zoneId, 'name' => $name],
        ], $user->getId());

        // Sync immediately to create zone in PowerDNS
        $this->syncZoneToPowerDns($zoneId);

        return $zoneId;
    }

    /**
     * Trigger an AXFR re-transfer of a slave zone: refresh the panel master from
     * the upstream master, then kick each group nameserver to re-pull from the
     * panel master. No-op for master zones or unknown ids.
     *
     * **Deliberately not gated on `slave_zones`.** Creating a secondary zone is the
     * gated capability; refreshing one that already exists is not. PowerDNS
     * re-transfers the zone on its own SOA timer regardless, so a gate here would
     * withhold nothing – it would only stop the owner forcing a refresh, leaving
     * stale data on a zone they already own. Nor can it be used to obtain the
     * capability: it needs an existing slave zone, and every path that creates one
     * goes through createSlaveZone(), which is gated.
     */
    public function retransferZone(int $id): void
    {
        $zone = $this->userDomainRepository->findById($id);

        if ($zone === null || $zone['type'] !== 'slave') {
            return;
        }

        $pdnsName = $zone['domain_name'] . '.';

        // Pull fresh data from the upstream master into the panel master first,
        // then kick each group nameserver to re-pull from the panel master, so a
        // manual retransfer refreshes the whole group rather than only the panel
        // master. Per-server failures are non-fatal.
        $this->powerDnsClient->retransferZone($pdnsName);

        if ($zone['ns_group_id'] !== null) {
            $slaveServers = $this->nsGroupServerRepository->findSlaveServersByGroupId((int) $zone['ns_group_id']);
            foreach ($slaveServers as $server) {
                try {
                    $this->nsServerService->createClientForServer($server)->retransferZone($pdnsName);
                } catch (\Throwable $e) {
                    $this->logger->warning('Failed to retransfer secondary zone on server {server}: {error}', [
                        'server' => $server['hostname'],
                        'zone' => $pdnsName,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $this->auditLogService->logAction('zone.retransfer', 'zone', (string) $id, [
            'domain_name' => $zone['domain_name'],
        ]);
    }

    /**
     * Delete a zone everywhere: the servers of any NS group it is still draining
     * from, its current group's slave servers, the master PowerDNS, then the
     * panel DB. A zone missing in PowerDNS (404) is treated as already deleted.
     *
     * @throws PowerDnsException on a non-404 PowerDNS failure
     */
    public function delete(int $id): void
    {
        $zone = $this->userDomainRepository->findById($id);

        if ($zone === null) {
            return;
        }

        $pdnsName = $zone['domain_name'] . '.';

        // A zone inside its NS-group grace window still has copies on the group
        // it left. The FK on zone_ns_group_migrations cascades, so deleting the
        // row destroys the only record of them - they have to go first, or they
        // keep answering for a domain the customer no longer owns.
        $this->drainDeferredNsGroups($zone);

        // Delete slave zones from slave servers only (non-fatal)
        if ($zone['ns_group_id'] !== null) {
            $slaveServers = $this->nsGroupServerRepository->findSlaveServersByGroupId((int) $zone['ns_group_id']);

            foreach ($slaveServers as $server) {
                try {
                    $client = $this->nsServerService->createClientForServer($server);
                    $client->deleteZone($pdnsName);
                } catch (\Throwable $e) {
                    $this->logger->warning('Failed to delete slave zone from server {server}: {error}', [
                        'server' => $server['hostname'],
                        'zone' => $pdnsName,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        try {
            $this->powerDnsClient->deleteZone($pdnsName);
        } catch (PowerDnsException $e) {
            // If zone doesn't exist in PowerDNS (404), consider it already deleted and proceed
            if ($e->getCode() !== 404) {
                throw $e;
            }

            $this->logger->info('Zone not found in PowerDNS during delete (already deleted?): {zone}', [
                'zone' => $pdnsName,
            ]);
        }

        $this->userDomainRepository->delete($id);

        $this->auditLogService->logAction('zone.delete', 'zone', (string) $id, [
            'domain_name' => $zone['domain_name'],
        ]);

        // user_id is a non-null column on every user_domains row.
        $this->webhookService->dispatch('zone.deleted', [
            'zone' => ['id' => (string) $id, 'name' => $zone['domain_name']],
        ], (int) $zone['user_id']);
    }

    /**
     * Clone a master zone under a new domain name: create the new zone, then copy
     * every non-SOA/NS rrset from the source. Record-copy failures are logged, not
     * fatal, and reported via the returned `error` key.
     *
     * @return array{zone_id: int, records_cloned: bool, error: string|null}
     *
     * @throws \InvalidArgumentException if the source zone is missing, not a master, or not owned by the user
     * @throws DomainBlacklistedException
     * @throws ZoneAlreadyExistsException
     * @throws QuotaExceededException
     * @throws ZoneExistsOnServerException
     * @throws \RuntimeException if no NS group is available
     */
    public function cloneZone(int $sourceZoneId, string $newDomainName, User $user): array
    {
        $sourceZone = $this->userDomainRepository->findById($sourceZoneId);

        if ($sourceZone === null || $sourceZone['type'] !== 'master') {
            throw new \InvalidArgumentException('Source zone not found or not a master zone.');
        }

        if ((int) $sourceZone['user_id'] !== $user->getId() && !$user->isAdmin()) {
            throw new \InvalidArgumentException('Source zone not found or not a master zone.');
        }

        $sourcePdnsName = $sourceZone['domain_name'] . '.';
        $newName = rtrim(mb_strtolower(trim($newDomainName)), '.');
        $newPdnsName = (IdnNormalizer::toAscii($newName) ?? $newName) . '.';

        $cloneError = null;
        $rrsets = [];

        try {
            $rrsets = $this->powerDnsClient->getZone($sourcePdnsName)['rrsets'] ?? [];
        } catch (\Throwable $e) {
            $cloneError = $e->getMessage();
        }

        // Checked before the zone is created: a refusal must not leave an empty one behind.
        [$newZoneId, $recordsCloned, $cloneError] = $this->recordService->withinRecordQuota(
            $rrsets,
            $user->getId(),
            $newPdnsName,
            fn (): array => $this->createClone($user, $newDomainName, (int) $sourceZone['ns_group_id'], $rrsets, $sourcePdnsName, $newPdnsName, $cloneError),
        );

        $this->auditLogService->logAction('zone.clone', 'zone', (string) $newZoneId, [
            'source_domain' => $sourceZone['domain_name'],
            'target_domain' => $newDomainName,
            'records_cloned' => $recordsCloned,
        ]);

        return [
            'zone_id' => $newZoneId,
            'records_cloned' => $recordsCloned,
            'error' => $cloneError,
        ];
    }

    /**
     * Creates the zone of a clone and copies the records into it. A failed copy leaves the
     * new zone in place and is reported.
     *
     * @param list<array<string, mixed>> $rrsets rrsets of the source zone
     * @param string|null                $error  why the source could not be read, null if it was
     *
     * @return array{int, bool, string|null} zone id, whether the records were copied, error
     */
    private function createClone(User $user, string $newDomainName, int $nsGroupId, array $rrsets, string $sourcePdnsName, string $newPdnsName, ?string $error): array
    {
        // Whole names only: example.com. is also a part of myexample.com. and example.com.au.
        $sourceName = '/(?<![a-z0-9_-])' . preg_quote($sourcePdnsName, '/') . '(?![a-z0-9_-])/i';
        $recordsCloned = false;
        $newZoneId = $this->create($user, $newDomainName, $nsGroupId);

        try {
            if ($error !== null) {
                throw new \RuntimeException($error);
            }

            $clonedRrsets = [];

            foreach ($rrsets as $rrset) {
                if (in_array($rrset['type'], ['SOA', 'NS'], true) && $rrset['name'] === $sourcePdnsName) {
                    continue;
                }

                $newName = preg_replace($sourceName, $newPdnsName, $rrset['name']);

                $newRecords = [];
                foreach ($rrset['records'] as $record) {
                    $content = preg_replace($sourceName, $newPdnsName, $record['content']);
                    $newRecords[] = [
                        'content' => $content,
                        'disabled' => $record['disabled'],
                    ];
                }

                $clonedRrsets[] = [
                    'name' => $newName,
                    'type' => $rrset['type'],
                    'ttl' => $rrset['ttl'],
                    'changetype' => 'REPLACE',
                    'records' => $newRecords,
                ];
            }

            if ($clonedRrsets !== []) {
                $this->powerDnsClient->updateRecords($newPdnsName, $clonedRrsets);
            }

            $recordsCloned = true;
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            $this->logger->warning('Failed to clone records from zone {source} to {target}: {error}', [
                'source' => $sourcePdnsName,
                'target' => $newPdnsName,
                'error' => $error,
            ]);
        }

        return [$newZoneId, $recordsCloned, $error];
    }

    /**
     * Delete all zones for a user (used during account deletion).
     * Removes from PowerDNS and from database.
     */
    public function deleteAllForUser(int $userId): int
    {
        $zones = $this->userDomainRepository->findByUserIdAndStatus($userId, 'active');
        $suspended = $this->userDomainRepository->findByUserIdAndStatus($userId, 'suspended');
        $pendingDelete = $this->userDomainRepository->findByUserIdAndStatus($userId, 'pending_delete');

        $allZones = array_merge($zones, $suspended, $pendingDelete);
        $count = 0;

        foreach ($allZones as $zone) {
            try {
                $this->delete((int) $zone['id']);
                $count++;
            } catch (\Throwable $e) {
                $this->logger->warning('Failed to delete zone {domain} for user {user}: {error}', [
                    'domain' => $zone['domain_name'],
                    'user' => $userId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $count;
    }

    /**
     * Whether this zone's rrsets should carry the owner's white-label NS hostnames
     * and SOA contact.
     *
     * The `ns_aliases` flag is consumed here, at sync time, so a group that loses it
     * would otherwise rewrite an already-published apex NS rrset back to our
     * hostnames – see {@see NsAliasService::shouldApplyAliases()} for why an
     * existing configuration is grandfathered instead. When that grandfathering is
     * what carries the decision, an audit event is written so the case is visible
     * rather than silent; it is one event per zone sync, and it stops as soon as
     * either the flag returns or the configuration is cleared.
     */
    private function resolveUseAliases(int $userId, int $zoneId): bool
    {
        $groupGrantsAliases = $this->userGroupService->hasFeature($userId, 'ns_aliases');
        $useAliases = $this->nsAliasService->shouldApplyAliases($userId, $groupGrantsAliases);

        if ($useAliases && !$groupGrantsAliases) {
            $this->auditLogService->logAction(
                'zone.ns_aliases_grandfathered',
                'zone',
                (string) $zoneId,
                ['reason' => 'user group does not grant ns_aliases; existing configuration kept'],
                $userId,
            );
        }

        return $useAliases;
    }

    /**
     * Check domain quota with row-level locking to prevent TOCTOU race conditions.
     * Must be called within a transaction.
     */
    private function checkDomainQuotaLocked(int $userId): void
    {
        $maxDomains = $this->userGroupService->getMaxDomains($userId);

        if ($maxDomains === null) {
            return;
        }

        $currentCount = $this->userDomainRepository->countByUserIdForUpdate($userId);

        if ($currentCount >= $maxDomains) {
            throw new QuotaExceededException('domains', $maxDomains);
        }
    }

    /**
     * @throws ZoneExistsOnServerException if zone already exists on any slave DNS server
     */
    /**
     * Reject a new zone whose apex overlaps another user's zone in the DNS
     * hierarchy (a parent or child domain owned by a different user). Without
     * this, one customer could create a subdomain of another customer's zone
     * and serve authoritative DNS for it on the shared nameservers. Same-user
     * overlaps are allowed; exact duplicates are handled by existsGlobally().
     *
     * @throws DomainConflictException if a different user already holds an
     *         overlapping (parent or child) zone
     */
    private function checkNoCrossUserConflict(string $name, int $userId): void
    {
        $conflict = $this->userDomainRepository->findCrossUserConflict($name, $userId);

        if ($conflict === null) {
            return;
        }

        // Operator-only log keeps the audit trail; the exception message shown
        // to the user must not reveal another customer's domain.
        $this->logger->warning('Blocked cross-user domain conflict: "{domain}" overlaps zone #{conflict_id} ("{conflict_domain}") owned by user #{owner}', [
            'domain' => $name,
            'conflict_id' => $conflict['id'],
            'conflict_domain' => $conflict['domain_name'],
            'owner' => $conflict['user_id'],
            'user_id' => $userId,
        ]);

        throw new DomainConflictException($name);
    }

    /**
     * Resolve the NS group a new zone goes into, restricted to what the owner
     * may use. The single choke point for NS-group availability: every entry
     * point (panel create, panel import, v1 API, compat API) reaches it through
     * create() / createSlaveZone(), so a group a user is not entitled to can
     * never be forced from a form or an API payload - including an inactive
     * one, since every candidate list is already filtered on `is_active = 1`.
     *
     * An unavailable id is rejected rather than silently replaced: relocating
     * the zone to another group would publish it on nameservers the customer
     * never chose, and for a secondary zone it would also change the AXFR
     * source IP their primary has to allow.
     *
     * @param int|null $nsGroupId requested group, or null to take the user's
     *                            first available group (not the globally first
     *                            active one)
     * @return array<string, mixed> an `ns_groups` row - see docs/architecture/02-database-schema.md
     *
     * @throws NsGroupUnavailableException if $nsGroupId is not among the user's available groups
     * @throws \RuntimeException           if the user has no available group at all
     */
    private function resolveNsGroupForUser(User $user, ?int $nsGroupId): array
    {
        $candidates = $this->nsGroupCandidatesFor($user);

        if ($candidates === []) {
            throw new \RuntimeException('No NS group available. Please create an NS group first.');
        }

        if ($nsGroupId === null) {
            return $candidates[0];
        }

        foreach ($candidates as $candidate) {
            if ((int) $candidate['id'] === $nsGroupId) {
                return $candidate;
            }
        }

        throw new NsGroupUnavailableException($nsGroupId);
    }

    /**
     * The `ns_groups` rows a given user may put a zone in: every active group for
     * an admin or a user with no user group (there is no restriction to apply),
     * otherwise the groups their user group is entitled to.
     *
     * Extracted so the validator ({@see resolveNsGroupForUser()}) and the list
     * offered on the zone page ({@see getAvailableNsGroupsForZone()}) cannot
     * diverge: a list offering a group the validator then rejects is the failure
     * mode this pair exists to prevent.
     *
     * @return list<array<string, mixed>> `ns_groups` rows – see NsGroupService::getGroupById()
     */
    private function nsGroupCandidatesFor(User $user): array
    {
        $userGroupId = $user->getUserGroupId();

        return ($user->isAdmin() || $userGroupId === null)
            ? $this->nsGroupRepository->findActive()
            : $this->nsGroupRepository->findAvailableForUserGroup($userGroupId);
    }

    /**
     * The NS groups this zone could be moved into: the groups available to its
     * **owner**, not to whoever is looking. Same candidate list the change
     * validator uses, so the offered options and the validator cannot disagree.
     *
     * An unknown zone, a zone with no owner row, or an owner with no available
     * group all yield an empty list – the caller renders no choice at all.
     *
     * @return list<array<string, mixed>> `ns_groups` rows – see NsGroupService::getGroupById()
     */
    public function getAvailableNsGroupsForZone(int $zoneId): array
    {
        $zone = $this->userDomainRepository->findById($zoneId);

        if ($zone === null) {
            return [];
        }

        $owner = $this->loadOwner((int) $zone['user_id']);

        return $owner !== null ? $this->nsGroupCandidatesFor($owner) : [];
    }

    /**
     * Hydrate a zone's owner from the users table, or null when the row is gone.
     * The same hydration the security providers use, so the entitlement rules
     * read the owner exactly as an authenticated request would.
     */
    private function loadOwner(int $userId): ?User
    {
        $row = $this->userRepository->findById($userId);

        return $row !== null ? User::fromArray($row) : null;
    }

    /**
     * Move an existing zone into another NS group: re-provision it on the new
     * group's nameservers and schedule the old group's copies for removal after
     * the registrar-delegation grace period.
     *
     * Both zone types take the same path – validate, commit the intent, then
     * {@see syncZoneToPowerDns()}. There is no bespoke migration path, because
     * both sync paths are idempotent and both re-read the group the row now
     * names. The removal is deferred (never immediate) whenever the effective NS
     * hostnames change, because resolvers keep following the delegation
     * registered at the registrar until the customer updates it; when the
     * hostnames are provably unchanged, nothing to propagate means nothing to
     * wait for and the drain runs at once.
     *
     * A PowerDNS failure never rolls `ns_group_id` back: the row stays `failed`
     * and the app:dns:sync worker retries it. Reverting would strand whatever was
     * already provisioned and move the disagreement to the other side.
     *
     * An immediate drain that could not reach one of the old group's servers is
     * *not* immediate after all: a tracking row is opened due at once, so the
     * nightly drain retries it. Nothing else would, and a copy nobody tracks
     * keeps answering for the zone from a group it has left.
     *
     * @param User $actor who is performing the move (audit only) – availability is
     *                    always resolved against the zone's owner, so an admin
     *                    cannot park a customer's zone in a group that customer
     *                    could never have chosen
     * @return array{drained_immediately: bool, drain_after: string|null, synced: bool}
     *         `drain_after` is the UTC datetime the deferred drain becomes due,
     *         null only when the copies were removed from every one of the old
     *         group's servers on the spot
     *
     * @throws \InvalidArgumentException   unknown zone, zone not active, or the target group is the current one
     * @throws NsGroupUnavailableException if the target group is not one the OWNER may use
     * @throws \RuntimeException           if the owner cannot be loaded, has no available group, or the target group has no member servers
     */
    public function changeNsGroup(int $zoneId, int $nsGroupId, User $actor): array
    {
        $zone = $this->userDomainRepository->findById($zoneId);

        if ($zone === null) {
            throw new \InvalidArgumentException('Zone not found.');
        }

        // An admin bypasses ZoneVoter::EDIT, but the zone lifecycle owns the
        // suspended / pending_delete states: a zone on its way out must not be
        // re-provisioned onto another group's nameservers.
        if ($zone['status'] !== 'active') {
            throw new \InvalidArgumentException('Only an active zone can be moved to another NS group.');
        }

        $ownerId = (int) $zone['user_id'];
        $owner = $this->loadOwner($ownerId);

        if ($owner === null) {
            throw new \RuntimeException('Zone owner not found.');
        }

        // The reuse that keeps one implementation of the availability rule – and
        // it resolves against the owner, never the actor.
        $newGroup = $this->resolveNsGroupForUser($owner, $nsGroupId);
        $newGroupId = (int) $newGroup['id'];
        $oldGroupId = (int) $zone['ns_group_id'];

        if ($newGroupId === $oldGroupId) {
            throw new \InvalidArgumentException('The zone is already in this NS group.');
        }

        $newGroupServers = $this->nsGroupServerRepository->findServersByGroupId($newGroupId);

        if ($newGroupServers === []) {
            throw new \RuntimeException('The target NS group has no member servers.');
        }

        // Compute the delegation delta BEFORE mutating: identical effective NS
        // hostnames mean the published NS set does not change, so there is no
        // registrar lag to wait out. Do not assume when that fires - aliases are
        // scoped to the group's member servers, so a white-label user does not
        // automatically get identical hostnames across two groups.
        $useAliases = $this->resolveUseAliases($ownerId, $zoneId);
        $oldHostnames = $this->effectiveNsHostnames($ownerId, $oldGroupId, $useAliases);
        $newHostnames = $this->effectiveNsHostnames($ownerId, $newGroupId, $useAliases, $newGroupServers);
        $delegationUnchanged = $oldHostnames === $newHostnames;

        $drainAfter = $delegationUnchanged
            ? null
            : (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                ->modify(sprintf('+%d days', self::NS_GROUP_DRAIN_GRACE_DAYS))
                ->format('Y-m-d H:i:s');

        // Commit the intent atomically. The row lock is what stops two
        // concurrent moves from each capturing a stale $oldGroupId and stranding
        // copies on the group the other one missed.
        $this->connection->beginTransaction();
        try {
            $locked = $this->userDomainRepository->findByIdForUpdate($zoneId);

            if ($locked === null) {
                throw new \InvalidArgumentException('Zone not found.');
            }

            $oldGroupId = (int) $locked['ns_group_id'];

            $this->userDomainRepository->update($zoneId, [
                'ns_group_id' => $newGroupId,
                'sync_status' => 'pending',
                'updated_at' => $this->now(),
            ]);

            // Moving back onto a group with an open drain cancels it: the zone
            // is served from there again, so there is nothing to remove.
            $this->migrationRepository->deleteOpen($zoneId, $newGroupId);

            if ($drainAfter !== null && $oldGroupId > 0) {
                $this->migrationRepository->open($zoneId, $oldGroupId, $newGroupId, $drainAfter);
            }

            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();

            throw $e;
        }

        // Provision on the new group. Nothing bespoke: syncMasterZone() rebuilds
        // the SOA (MNAME = the new group's lowest-sort_order server) and the NS
        // rrset, (re)creates the slave copies idempotently and NOTIFYs;
        // syncSlaveZone() does the equivalent fan-out for a secondary zone.
        $synced = $this->syncZoneToPowerDns($zoneId);

        // Provision, then remove - never the reverse. Both groups answering
        // during the overlap is harmless (identical authoritative data); an
        // unserved zone is not.
        if ($drainAfter === null && $oldGroupId > 0) {
            $drain = $this->drainNsGroupCopies($zone['domain_name'], $oldGroupId, $newGroupId);

            if ($drain['failed'] > 0) {
                // The drain is non-fatal per server, so an unreachable member
                // still holds its copy and nothing here would ever retry. Hand
                // it to the same tracking table, due immediately: the nightly
                // drain then finishes the job and closes the row only once every
                // member is clear. This is the immediate-drain twin of the rule
                // the cron follows.
                $drainAfter = $this->now();
                $this->migrationRepository->open($zoneId, $oldGroupId, $newGroupId, $drainAfter);
            }
        }

        if ($zone['type'] === 'slave') {
            // Give the customer an immediate verdict rather than an SOA refresh
            // interval of silence. Best-effort: the move itself is done.
            try {
                $this->retransferZone($zoneId);
            } catch (\Throwable $e) {
                $this->logger->warning('Retransfer after an NS group change failed for zone {zone}: {error}', [
                    'zone' => $zone['domain_name'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // On the OWNER's audit trail even when an admin acted, matching
        // zone.ns_aliases_grandfathered.
        $this->auditLogService->logAction('zone.ns_group_change', 'zone', (string) $zoneId, [
            'domain_name' => $zone['domain_name'],
            'from' => $zone['ns_group_name'] ?? null,
            'to' => $newGroup['name'] ?? null,
            'zone_type' => $zone['type'],
            'actor' => ($actor->isAdmin() && $actor->getId() !== $ownerId) ? 'admin' : 'owner',
            'drain_after' => $drainAfter,
            'synced' => $synced,
        ], $ownerId);

        // A generic zone.updated rather than a single-purpose
        // zone.ns_group_changed, so later zone mutations reuse it. The payload
        // names groups by slug - the API's public identifier for a group - while
        // the audit entry above uses the human-readable name.
        $this->webhookService->dispatch('zone.updated', [
            'zone' => ['id' => (string) $zoneId, 'name' => $zone['domain_name']],
            'changes' => [
                'ns_group' => [
                    'from' => $zone['ns_group_slug'] ?? null,
                    'to' => $newGroup['slug'] ?? null,
                ],
            ],
        ], $ownerId);

        return [
            'drained_immediately' => $drainAfter === null,
            'drain_after' => $drainAfter,
            'synced' => $synced,
        ];
    }

    /**
     * The NS hostnames a zone of this owner would publish in a given group.
     * Returned sorted, because the comparison that decides whether the
     * delegation changed is a set comparison, not an ordering one.
     *
     * @param list<array<string, mixed>>|null $servers the group's member servers when the
     *        caller already has them, otherwise they are looked up
     * @return list<string> hostnames with a trailing dot
     */
    private function effectiveNsHostnames(int $ownerId, int $nsGroupId, bool $useAliases, ?array $servers = null): array
    {
        if ($nsGroupId <= 0) {
            return [];
        }

        $servers ??= $this->nsGroupServerRepository->findServersByGroupId($nsGroupId);
        $hostnames = $this->nsAliasService->getEffectiveNsHostnames($ownerId, $nsGroupId, $servers, $useAliases);
        sort($hostnames);

        return array_values($hostnames);
    }

    /**
     * Remove one zone's copies from a group it has left, keeping every server
     * that is also a member of the group the zone is in now – two groups may
     * share member servers, and such a server still has to answer for the zone.
     *
     * @return array{removed: int, failed: int} see
     *         {@see NsServerService::removeZoneFromGroupServers()}: the drain is
     *         non-fatal per server, so `failed > 0` means copies are still out
     *         there on the servers it could not reach
     */
    private function drainNsGroupCopies(string $domainName, int $oldGroupId, int $currentGroupId): array
    {
        $keep = $currentGroupId > 0
            ? $this->nsGroupServerRepository->findServerIdsByGroupId($currentGroupId)
            : [];

        return $this->nsServerService->removeZoneFromGroupServers($domainName . '.', $oldGroupId, $keep);
    }

    /**
     * Remove a zone's copies from every NS group it is still draining from, and
     * close the tracking rows. The one implementation of the rule "a zone on its
     * way out takes its old groups' copies with it", shared by delete() and
     * markZonesForDeletion(): both destroy the zone row, and the FK cascade
     * takes the open `zone_ns_group_migrations` rows with it, so a copy left
     * behind here would answer for a domain the customer no longer owns with
     * nothing left to record that it exists.
     *
     * Unlike the cron drain, an unreachable server cannot leave the row open
     * here: the zone is on its way out, the cascade destroys the row either way,
     * and there would be nothing left for a retry to act on. The failure is
     * logged instead, naming the reconcile command as the operator's remedy –
     * once the row is gone, that copy is an ordinary orphan again.
     *
     * @param array<string, mixed> $zone a `user_domains` row – see getZoneById()
     */
    private function drainDeferredNsGroups(array $zone): void
    {
        $zoneId = (int) $zone['id'];
        $currentGroupId = (int) ($zone['ns_group_id'] ?? 0);

        foreach ($this->migrationRepository->findOpenGroupIdsByZone($zoneId) as $oldGroupId) {
            $drain = $this->drainNsGroupCopies((string) $zone['domain_name'], $oldGroupId, $currentGroupId);

            if ($drain['failed'] > 0) {
                $this->logger->warning(
                    'Zone {zone} is being removed while {count} server(s) of NS group {group} could not be reached: their copies may survive it. Run app:dns:reconcile-group on that group.',
                    [
                        'zone' => $zone['domain_name'],
                        'count' => $drain['failed'],
                        'group' => $oldGroupId,
                    ],
                );
            }

            $this->migrationRepository->deleteOpen($zoneId, $oldGroupId);
        }
    }

    /**
     * The stored form of a zone name: lowercase ACE without a trailing dot. Only a plain
     * host name passes. An escaped spelling (`v\105ctim.com`) is another string to the
     * uniqueness checks but the same zone to PowerDNS, so it would open somebody else's.
     *
     * @throws \InvalidArgumentException if the name is not a valid domain name
     */
    private function normalizeDomainName(string $name): string
    {
        $name = rtrim(mb_strtolower(trim($name)), '.');
        $ace = IdnNormalizer::toAscii($name);

        if ($ace === null || !DomainNameValidator::isValid($ace)) {
            throw new \InvalidArgumentException(sprintf('Invalid domain name: "%s".', $name));
        }

        return $ace;
    }

    /**
     * The active server ids that must be left alone while reconciling: the
     * members of every group this zone is still draining from. Reconciling the
     * zone's **new** group finds those servers among its outsiders, and pruning
     * them there would silently void the grace period the deferred drain exists
     * for – on a command an operator runs for unrelated reasons.
     *
     * @return list<int> `ns_servers` ids
     */
    private function deferredServerIdsForZone(int $zoneId): array
    {
        $ids = [];

        foreach ($this->migrationRepository->findOpenGroupIdsByZone($zoneId) as $groupId) {
            foreach ($this->nsGroupServerRepository->findServerIdsByGroupId($groupId) as $serverId) {
                $ids[$serverId] = $serverId;
            }
        }

        return array_values($ids);
    }

    private function checkZoneNotExistsOnServers(string $domainName, int $nsGroupId): void
    {
        $pdnsName = $domainName . '.';

        try {
            $existsHere = $this->powerDnsClient->zoneExists($pdnsName);
        } catch (\Throwable $e) {
            $existsHere = false;
            $this->logger->warning('Failed to check zone existence on the panel server: {error}', [
                'zone' => $pdnsName,
                'error' => $e->getMessage(),
            ]);
        }

        if ($existsHere) {
            throw new ZoneExistsOnServerException($domainName, 'PowerDNS');
        }

        $servers = $this->nsGroupServerRepository->findSlaveServersByGroupId($nsGroupId);

        foreach ($servers as $server) {
            try {
                $client = $this->nsServerService->createClientForServer($server, 5.0);

                if ($client->zoneExists($pdnsName)) {
                    throw new ZoneExistsOnServerException($domainName, $server['hostname']);
                }
            } catch (ZoneExistsOnServerException $e) {
                throw $e;
            } catch (\Throwable $e) {
                $this->logger->warning('Failed to check zone existence on server {server}: {error}', [
                    'server' => $server['hostname'],
                    'zone' => $pdnsName,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Suspend all of a user's active zones when the account is suspended. Zones
     * stay in PowerDNS, so the account can be resumed. Returns the count.
     */
    public function suspendZonesForUser(int $userId): int
    {
        return $this->userDomainRepository->updateStatusForUser($userId, 'active', 'suspended');
    }

    /**
     * Mark the given zones pending_delete and remove them from the slave and
     * master PowerDNS servers, including the servers of any NS group a zone is
     * still draining from. Panel rows are purged later by purgeZones().
     *
     * @param list<int> $zoneIds
     */
    public function markZonesForDeletion(array $zoneIds): int
    {
        $count = 0;

        foreach ($zoneIds as $zoneId) {
            $zone = $this->userDomainRepository->findById($zoneId);

            if ($zone === null) {
                continue;
            }

            $pdnsName = $zone['domain_name'] . '.';

            // Mark as pending_delete FIRST (before PowerDNS operations)
            $this->userDomainRepository->updateStatus($zoneId, 'pending_delete');

            // Same rule as delete(): the copies on a group the zone left are
            // still out there, and purgeZones() will cascade their tracking rows
            // away.
            $this->drainDeferredNsGroups($zone);

            // Delete from slave servers only
            if ($zone['ns_group_id'] !== null) {
                $slaveServers = $this->nsGroupServerRepository->findSlaveServersByGroupId((int) $zone['ns_group_id']);

                foreach ($slaveServers as $server) {
                    try {
                        $client = $this->nsServerService->createClientForServer($server);
                        $client->deleteZone($pdnsName);
                    } catch (\Throwable $e) {
                        $this->logger->warning('Failed to delete slave zone from server {server}: {error}', [
                            'server' => $server['hostname'],
                            'zone' => $pdnsName,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            // Delete from master PowerDNS
            try {
                $this->powerDnsClient->deleteZone($pdnsName);
            } catch (\Throwable $e) {
                $this->logger->warning('Failed to delete zone from PowerDNS during lifecycle: {error}', [
                    'zone' => $pdnsName,
                    'error' => $e->getMessage(),
                ]);
            }

            $count++;
        }

        return $count;
    }

    /**
     * Permanently delete the given zone rows from the panel DB (final step of
     * the deletion lifecycle, after markZonesForDeletion()). Returns the count.
     *
     * @param list<int> $zoneIds
     */
    public function purgeZones(array $zoneIds): int
    {
        if ($zoneIds === []) {
            return 0;
        }

        $count = count($zoneIds);
        $this->userDomainRepository->deleteByIds($zoneIds);

        return $count;
    }

    /**
     * Reactivate a user's zones: flip suspended zones back to
     * active and recreate pending_delete zones in PowerDNS (DNSSEC is reset –
     * keys are lost on recreation). Returns the number of zones reactivated.
     *
     * **Deliberately not gated on `slave_zones`.** It restores zones the customer
     * already owns, after an admin unsuspend; refusing to bring a
     * secondary zone back would strand it, and
     * the caller has no way to tell the customer why. Creation is gated in
     * createSlaveZone(); restoration is not.
     */
    public function reactivateZonesForUser(int $userId): int
    {
        // Reactivate suspended zones directly
        $reactivated = $this->userDomainRepository->updateStatusForUser($userId, 'suspended', 'active');

        // For pending_delete zones, recreate empty zones in PowerDNS
        $pendingDeleteZones = $this->userDomainRepository->findByUserIdAndStatus($userId, 'pending_delete');

        foreach ($pendingDeleteZones as $zone) {
            $zoneId = (int) $zone['id'];

            // The keys are gone with the zone.
            if (!empty($zone['dnssec_enabled'])) {
                $this->userDomainRepository->updateDnssec($zoneId, false);
            }

            // Active first: if a server cannot be reached now, app:dns:sync tries again.
            $this->userDomainRepository->updateStatus($zoneId, 'active');
            $this->syncZoneToPowerDns($zoneId);
            $reactivated++;
        }

        return $reactivated;
    }

    /**
     * Recreate slave zones on all NS group servers for a given NS group.
     * Deletes existing slave zones and creates them with the correct master IP.
     *
     * @return array{total: int, fixed: int, failed: int, skipped: int}
     */
    public function recreateSlaveZonesForGroup(int $nsGroupId, ?callable $onProgress = null): array
    {
        $nsGroup = $this->nsGroupRepository->findById($nsGroupId);

        if ($nsGroup === null) {
            throw new \RuntimeException('NS group not found.');
        }

        $masterIps = $this->resolveMasterIps($nsGroupId, $nsGroup);

        if ($masterIps === []) {
            throw new \RuntimeException('Cannot determine master server IP. Either mark a server as master in the group, or set master_server_ip on the NS group.');
        }

        $slaveServers = $this->nsGroupServerRepository->findSlaveServersByGroupId($nsGroupId);

        if ($slaveServers === []) {
            throw new \RuntimeException('NS group has no slave servers.');
        }

        $zones = $this->userDomainRepository->findActiveByNsGroup($nsGroupId);
        $stats = ['total' => count($zones), 'fixed' => 0, 'failed' => 0, 'skipped' => 0];

        foreach ($zones as $zone) {
            $pdnsName = $zone['domain_name'] . '.';

            foreach ($slaveServers as $server) {
                try {
                    $client = $this->nsServerService->createClientForServer($server);

                    // Delete existing slave zone (ignore 404)
                    try {
                        $client->deleteZone($pdnsName);
                    } catch (\Throwable) {
                        // Zone may not exist, that's fine
                    }

                    // Create with correct master IPs (IPv4 + optional IPv6)
                    $client->createSlaveZone($pdnsName, $masterIps);
                } catch (\Throwable $e) {
                    $this->logger->warning('Failed to recreate slave zone on server {server}: {error}', [
                        'server' => $server['hostname'],
                        'zone' => $pdnsName,
                        'error' => $e->getMessage(),
                    ]);
                    $stats['failed']++;

                    if ($onProgress !== null) {
                        $onProgress($zone['domain_name'], $server['hostname'], 'error', $e->getMessage());
                    }

                    continue;
                }

                if ($onProgress !== null) {
                    $onProgress($zone['domain_name'], $server['hostname'], 'ok', null);
                }
            }

            $stats['fixed']++;
        }

        return $stats;
    }

    /**
     * Reconcile every active master zone of an NS group to the group's current
     * desired state:
     *  - (apply) rebuild SOA + NS rrsets and (re)create slave zones on the
     *    current member servers, via the normal sync path;
     *  - prune orphan slave copies still present on active servers that are no
     *    longer members of the group.
     *
     * In dry-run mode nothing is written: the returned `missing` / `orphans`
     * lists report which zones are absent on a current member or still present
     * on a non-member, i.e. the drift an apply run would fix.
     *
     * **A copy covered by an open NS-group migration is not an orphan.** A zone
     * moved into this group deliberately keeps its copies on the group it left
     * until the registrar-delegation grace period elapses; those servers show up
     * among this group's non-members, so without this exception a reconcile run
     * for an unrelated reason would drain them on the spot and void the grace
     * period. They are reported as `deferred` instead and left in place – the
     * app:zone:lifecycle drain owns their removal.
     *
     * @param callable(string, string, string, ?string): void|null $onProgress
     *        Receives (domain, serverHostname, status, detail) where status is
     *        one of: synced, fail, missing, orphan, deferred.
     *
     * @return array{
     *     total: int, synced: int, failed: int, pruned: int,
     *     missing: list<array{zone: string, server: string}>,
     *     orphans: list<array{zone: string, server: string}>,
     *     deferred: list<array{zone: string, server: string}>
     * }
     */
    public function reconcileGroup(int $nsGroupId, bool $dryRun = false, ?callable $onProgress = null): array
    {
        $nsGroup = $this->nsGroupRepository->findById($nsGroupId);

        if ($nsGroup === null) {
            throw new \RuntimeException('NS group not found.');
        }

        $zones = $this->userDomainRepository->findActiveByNsGroup($nsGroupId);
        $slaveServers = $this->nsGroupServerRepository->findSlaveServersByGroupId($nsGroupId);

        // Active non-master servers that are NOT current members: any of this
        // group's zones still present there is an orphan left by a past change.
        $memberIds = array_map(static fn (array $s): int => (int) $s['id'], $slaveServers);
        $outsiders = array_values(array_filter(
            $this->nsServerService->getActiveServers(),
            static fn (array $s): bool => empty($s['is_master']) && !in_array((int) $s['id'], $memberIds, true)
        ));

        $stats = [
            'total' => count($zones),
            'synced' => 0,
            'failed' => 0,
            'pruned' => 0,
            'missing' => [],
            'orphans' => [],
            'deferred' => [],
        ];

        foreach ($zones as $zone) {
            $pdnsName = $zone['domain_name'] . '.';
            $deferredServerIds = $this->deferredServerIdsForZone((int) $zone['id']);

            // Orphan detection runs in both modes (and prunes on apply).
            foreach ($outsiders as $server) {
                if ($this->serverHasZone($server, $pdnsName) !== true) {
                    continue;
                }

                // Still inside its grace window on the group it left: reported,
                // never pruned.
                if (in_array((int) $server['id'], $deferredServerIds, true)) {
                    $stats['deferred'][] = ['zone' => $zone['domain_name'], 'server' => $server['hostname']];

                    if ($onProgress !== null) {
                        $onProgress($zone['domain_name'], $server['hostname'], 'deferred', null);
                    }

                    continue;
                }

                $stats['orphans'][] = ['zone' => $zone['domain_name'], 'server' => $server['hostname']];

                if ($onProgress !== null) {
                    $onProgress($zone['domain_name'], $server['hostname'], 'orphan', $dryRun ? null : 'pruned');
                }

                if (!$dryRun) {
                    try {
                        $this->nsServerService->createClientForServer($server)->deleteZone($pdnsName);
                        $stats['pruned']++;
                    } catch (\Throwable $e) {
                        $this->logger->warning('Failed to prune orphan zone {zone} from {server}: {error}', [
                            'zone' => $pdnsName,
                            'server' => $server['hostname'],
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            if ($dryRun) {
                // Missing detection only matters for the dry-run report; an
                // apply run recreates zones on all members regardless.
                foreach ($slaveServers as $server) {
                    if ($this->serverHasZone($server, $pdnsName) === false) {
                        $stats['missing'][] = ['zone' => $zone['domain_name'], 'server' => $server['hostname']];

                        if ($onProgress !== null) {
                            $onProgress($zone['domain_name'], $server['hostname'], 'missing', null);
                        }
                    }
                }

                continue;
            }

            // Apply: a full sync, which (re)creates the zone on the current members.
            if ($this->syncZoneToPowerDns((int) $zone['id'])) {
                $stats['synced']++;

                if ($onProgress !== null) {
                    $onProgress($zone['domain_name'], '', 'synced', null);
                }
            } else {
                $stats['failed']++;

                if ($onProgress !== null) {
                    $onProgress($zone['domain_name'], '', 'fail', null);
                }
            }
        }

        return $stats;
    }

    /**
     * Reconcile every NS group. Returns a per-slug map of reconcileGroup stats.
     *
     * @param callable(string, string, string, ?string): void|null $onProgress
     *
     * @return array<string, array{total: int, synced: int, failed: int, pruned: int, missing: list<array{zone: string, server: string}>, orphans: list<array{zone: string, server: string}>, deferred: list<array{zone: string, server: string}>}>
     */
    public function reconcileAllGroups(bool $dryRun = false, ?callable $onProgress = null): array
    {
        $result = [];

        foreach ($this->nsGroupRepository->findAll() as $group) {
            $result[(string) $group['slug']] = $this->reconcileGroup((int) $group['id'], $dryRun, $onProgress);
        }

        return $result;
    }

    /**
     * Whether a zone exists on a server, or null if the server cannot be
     * reached (so a transient error never reads as drift in either direction).
     *
     * @param array<string, mixed> $server
     */
    private function serverHasZone(array $server, string $pdnsName): ?bool
    {
        try {
            return $this->nsServerService->createClientForServer($server)->zoneExists($pdnsName);
        } catch (\Throwable $e) {
            $this->logger->warning('Drift check failed for {server} on {zone}: {error}', [
                'server' => $server['hostname'] ?? '',
                'zone' => $pdnsName,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Build the SOA RNAME (responsible-party email) from the NS group's
     * admin_email, encoded per RFC 1035: the "@" becomes a dot and dots in the
     * local part are escaped. Falls back to "admin.<zone>" when the group has
     * no (usable) admin email configured.
     *
     * e.g. "hostmaster@example.com" + "example.com." -> "hostmaster.example.com."
     */
    private function soaRname(?string $adminEmail, string $pdnsName): string
    {
        $email = $adminEmail !== null ? trim($adminEmail) : '';

        if ($email === '' || !str_contains($email, '@')) {
            return 'admin.' . $pdnsName;
        }

        [$local, $domain] = explode('@', $email, 2);
        $local = str_replace('.', '\\.', $local);

        return $local . '.' . rtrim($domain, '.') . '.';
    }

    /**
     * Resolve the master server IP for AXFR transfers.
     * Priority: master server in group -> master_server_ip from NS group.
     *
     * Returns the master's IPv4 and (when configured) IPv6 address so a
     * dual-stack slave can AXFR over either stack – PowerDNS accepts the same
     * primary listed once per address family in a zone's masters list.
     *
     * @param array<string, mixed>|null $nsGroup
     *
     * @return list<string> Empty when no master IP can be determined
     */
    private function resolveMasterIps(int $nsGroupId, ?array $nsGroup): array
    {
        $masterServer = $this->nsGroupServerRepository->findMasterServerByGroupId($nsGroupId);

        if ($masterServer !== null) {
            return $this->filterIps([
                $masterServer['ip_address'] ?? null,
                $masterServer['ipv6_address'] ?? null,
            ]);
        }

        return $this->filterIps([
            $nsGroup['master_server_ip'] ?? null,
            $nsGroup['master_server_ipv6'] ?? null,
        ]);
    }

    /**
     * @param array<int, string|null> $ips
     *
     * @return list<string>
     */
    private function filterIps(array $ips): array
    {
        $result = [];

        foreach ($ips as $ip) {
            $ip = trim((string) $ip);

            if ($ip !== '') {
                $result[] = $ip;
            }
        }

        return $result;
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
