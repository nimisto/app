<?php

declare(strict_types=1);

namespace App\Tests\Functional\Service;

use App\Exception\InvalidMasterIpException;
use App\Service\ZoneService;
use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The choke point of the address rule: a secondary zone's master IP becomes an AXFR target
 * for our nameservers, so a private, loopback, link-local or otherwise reserved
 * address is refused by `ZoneService::createSlaveZone()` itself, not only by each
 * entry point. The rule had already been re-opened twice by a new surface that
 * validated nothing (the v1 API, then the compat channel), which is what a
 * per-entry-point rule buys you.
 *
 * Unlike the entitlement gate, this is **not** waived for admins: it is a
 * security rule about where our nameservers connect, not an optional
 * feature.
 *
 * @see \App\Validator\ValidationHelper::isPublicIpAddress() the shared rule
 * @see \App\Validator\ValidationHelper::isPublicIpAddress()
 */
class SlaveZoneMasterIpTest extends FunctionalTestCase
{
    private ZoneService $zoneService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zoneService = static::getContainer()->get(ZoneService::class);
        // The group ZoneService puts a zone in when none is requested.
        $this->nsGroupId();
    }

    /**
     * @return list<array{0: string}>
     */
    public static function reservedMasterIpProvider(): array
    {
        return [
            ['10.0.0.1'],          // RFC 1918
            ['192.168.10.5'],      // RFC 1918
            ['127.0.0.1'],         // loopback
            ['169.254.169.254'],   // link-local metadata service
            ['::1'],               // IPv6 loopback
            ['fd00::1'],           // IPv6 unique-local
            ['not-an-ip'],
            [''],
        ];
    }

    #[DataProvider('reservedMasterIpProvider')]
    public function testAReservedMasterIpIsRefusedByTheService(string $masterIp): void
    {
        $user = $this->createTestUser('slave-masterip@test.local');
        $this->givenGroupLimits($user->getId(), ['slave_zones']);

        try {
            $this->zoneService->createSlaveZone($user, $this->zoneName('reserved'), $masterIp, null);
            $this->fail(sprintf('Expected "%s" to be refused as a slave master IP.', $masterIp));
        } catch (InvalidMasterIpException) {
            $this->assertSame(0, $this->zoneCount($user->getId()), 'The refusal must happen before any row is written.');
        }
    }

    public function testAnAdminIsNotExemptFromTheMasterIpRule(): void
    {
        // Admins bypass every feature gate; they do not bypass a rule about which
        // hosts our nameservers may be pointed at.
        $admin = $this->createTestUser('slave-masterip-admin@test.local', 'admin');
        $this->givenGroupLimits($admin->getId(), ['slave_zones']);

        $this->expectException(InvalidMasterIpException::class);
        $this->zoneService->createSlaveZone($admin, $this->zoneName('admin'), '127.0.0.1', null);
    }

    #[Group('powerdns')]
    public function testAPublicMasterIpIsAccepted(): void
    {
        $user = $this->createTestUser('slave-masterip-ok@test.local');
        $this->givenGroupLimits($user->getId(), ['slave_zones']);

        $zoneId = $this->zoneService->createSlaveZone($user, $this->zoneName('ok'), '203.0.113.20', null);

        $this->assertGreaterThan(0, $zoneId);
        $this->zoneService->delete($zoneId);
    }

    private function zoneName(string $suffix): string
    {
        return 'slavemasterip-' . self::testToken() . '-' . $suffix . '.test';
    }

    private function zoneCount(int $userId): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM user_domains WHERE user_id = ?', [$userId]);
    }
}
