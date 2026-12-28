<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Data access for the `ns_group_servers` junction table (which NS servers belong
 * to which NS group, master vs slave). Resolves a group to its member servers
 * (and vice versa) and keeps the membership in sync.
 *
 * @see \App\Service\NsGroupService / NsServerService the service callers
 * @see \App\Repository\NsServerRepository the joined `ns_servers` table
 * @see \App\Repository\NsGroupRepository the joined `ns_groups` table
 */
class NsGroupServerRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * All servers in a group, in the group's published NS order (`sort_order`,
     * then hostname). The order is contractual, not cosmetic: ZoneService writes
     * the first entry into the zone's SOA MNAME and emits the NS rrset in this
     * sequence. Each is an `ns_servers` row – see NsServerRepository::findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findServersByGroupId(int $groupId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT s.* FROM ns_servers s
             INNER JOIN ns_group_servers gs ON gs.ns_server_id = s.id
             WHERE gs.ns_group_id = :group_id
             ORDER BY s.sort_order ASC, s.hostname ASC',
            ['group_id' => $groupId]
        );
    }

    /**
     * Slave servers (is_master = 0) in a group, in the group's NS order
     * (`sort_order`, then hostname). Each is an `ns_servers` row – see
     * NsServerRepository::findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findSlaveServersByGroupId(int $groupId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT s.* FROM ns_servers s
             INNER JOIN ns_group_servers gs ON gs.ns_server_id = s.id
             WHERE gs.ns_group_id = :group_id AND s.is_master = 0
             ORDER BY s.sort_order ASC, s.hostname ASC',
            ['group_id' => $groupId]
        );
    }

    /**
     * The group's master server (is_master = 1), or null. An `ns_servers` row –
     * see NsServerRepository::findById().
     *
     * @return array<string, mixed>|null
     */
    public function findMasterServerByGroupId(int $groupId): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT s.* FROM ns_servers s
             INNER JOIN ns_group_servers gs ON gs.ns_server_id = s.id
             WHERE gs.ns_group_id = :group_id AND s.is_master = 1
             LIMIT 1',
            ['group_id' => $groupId]
        ) ?: null;
    }

    /**
     * The ids of a group's member servers.
     *
     * @return list<int>
     */
    public function findServerIdsByGroupId(int $groupId): array
    {
        return array_map(
            'intval',
            $this->connection->fetchFirstColumn(
                'SELECT ns_server_id FROM ns_group_servers WHERE ns_group_id = :group_id',
                ['group_id' => $groupId]
            )
        );
    }

    /**
     * The groups a server belongs to (ordered by name). Each is an `ns_groups`
     * row – see NsGroupRepository::findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findGroupsByServerId(int $serverId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT g.* FROM ns_groups g
             INNER JOIN ns_group_servers gs ON gs.ns_group_id = g.id
             WHERE gs.ns_server_id = :server_id
             ORDER BY g.name ASC',
            ['server_id' => $serverId]
        );
    }

    /**
     * Replace a group's server membership with exactly $serverIds, in one
     * transaction (delete-all then insert).
     *
     * @param list<int|string> $serverIds
     */
    public function syncGroupServers(int $groupId, array $serverIds): void
    {
        $this->connection->beginTransaction();

        try {
            $this->connection->delete('ns_group_servers', ['ns_group_id' => $groupId]);

            foreach ($serverIds as $serverId) {
                $this->connection->insert('ns_group_servers', [
                    'ns_group_id' => $groupId,
                    'ns_server_id' => (int) $serverId,
                ]);
            }

            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }
    }

    /**
     * Detach a server from every group (used before deleting the server).
     */
    public function removeServerFromAllGroups(int $serverId): void
    {
        $this->connection->delete('ns_group_servers', ['ns_server_id' => $serverId]);
    }

    /**
     * Distinct active servers across the active NS groups available to a user
     * group (null = all active groups), in NS order (`sort_order`, then
     * hostname) so the alias screen lists them exactly as the zones publish
     * them. Narrowed projection, not a full row – `sort_order` is selected
     * because DISTINCT requires every ORDER BY column in the projection.
     *
     * @return array<array{id: int, hostname: string, name: string, sort_order: int}>
     */
    public function findServersForUserGroup(?int $userGroupId): array
    {
        if ($userGroupId === null) {
            return $this->connection->fetchAllAssociative(
                'SELECT DISTINCT s.id, s.hostname, s.name, s.sort_order
                 FROM ns_servers s
                 INNER JOIN ns_group_servers gs ON gs.ns_server_id = s.id
                 INNER JOIN ns_groups g ON g.id = gs.ns_group_id
                 WHERE g.is_active = 1 AND s.is_active = 1
                 ORDER BY s.sort_order ASC, s.hostname ASC'
            );
        }

        return $this->connection->fetchAllAssociative(
            'SELECT DISTINCT s.id, s.hostname, s.name, s.sort_order
             FROM ns_servers s
             INNER JOIN ns_group_servers gs ON gs.ns_server_id = s.id
             INNER JOIN ns_groups g ON g.id = gs.ns_group_id
             WHERE g.is_active = 1 AND s.is_active = 1
             AND (
                 NOT EXISTS (SELECT 1 FROM ns_group_user_groups ngug WHERE ngug.ns_group_id = g.id)
                 OR EXISTS (SELECT 1 FROM ns_group_user_groups ngug WHERE ngug.ns_group_id = g.id AND ngug.user_group_id = :user_group_id)
             )
             ORDER BY s.sort_order ASC, s.hostname ASC',
            ['user_group_id' => $userGroupId]
        );
    }

    /**
     * Count the groups a server belongs to.
     */
    public function countGroupsForServer(int $serverId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ns_group_servers WHERE ns_server_id = :server_id',
            ['server_id' => $serverId]
        );
    }
}
