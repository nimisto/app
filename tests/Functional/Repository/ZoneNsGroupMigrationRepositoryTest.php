<?php

declare(strict_types=1);

namespace App\Tests\Functional\Repository;

use App\Repository\ZoneNsGroupMigrationRepository;
use App\Tests\Functional\FunctionalTestCase;

/**
 * The deferred NS-group drain is only unit-testable at the service and command
 * level, because the dev stack has one NS group and one PowerDNS. What those
 * unit tests cannot cover is the part that decides *when* a drain fires: the
 * `drain_after <= :now AND drained_at IS NULL` predicate lives in SQL, and a
 * mocked repository would answer whatever it is told. These run against the real
 * database.
 */
class ZoneNsGroupMigrationRepositoryTest extends FunctionalTestCase
{
    private ZoneNsGroupMigrationRepository $repository;
    private int $zoneId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = static::getContainer()->get(ZoneNsGroupMigrationRepository::class);

        $user = $this->createTestUser('func-zng-migration@test.local');
        $this->db->executeStatement(
            'INSERT INTO user_domains (user_id, domain_name, ns_group_id, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, NOW(), NOW())',
            [$user->getId(), 'zng-' . self::testToken() . '.test', $this->nsGroupId(), 'active']
        );
        $this->zoneId = (int) $this->db->lastInsertId();
    }

    public function testFindDueIgnoresAMigrationWhoseGraceHasNotElapsed(): void
    {
        $this->repository->open($this->zoneId, 3, 5, '2026-08-10 00:00:00');

        $this->assertSame([], $this->idsDueAt('2026-08-09 23:59:59'));
        $this->assertSame(
            [$this->zoneId],
            array_map(
                static fn (array $row): int => $row['user_domain_id'],
                $this->dueAt('2026-08-10 00:00:00')
            ),
        );
    }

    public function testFindDueCarriesTheZoneNameAndBothGroups(): void
    {
        $id = $this->repository->open($this->zoneId, 3, 5, '2026-08-10 00:00:00');

        $due = $this->dueAt('2026-08-11 00:00:00');
        $row = $this->rowWithId($due, $id);

        $this->assertNotNull($row);
        $this->assertSame(3, $row['old_ns_group_id']);
        $this->assertSame(5, $row['new_ns_group_id']);
        $this->assertSame('zng-' . self::testToken() . '.test', $row['domain_name']);
    }

    public function testADrainedMigrationIsNeverDueAgain(): void
    {
        $id = $this->repository->open($this->zoneId, 3, 5, '2026-08-10 00:00:00');

        $this->repository->markDrained($id, '2026-08-11 03:00:00');

        $this->assertNotContains($id, $this->idsDueAt('2026-08-12 00:00:00'));
        $this->assertSame([], $this->repository->findOpenGroupIdsByZone($this->zoneId));
    }

    public function testMovingBackCancelsOnlyThatGroupsOpenDrain(): void
    {
        // An A -> B -> C chain leaves two open rows, and moving back to B must
        // cancel B's alone.
        $this->repository->open($this->zoneId, 3, 5, '2026-08-10 00:00:00');
        $this->repository->open($this->zoneId, 5, 7, '2026-08-11 00:00:00');

        $this->assertSame([3, 5], $this->repository->findOpenGroupIdsByZone($this->zoneId));

        $this->assertSame(1, $this->repository->deleteOpen($this->zoneId, 5));
        $this->assertSame([3], $this->repository->findOpenGroupIdsByZone($this->zoneId));
    }

    /**
     * @return list<array{id: int, user_domain_id: int, domain_name: string, old_ns_group_id: int, new_ns_group_id: int}>
     */
    private function dueAt(string $now): array
    {
        // Other test processes may have rows in the same test database, so
        // restrict the assertion to this test's own zone.
        return array_values(array_filter(
            $this->repository->findDue($now),
            fn (array $row): bool => $row['user_domain_id'] === $this->zoneId
        ));
    }

    /**
     * @return list<int>
     */
    private function idsDueAt(string $now): array
    {
        return array_map(static fn (array $row): int => $row['id'], $this->dueAt($now));
    }

    /**
     * @param list<array{id: int, user_domain_id: int, domain_name: string, old_ns_group_id: int, new_ns_group_id: int}> $rows
     *
     * @return array{id: int, user_domain_id: int, domain_name: string, old_ns_group_id: int, new_ns_group_id: int}|null
     */
    private function rowWithId(array $rows, int $id): ?array
    {
        foreach ($rows as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }

        return null;
    }

    protected function tearDown(): void
    {
        // The FK cascades the tracking rows away with the zone; the zone rows
        // themselves go with this process's users.
        $this->deleteTestRows('user_domains');

        parent::tearDown();
    }
}
