<?php

declare(strict_types=1);

namespace App\Tests\Functional\Repository;

use App\Repository\AnalyticsRepository;
use App\Tests\Functional\FunctionalTestCase;

/**
 * The dashboard numbers against the real database: a deleted account keeps its row and must not be counted anywhere.
 */
class AnalyticsRepositoryTest extends FunctionalTestCase
{
    public function testADeletedAccountLeavesEveryNumber(): void
    {
        $repository = static::getContainer()->get(AnalyticsRepository::class);
        $user = $this->createTestUser('analytics@test.local');
        $before = $repository->getTotals();
        $growthBefore = array_sum(array_column($repository->getUserGrowthByMonth(), 'count'));
        self::assertContains($user->getId(), array_map(intval(...), array_column($repository->getRecentSignups(1000), 'id')));

        $this->db->update('users', ['status' => 'deleted'], ['id' => $user->getId()]);

        $after = $repository->getTotals();
        self::assertSame($before['total_users'] - 1, $after['total_users']);
        self::assertSame($before['new_users_this_month'] - 1, $after['new_users_this_month']);
        self::assertSame($growthBefore - 1, array_sum(array_column($repository->getUserGrowthByMonth(), 'count')));
        self::assertNotContains($user->getId(), array_map(intval(...), array_column($repository->getRecentSignups(1000), 'id')));
    }

    public function testZonesAreCountedByStatusAndMonth(): void
    {
        $repository = static::getContainer()->get(AnalyticsRepository::class);
        $userId = $this->createTestUser('analytics-zones@test.local')->getId();
        $before = $repository->getTotals();

        $lastMonth = new \DateTimeImmutable((string) $this->db->fetchOne("SELECT DATE_FORMAT(DATE_SUB(NOW(), INTERVAL 1 MONTH), '%Y-%m-01')"));
        foreach ([['active', null], ['suspended', null], ['pending_delete', null], ['active', $lastMonth]] as $i => [$status, $created]) {
            $this->db->insert('user_domains', [
                'user_id' => $userId,
                'domain_name' => "analytics-zone-{$i}.test",
                'ns_group_id' => $this->nsGroupId(),
                'status' => $status,
            ] + ($created !== null ? ['created_at' => $created->format('Y-m-d H:i:s')] : []));
        }

        $after = $repository->getTotals();
        self::assertSame($before['total_zones'] + 3, $after['total_zones']);
        self::assertSame($before['active_zones'] + 2, $after['active_zones']);
        self::assertSame($before['new_zones_this_month'] + 2, $after['new_zones_this_month']);
        self::assertSame($before['new_zones_last_month'] + 1, $after['new_zones_last_month']);
    }
}
