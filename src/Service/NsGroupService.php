<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Repository\NsGroupRepository;
use App\Repository\NsGroupServerRepository;
use App\Repository\NsGroupUserGroupRepository;
use App\Repository\UserDomainRepository;
use App\Repository\ZoneNsGroupMigrationRepository;
use App\Validator\ValidationHelper;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Manage NS server groups (e.g. RU / EU): CRUD over the groups, their
 * member servers, and the user groups allowed to use them. A group bundles the
 * slave nameservers a zone is published to plus its SOA defaults (admin email,
 * default TTL, fallback master IPs). Editing a group's membership, master IP,
 * or TTL marks its zones pending re-sync and drains ex-member servers.
 *
 * @see \App\Repository\NsGroupRepository the `ns_groups` table
 * @see NsServerService individual NS servers and slave provisioning
 * @see ZoneService consumes a group when creating / syncing zones
 */
class NsGroupService
{
    private const MAX_NAME_LENGTH = 100;
    private const MAX_SLUG_LENGTH = 50;
    public function __construct(
        private NsGroupRepository $nsGroupRepository,
        private NsGroupServerRepository $nsGroupServerRepository,
        private NsGroupUserGroupRepository $nsGroupUserGroupRepository,
        private UserDomainRepository $userDomainRepository,
        private NsServerService $nsServerService,
        private AuditLogService $auditLogService,
        private ZoneNsGroupMigrationRepository $migrationRepository,
    ) {
    }

    /**
     * All NS groups. Each is an `ns_groups` row – see getGroupById().
     *
     * @return list<array<string, mixed>>
     */
    public function getAllGroups(): array
    {
        return $this->nsGroupRepository->findAll();
    }

    /**
     * One NS group by id, or null. Canonical `ns_groups` row (columns incl. id,
     * name, slug, description, admin_email, master_server_ip,
     * master_server_ipv6, default_ttl, is_active, sort_order, created_at,
     * updated_at) – see docs/architecture/02-database-schema.md.
     *
     * @return array<string, mixed>|null
     */
    public function getGroupById(int $id): ?array
    {
        return $this->nsGroupRepository->findById($id);
    }

    /**
     * One NS group by slug, or null. An `ns_groups` row – see getGroupById().
     *
     * @return array<string, mixed>|null
     */
    public function getGroupBySlug(string $slug): ?array
    {
        return $this->nsGroupRepository->findBySlug($slug);
    }

    /**
     * Active NS groups. Each is an `ns_groups` row – see getGroupById().
     *
     * @return list<array<string, mixed>>
     */
    public function getActiveGroups(): array
    {
        return $this->nsGroupRepository->findActive();
    }

    /**
     * The group's member NS servers. Each is an `ns_servers` row – see
     * docs/architecture/02-database-schema.md.
     *
     * @return list<array<string, mixed>>
     */
    public function getGroupServers(int $groupId): array
    {
        return $this->nsGroupServerRepository->findServersByGroupId($groupId);
    }

    /**
     * The group's AXFR source addresses: the IPv4 **and** IPv6 of its master
     * server (`is_master = 1`), falling back to the group's own `master_server_ip`
     * / `master_server_ipv6` when it has no member master. These are the addresses
     * a customer's primary DNS must allow in its `allow-transfer` ACL for a slave
     * zone in this group to transfer, because the panel master pulls the zone from
     * that primary using them.
     *
     * Both families are returned, not just the IPv4 that used to be published
     * here: which one the transfer actually leaves from is decided by the master's
     * own address family, and a secondary created from an IPv6 primary (an
     * ISPmanager reached over IPv6, for instance) transfers over IPv6 - naming
     * only the IPv4 sent the customer to write an ACL that could never match.
     *
     * Same resolution order as the masters list a slave zone is created with
     * ({@see ZoneService::createSlaveZone}), so the addresses shown are the ones
     * the zone will really use.
     *
     * @return list<string> IPv4 first, then IPv6; empty when neither is configured
     */
    public function getAxfrSourceIps(int $groupId): array
    {
        $master = $this->nsGroupServerRepository->findMasterServerByGroupId($groupId);

        if ($master !== null) {
            return $this->nonEmptyIps([$master['ip_address'] ?? null, $master['ipv6_address'] ?? null]);
        }

        $group = $this->nsGroupRepository->findById($groupId) ?? [];

        return $this->nonEmptyIps([$group['master_server_ip'] ?? null, $group['master_server_ipv6'] ?? null]);
    }

