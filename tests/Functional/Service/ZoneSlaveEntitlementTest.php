<?php

declare(strict_types=1);

namespace App\Tests\Functional\Service;

use App\Entity\User;
use App\Exception\FeatureNotAvailableException;
use App\Service\PowerDnsClient;
use App\Service\ZoneService;
use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Where the `slave_zones` entitlement bites and where it deliberately does not.
 * Creating a secondary zone needs the feature; operating one that already exists
 * does not, so retransfer, reactivation and the two-minute
 * re-provisioning sync stay open for every group. Losing a feature must never
 * strand a resource the user already owns.
 *
 * @see \App\Service\ZoneService::createSlaveZone() the gated choke point
 */
class ZoneSlaveEntitlementTest extends FunctionalTestCase
{
    private const PUBLIC_MASTER_IP = '203.0.113.20';

    private ZoneService $zoneService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zoneService = static::getContainer()->get(ZoneService::class);
        // The group ZoneService puts a zone in when none is requested.
        $this->nsGroupId();
    }

    public function testCreatingASlaveZoneIsRefusedWithoutTheFeature(): void
    {
        $user = $this->createTestUser('slave-ent-create@test.local');
        $this->givenGroupLimits($user->getId(), ['api_access']);

        $this->expectException(FeatureNotAvailableException::class);

        try {
            $this->zoneService->createSlaveZone($user, $this->zoneName('refused'), self::PUBLIC_MASTER_IP, null);
        } catch (FeatureNotAvailableException $e) {
            $this->assertSame('slave_zones', $e->getFeature());
            $this->assertSame(0, $this->zoneCount($user->getId()), 'The refusal must happen before any row is written.');

            throw $e;
        }
    }

    #[Group('powerdns')]
    public function testAdminIsExemptFromTheFeatureCheck(): void
    {
        $admin = $this->createTestUser('slave-ent-admin@test.local', 'admin');
        $this->givenGroupLimits($admin->getId(), []);

        $zoneId = $this->zoneService->createSlaveZone($admin, $this->zoneName('admin'), self::PUBLIC_MASTER_IP, null);

        $this->assertGreaterThan(0, $zoneId);
        $this->zoneService->delete($zoneId);
    }

    #[Group('powerdns')]
    public function testAnExistingSlaveZoneStillRetransfersAfterTheFeatureIsRemoved(): void
    {
        $user = $this->createTestUser('slave-ent-retransfer@test.local');
        $zoneId = $this->givenSlaveZone($user, 'retransfer');

        // The group loses the feature while the zone stays in place.
        $this->givenGroupLimits($user->getId(), []);

        $this->zoneService->retransferZone($zoneId);

        // The audit row is written at the very end of retransferZone(), so its
        // presence proves the whole call ran rather than being refused.
        $this->assertSame(
            1,
            (int) $this->db->fetchOne(
                "SELECT COUNT(*) FROM audit_log WHERE action = 'zone.retransfer' AND entity_id = ?",
                [(string) $zoneId],
            ),
        );

        $this->zoneService->delete($zoneId);
    }

    #[Group('powerdns')]
    public function testASuspendedSlaveZoneIsStillReactivatedAfterTheFeatureIsRemoved(): void
    {
        $user = $this->createTestUser('slave-ent-reactivate@test.local');
        $zoneId = $this->givenSlaveZone($user, 'reactivate');
        $this->db->executeStatement('UPDATE user_domains SET status = ? WHERE id = ?', ['suspended', $zoneId]);

        $this->givenGroupLimits($user->getId(), []);

        $reactivated = $this->zoneService->reactivateZonesForUser($user->getId());

        $this->assertSame(1, $reactivated);
        $this->assertSame(
            'active',
            $this->db->fetchOne('SELECT status FROM user_domains WHERE id = ?', [$zoneId]),
        );

        $this->zoneService->delete($zoneId);
    }

    #[Group('powerdns')]
    public function testAnExistingSlaveZoneIsStillReprovisionedAfterTheFeatureIsRemoved(): void
    {
        // What app:dns:sync does every two minutes for a zone marked pending: the
        // zone row is the customer's, the backend copy is ours to (re)create.
        $user = $this->createTestUser('slave-ent-sync@test.local');
        $zoneId = $this->givenSlaveZone($user, 'sync');
        $zoneName = (string) $this->db->fetchOne('SELECT domain_name FROM user_domains WHERE id = ?', [$zoneId]);

        // Simulate the backend having lost the zone, which is the case the worker
        // exists for, and mark the row pending as the worker's query requires.
        static::getContainer()->get(PowerDnsClient::class)->deleteZone($zoneName . '.');
        $this->db->executeStatement('UPDATE user_domains SET sync_status = ? WHERE id = ?', ['pending', $zoneId]);

        $this->givenGroupLimits($user->getId(), []);

        $this->assertTrue($this->zoneService->syncZoneToPowerDns($zoneId));
        $this->assertSame(
            'synced',
            $this->db->fetchOne('SELECT sync_status FROM user_domains WHERE id = ?', [$zoneId]),
        );

        $this->zoneService->delete($zoneId);
    }

    /** Create a real slave zone (in PowerDNS too) while the group still allows it. */
    private function givenSlaveZone(User $user, string $suffix): int
    {
        $this->givenGroupLimits($user->getId(), ['slave_zones']);

        return $this->zoneService->createSlaveZone($user, $this->zoneName($suffix), self::PUBLIC_MASTER_IP, null);
    }

    private function zoneName(string $suffix): string
    {
        return 'slaveent-' . self::testToken() . '-' . $suffix . '.test';
    }

    private function zoneCount(int $userId): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM user_domains WHERE user_id = ?', [$userId]);
    }
}
