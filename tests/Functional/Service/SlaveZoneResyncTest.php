<?php

declare(strict_types=1);

namespace App\Tests\Functional\Service;

use App\Entity\User;
use App\Service\PowerDnsClient;
use App\Service\ZoneService;
use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Re-syncing a secondary zone that is **still present** in PowerDNS must be a
 * no-op update, not a create. The distinction matters because the worker's queue
 * (`sync_status IN ('pending','failed')`) re-feeds anything it fails to sync: an
 * unconditional create answers 409, the row is marked failed, and app:dns:sync
 * retries the same 409 every two minutes indefinitely. The 409 also aborted the
 * method before the NS-group fan-out, so a secondary zone could never be
 * re-provisioned onto a changed group.
 *
 * Deliberately distinct from ZoneSlaveEntitlementTest, whose sync case deletes
 * the zone from PowerDNS first (the lost-backend-copy case) and therefore cannot
 * observe this at all.
 *
 * @see \App\Service\ZoneService::syncZoneToPowerDns()
 * @see \App\Repository\UserDomainRepository::findPendingSync() the queue predicate
 */
class SlaveZoneResyncTest extends FunctionalTestCase
{
    private const MASTER_IP = '203.0.113.20';
    private const OTHER_MASTER_IP = '203.0.113.30';

    private ZoneService $zoneService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zoneService = static::getContainer()->get(ZoneService::class);
        // The group ZoneService puts a zone in when none is requested.
        $this->nsGroupId();
    }

    #[Group('powerdns')]
    public function testResyncingASlaveZoneThatStillExistsLeavesTheSyncQueue(): void
    {
        $user = $this->createTestUser('slave-resync-live@test.local');
        $zoneId = $this->givenSlaveZone($user, 'live');

        // The zone stays in PowerDNS. This is the state the worker actually meets
        // whenever an operator action marks zones pending (an NS-group or NS-server
        // edit does exactly that) or a previous attempt left the row failed.
        $this->markPending($zoneId);

        $this->assertTrue($this->zoneService->syncZoneToPowerDns($zoneId));

        $row = $this->syncRow($zoneId);
        $this->assertSame('synced', $row['sync_status'], (string) $row['sync_error']);
        $this->assertNull($row['sync_error']);
        $this->assertNotContains($zoneId, $this->pendingSyncIds(), 'A synced zone must leave the worker queue.');

        // A second pass must behave identically – that is what "every two minutes"
        // means, and a create-only path fails from the first repeat onwards.
        $this->markPending($zoneId);
        $this->assertTrue($this->zoneService->syncZoneToPowerDns($zoneId));
        $this->assertSame('synced', $this->syncRow($zoneId)['sync_status']);

        $this->zoneService->delete($zoneId);
    }

    #[Group('powerdns')]
    public function testResyncAppliesAChangedMasterIpToTheExistingZone(): void
    {
        $user = $this->createTestUser('slave-resync-master@test.local');
        $zoneId = $this->givenSlaveZone($user, 'master');
        $zoneName = $this->zoneName($zoneId);

        $this->db->executeStatement(
            'UPDATE user_domains SET master_ip = ?, sync_status = ? WHERE id = ?',
            [self::OTHER_MASTER_IP, 'pending', $zoneId],
        );

        $this->assertTrue($this->zoneService->syncZoneToPowerDns($zoneId));

        $zone = static::getContainer()->get(PowerDnsClient::class)->getZone($zoneName . '.');
        $this->assertSame('Slave', (string) ($zone['kind'] ?? ''));
        $this->assertContains(self::OTHER_MASTER_IP, (array) ($zone['masters'] ?? []));

        $this->zoneService->delete($zoneId);
    }

    /** Create a real slave zone, in PowerDNS as well as in the panel database. */
    private function givenSlaveZone(User $user, string $suffix): int
    {
        $this->givenGroupLimits($user->getId(), ['slave_zones']);

        $name = 'slaveresync-' . self::testToken() . '-' . $suffix . '.test';

        return $this->zoneService->createSlaveZone($user, $name, self::MASTER_IP, null);
    }

    private function markPending(int $zoneId): void
    {
        $this->db->executeStatement('UPDATE user_domains SET sync_status = ? WHERE id = ?', ['pending', $zoneId]);
    }

    /** @return array{sync_status: string, sync_error: string|null} */
    private function syncRow(int $zoneId): array
    {
        /** @var array{sync_status: string, sync_error: string|null} $row */
        $row = $this->db->fetchAssociative('SELECT sync_status, sync_error FROM user_domains WHERE id = ?', [$zoneId]);

        return $row;
    }

    /** @return list<int> */
    private function pendingSyncIds(): array
    {
        return array_map(
            static fn(array $zone): int => (int) $zone['id'],
            $this->zoneService->getZonesPendingSync(500),
        );
    }

    private function zoneName(int $zoneId): string
    {
        return (string) $this->db->fetchOne('SELECT domain_name FROM user_domains WHERE id = ?', [$zoneId]);
    }

    /** The drain of a removed server deletes secondary zones too, so a server that joins needs them. */
    public function testAChangeOfTheGroupQueuesSecondaryZonesAsWell(): void
    {
        $user = $this->createTestUser('slave-group-pending@test.local');
        foreach (['master', 'slave'] as $type) {
            $this->db->insert('user_domains', [
                'user_id' => $user->getId(), 'domain_name' => $type . '-pending.example', 'type' => $type, 'master_ip' => $type === 'slave' ? self::MASTER_IP : null,
                'status' => 'active', 'sync_status' => 'synced', 'ns_group_id' => $this->nsGroupId(),
            ]);
        }

        static::getContainer()->get(\App\Repository\UserDomainRepository::class)->markGroupPending($this->nsGroupId());

        $this->assertSame(['pending', 'pending'], $this->db->fetchFirstColumn('SELECT sync_status FROM user_domains WHERE user_id = ?', [$user->getId()]));
    }
}