    /**
     * @param list<mixed> $ips
     *
     * @return list<string>
     */
    private function nonEmptyIps(array $ips): array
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

    /**
     * The ids of the group's member NS servers.
     *
     * @return list<int>
     */
    public function getGroupServerIds(int $groupId): array
    {
        return $this->nsGroupServerRepository->findServerIdsByGroupId($groupId);
    }

    /**
     * Get user group IDs assigned to an NS group.
     * Empty array means available to all user groups.
     *
     * @return int[]
     */
    public function getGroupUserGroupIds(int $groupId): array
    {
        return $this->nsGroupUserGroupRepository->findUserGroupIdsByNsGroupId($groupId);
    }

    /**
     * Active NS groups available to a specific user group. Each is an
     * `ns_groups` row – see getGroupById().
     *
     * @return list<array<string, mixed>>
     */
    public function getAvailableForUserGroup(int $userGroupId): array
    {
        return $this->nsGroupRepository->findAvailableForUserGroup($userGroupId);
    }

    /**
     * Active NS groups a user may pick when creating a zone. Every surface that
     * *lists* groups must use this, so the list and the validator in
     * {@see ZoneService} agree on what the user is entitled to. Each is an
     * `ns_groups` row – see getGroupById().
     *
     * Admins get every active group (the same bypass `slave_zones` and the
     * domain quota already grant them), even when they are themselves assigned
     * to a user group. A user with no user group also gets every active group:
     * there is no restriction to apply, and `ns_group_user_groups` is opt-in
     * (a group with no rows is available to everyone).
     *
     * @return list<array<string, mixed>>
     */
    public function getAvailableForUser(User $user): array
    {
        $userGroupId = $user->getUserGroupId();

        if ($user->isAdmin() || $userGroupId === null) {
            return $this->nsGroupRepository->findActive();
        }

        return $this->nsGroupRepository->findAvailableForUserGroup($userGroupId);
    }

    /**
     * Active NS groups available to any of the given user groups (used to show
     * which NS groups a plan's users will get). Each is an `ns_groups` row –
     * see getGroupById().
     *
     * @param int[] $userGroupIds
     *
     * @return list<array<string, mixed>>
     */
    public function getAvailableForUserGroups(array $userGroupIds): array
    {
        if ($userGroupIds === []) {
            // No groups = no NS groups available
            return [];
        }

        return $this->nsGroupRepository->findAvailableForUserGroups($userGroupIds);
    }

    /**
     * Check if an NS group is available to a user.
     */
    public function isAvailableToUserGroup(int $nsGroupId, int $userGroupId): bool
    {
        return $this->nsGroupUserGroupRepository->isNsGroupAvailableToUserGroup($nsGroupId, $userGroupId);
    }

    /**
     * Create an NS group, sync its member servers and allowed user groups, and
     * audit-log it. Validates first; on failure returns the error map instead
     * of inserting.
     *
     * @param int[] $serverIds     member NS server ids
     * @param int[] $userGroupIds  allowed user-group ids (empty = all)
     *
     * @return int|array<string, string|TranslatableMessage> the new group id, or a field => validation-error map
     */
    public function createGroup(string $name, string $slug, ?string $description, ?string $adminEmail, ?string $masterServerIp, ?string $masterServerIpv6, int $defaultTtl, bool $isActive, int $sortOrder, array $serverIds, array $userGroupIds = []): int|array
    {
        $errors = $this->validateGroup($name, $slug, $adminEmail, $masterServerIp, $masterServerIpv6, $defaultTtl);

        if ($errors !== []) {
            return $errors;
        }

        $masterServerIpv6 = $this->normalizeIpv6($masterServerIpv6);
        $serverIds = array_values(array_unique($serverIds));
        $userGroupIds = array_values(array_unique($userGroupIds));

        $id = $this->nsGroupRepository->create([
            'name' => $name,
            'slug' => $slug,
            'description' => $description,
            'admin_email' => $adminEmail,
            'master_server_ip' => $masterServerIp,
            'master_server_ipv6' => $masterServerIpv6,
            'default_ttl' => $defaultTtl,
            'is_active' => $isActive ? 1 : 0,
            'sort_order' => $sortOrder,
            'created_at' => $this->now(),
            'updated_at' => $this->now(),
        ]);

        // User groups first (empty = available to all): a failure below must not leave the group open.
        $this->nsGroupUserGroupRepository->syncUserGroups($id, $userGroupIds);

        if ($serverIds !== []) {
            $this->nsGroupServerRepository->syncGroupServers($id, $serverIds);
        }

        $this->auditLogService->logAction('ns_group.create', 'ns_group', (string) $id, [
            'name' => $name,
            'slug' => $slug,
        ]);

        return $id;
    }

