<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Data access for the `ns_group_user_groups` junction table, which restricts an
 * NS group to specific user groups. An NS group with no rows here is available
 * to all user groups.
 *
 * @see \App\Service\NsGroupService consumes these availability rules
 * @see \App\Repository\NsGroupRepository the `ns_groups` table
 */
class NsGroupUserGroupRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Find user group IDs assigned to an NS group.
     *
     * @return int[]
     */
    public function findUserGroupIdsByNsGroupId(int $nsGroupId): array
    {
        return array_map(
            'intval',
            $this->connection->fetchFirstColumn(
                'SELECT user_group_id FROM ns_group_user_groups WHERE ns_group_id = :ns_group_id',
                ['ns_group_id' => $nsGroupId]
            )
        );
    }

    /**
     * Find NS group IDs that include a specific user group.
     *
     * @return int[]
     */
    public function findNsGroupIdsByUserGroupId(int $userGroupId): array
    {
        return array_map(
            'intval',
            $this->connection->fetchFirstColumn(
                'SELECT ns_group_id FROM ns_group_user_groups WHERE user_group_id = :user_group_id',
                ['user_group_id' => $userGroupId]
            )
        );
    }

    /**
     * Sync user groups for an NS group.
     * If $userGroupIds is empty, the NS group is available to all user groups.
     *
     * @param int[] $userGroupIds
     */
    public function syncUserGroups(int $nsGroupId, array $userGroupIds): void
    {
        $this->connection->beginTransaction();

        try {
            $this->connection->delete('ns_group_user_groups', ['ns_group_id' => $nsGroupId]);

            foreach ($userGroupIds as $userGroupId) {
                $this->connection->insert('ns_group_user_groups', [
                    'ns_group_id' => $nsGroupId,
                    'user_group_id' => (int) $userGroupId,
                ]);
            }

            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }
    }

    /**
     * Remove all NS group assignments for a user group.
     */
    public function removeUserGroupFromAllNsGroups(int $userGroupId): void
    {
        $this->connection->delete('ns_group_user_groups', ['user_group_id' => $userGroupId]);
    }

    /**
     * Check if an NS group is available to a specific user group.
     * Returns true if NS group has no restrictions (available to all) or if user group is explicitly assigned.
     */
    public function isNsGroupAvailableToUserGroup(int $nsGroupId, int $userGroupId): bool
    {
        // Check if NS group has any restrictions
        $restrictionCount = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ns_group_user_groups WHERE ns_group_id = :ns_group_id',
            ['ns_group_id' => $nsGroupId]
        );

        // No restrictions = available to all
        if ($restrictionCount === 0) {
            return true;
        }

        // Check if user group is in the allowed list
        $isAllowed = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ns_group_user_groups
             WHERE ns_group_id = :ns_group_id AND user_group_id = :user_group_id',
            ['ns_group_id' => $nsGroupId, 'user_group_id' => $userGroupId]
        );

        return $isAllowed > 0;
    }
}
