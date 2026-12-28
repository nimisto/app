<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Read-only aggregate queries for the operator dashboard: the user-growth
 * series, headline totals, recent sign-ups and the counters that need an
 * administrator's attention. No single owned table, so the return shapes are the
 * contract here.
 *
 * @see \App\Controller\Dashboard\DashboardController the dashboard consumer
 */
class AnalyticsRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getUserGrowthByMonth(int $months = 12): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT DATE_FORMAT(created_at, \'%Y-%m\') AS month, COUNT(*) AS count
             FROM users
             WHERE status != \'deleted\' AND created_at >= DATE_SUB(NOW(), INTERVAL :months MONTH)
             GROUP BY month
             ORDER BY month ASC',
            ['months' => $months],
            ['months' => ParameterType::INTEGER]
        );
    }

    /**
     * Users and zones: how many there are, and how many this and the last calendar month added.
     * A deleted account and a zone that waits for its deletion count nowhere.
     *
     * @return array{
     *     total_users: int,
     *     active_users: int,
     *     suspended_users: int,
     *     total_zones: int,
     *     active_zones: int,
     *     new_users_this_month: int,
     *     new_users_last_month: int,
     *     new_zones_this_month: int,
     *     new_zones_last_month: int
     * }
     */
    public function getTotals(): array
    {
        $users = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM users WHERE status != \'deleted\'');
        $activeUsers = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM users WHERE status = \'active\'');
        $zones = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM user_domains WHERE status != \'pending_delete\'');
        $activeZones = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM user_domains WHERE status = \'active\'');

        // New users this month vs last month
        $newUsersThisMonth = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM users WHERE status != \'deleted\' AND created_at >= DATE_FORMAT(NOW(), \'%Y-%m-01\')'
        );
        $newUsersLastMonth = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM users WHERE status != \'deleted\' AND created_at >= DATE_FORMAT(DATE_SUB(NOW(), INTERVAL 1 MONTH), \'%Y-%m-01\')
             AND created_at < DATE_FORMAT(NOW(), \'%Y-%m-01\')'
        );

        // New zones this month vs last month
        $newZonesThisMonth = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM user_domains WHERE status != \'pending_delete\' AND created_at >= DATE_FORMAT(NOW(), \'%Y-%m-01\')'
        );
        $newZonesLastMonth = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM user_domains WHERE status != \'pending_delete\' AND created_at >= DATE_FORMAT(DATE_SUB(NOW(), INTERVAL 1 MONTH), \'%Y-%m-01\')
             AND created_at < DATE_FORMAT(NOW(), \'%Y-%m-01\')'
        );

        // Suspended users
        $suspendedUsers = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM users WHERE status = \'suspended\'');

        return [
            'total_users' => $users,
            'active_users' => $activeUsers,
            'suspended_users' => $suspendedUsers,
            'total_zones' => $zones,
            'active_zones' => $activeZones,
            'new_users_this_month' => $newUsersThisMonth,
            'new_users_last_month' => $newUsersLastMonth,
            'new_zones_this_month' => $newZonesThisMonth,
            'new_zones_last_month' => $newZonesLastMonth,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecentSignups(int $limit = 10): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT u.id, u.uuid, u.name, u.email, u.status, u.created_at
             FROM users u
             WHERE u.status != \'deleted\'
             ORDER BY u.created_at DESC LIMIT :limit',
            ['limit' => $limit],
            ['limit' => ParameterType::INTEGER]
        );
    }

    /**
     * Get action items requiring admin attention.
     *
     * @return array{
     *     suspended_users: int
     * }
     */
    public function getActionItems(): array
    {
        $suspendedUsers = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM users WHERE status = \'suspended\''
        );

        return [
            'suspended_users' => $suspendedUsers,
        ];
    }
}