    /**
     * Update an NS group and re-sync its servers / user groups. When the server
     * set, master IP(s), or default TTL changed, drains ex-member servers and
     * marks the group's zones pending so the async worker reconciles them.
     * Validates first; on failure returns the error map and makes no change.
     *
     * @param int[] $serverIds     member NS server ids
     * @param int[] $userGroupIds  allowed user-group ids (empty = all)
     *
     * @return array<string, string|TranslatableMessage> field => validation-error map (empty on success)
     */
    public function updateGroup(int $id, string $name, string $slug, ?string $description, ?string $adminEmail, ?string $masterServerIp, ?string $masterServerIpv6, int $defaultTtl, bool $isActive, int $sortOrder, array $serverIds, array $userGroupIds = []): array
    {
        $errors = $this->validateGroup($name, $slug, $adminEmail, $masterServerIp, $masterServerIpv6, $defaultTtl, $id);

        if ($errors !== []) {
            return $errors;
        }

        $masterServerIpv6 = $this->normalizeIpv6($masterServerIpv6);
        $serverIds = array_values(array_unique($serverIds));
        $userGroupIds = array_values(array_unique($userGroupIds));

        // Capture current state before mutating, to detect changes that
        // require re-syncing the group's existing zones.
        $existing = $this->nsGroupRepository->findById($id);
        $oldServerIds = $this->nsGroupServerRepository->findServerIdsByGroupId($id);
        $oldMasterIp = $existing['master_server_ip'] ?? null;
        $oldMasterIpv6 = $existing['master_server_ipv6'] ?? null;
        $oldDefaultTtl = (int) ($existing['default_ttl'] ?? 3600);
        $removedServerIds = array_values(array_diff(
            array_map('intval', $oldServerIds),
            array_map('intval', $serverIds)
        ));

        $this->nsGroupRepository->update($id, [
            'name' => $name,
            'slug' => $slug,
            'description' => $description,
            'admin_email' => $adminEmail,
            'master_server_ip' => $masterServerIp,
            'master_server_ipv6' => $masterServerIpv6,
            'default_ttl' => $defaultTtl,
            'is_active' => $isActive ? 1 : 0,
            'sort_order' => $sortOrder,
            'updated_at' => $this->now(),
        ]);

        $this->nsGroupServerRepository->syncGroupServers($id, $serverIds);

        // Sync user groups (empty = available to all)
        $this->nsGroupUserGroupRepository->syncUserGroups($id, $userGroupIds);

        // Servers removed from the group keep stale slave copies of its zones
        // (and keep pulling them via AXFR). Drain them now so the membership
        // change fully propagates – the async re-sync below only (re)creates
        // zones on current members, it never removes them from ex-members.
        if ($removedServerIds !== []) {
            $this->nsServerService->drainGroupFromServers($id, $removedServerIds);
        }

        // A changed server set, master IP, or default TTL means existing zones
        // no longer match the group's desired state: new servers lack the
        // zones, removed servers/renamed hostnames linger in NS records, and a
        // new TTL must reach the SOA/NS rrsets. Mark the group's zones pending
        // so the async worker reconciles them.
        $serversChanged = $this->serverSetChanged($oldServerIds, $serverIds);
        $masterIpChanged = ($oldMasterIp ?? '') !== ($masterServerIp ?? '');
        $masterIpv6Changed = ($oldMasterIpv6 ?? '') !== ($masterServerIpv6 ?? '');
        $ttlChanged = $oldDefaultTtl !== $defaultTtl;
        if ($serversChanged || $masterIpChanged || $masterIpv6Changed || $ttlChanged) {
            $this->userDomainRepository->markGroupPending($id);
        }

        $this->auditLogService->logAction('ns_group.update', 'ns_group', (string) $id, [
            'name' => $name,
            'slug' => $slug,
        ]);

        return [];
    }

    /**
     * Compare two server-id sets order-independently.
     *
     * @param array<int|string> $old
     * @param array<int|string> $new
     */
    private function serverSetChanged(array $old, array $new): bool
    {
        $o = array_map('intval', $old);
        $n = array_map('intval', $new);
        sort($o);
        sort($n);

        return $o !== $n;
    }

    /**
     * Delete an NS group (after clearing its server / user-group links) and
     * audit-log it. Returns null on success, or the translation key
     * `admin.ns_group.delete_has_zones` if the group still holds zones,
     * `admin.ns_group.delete_has_moves` while zones that left it are being removed.
     */
    public function deleteGroup(int $id): ?string
    {
        $zoneCount = $this->nsGroupRepository->countZonesInGroup($id);

        if ($zoneCount > 0) {
            return 'admin.ns_group.delete_has_zones';
        }

        // Zones that moved away are still on its servers; without the group nobody
        // would know from where to remove them.
        if ($this->migrationRepository->countOpenByOldGroup($id) > 0) {
            return 'admin.ns_group.delete_has_moves';
        }

        $group = $this->nsGroupRepository->findById($id);

        $this->nsGroupServerRepository->syncGroupServers($id, []);
        $this->nsGroupUserGroupRepository->syncUserGroups($id, []);
        $this->nsGroupRepository->delete($id);

        $this->auditLogService->logAction('ns_group.delete', 'ns_group', (string) $id, [
            'name' => $group['name'] ?? null,
        ]);

        return null;
    }

    /**
     * @return array<string, string|TranslatableMessage>
     */
    private function validateGroup(string $name, string $slug, ?string $adminEmail, ?string $masterServerIp, ?string $masterServerIpv6, int $defaultTtl, ?int $excludeId = null): array
    {
        $errors = [];

        $name = trim($name);
        $slug = trim($slug);

        if ($name === '') {
            $errors['name'] = 'admin.ns_group.name_required';
        } elseif (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            $errors['name'] = new TranslatableMessage('validator.string.too_long', ['%max%' => self::MAX_NAME_LENGTH], 'validators');
        }

        if ($slug === '') {
            $errors['slug'] = 'admin.ns_group.slug_required';
        } elseif (mb_strlen($slug) > self::MAX_SLUG_LENGTH) {
            $errors['slug'] = new TranslatableMessage('validator.slug.too_long', ['%max%' => self::MAX_SLUG_LENGTH], 'validators');
        } elseif (!ValidationHelper::isValidSlug($slug)) {
            $errors['slug'] = 'admin.ns_group.slug_invalid';
        } elseif ($this->nsGroupRepository->slugExists($slug, $excludeId)) {
            $errors['slug'] = 'admin.ns_group.slug_exists';
        }

        if ($adminEmail !== null && $adminEmail !== '' && !ValidationHelper::isValidEmail($adminEmail)) {
            $errors['admin_email'] = 'admin.ns_group.admin_email_invalid';
        }

        // master_server_ip is the IPv4 fallback AXFR master; master_server_ipv6
        // its IPv6 counterpart. Keep each strict to its family.
        if ($masterServerIp !== null && $masterServerIp !== '' && !ValidationHelper::isValidIpv4($masterServerIp)) {
            $errors['master_server_ip'] = 'admin.ns_group.master_server_ip_invalid';
        }

        if ($masterServerIpv6 !== null && trim($masterServerIpv6) !== '' && !ValidationHelper::isValidIpv6(trim($masterServerIpv6))) {
            $errors['master_server_ipv6'] = 'admin.ns_group.master_server_ipv6_invalid';
        }

        if (!ValidationHelper::isValidTtl($defaultTtl)) {
            $errors['default_ttl'] = 'admin.ns_group.default_ttl_invalid';
        }

        return $errors;
    }

    /**
     * Normalize an optional IPv6 input to a trimmed string or null.
     */
    private function normalizeIpv6(?string $ipv6Address): ?string
    {
        $ipv6Address = trim((string) $ipv6Address);

        return $ipv6Address !== '' ? $ipv6Address : null;
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
