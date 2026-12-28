<?php

declare(strict_types=1);

namespace App\Tests\Functional\Service;

use App\Entity\User;
use App\Service\NsAliasService;
use App\Service\PowerDnsClient;
use App\Service\ZoneService;
use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * White-label nameservers (`ns_aliases`) are the one feature that is consumed
 * at **zone sync** time, so removing it used to rewrite a customer's already
 * published apex NS rrset and SOA contact back to our hostnames at the next
 * unrelated re-sync – while their registrar delegation still pointed at their own
 * nameservers. An existing configuration is therefore grandfathered: it keeps
 * serving until it is deliberately changed, and only new configuration is gated
 * (at `Settings\NsAliasController`, which still requires the flag).
 *
 * @see \App\Service\NsAliasService::shouldApplyAliases()
 */
class NsAliasGrandfatheringTest extends FunctionalTestCase
{
    private const ALIAS_HOSTNAME = 'ns1.customer-brand.example';

    private NsAliasService $nsAliasService;
    private ZoneService $zoneService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->nsAliasService = static::getContainer()->get(NsAliasService::class);
        $this->zoneService = static::getContainer()->get(ZoneService::class);
        // The group ZoneService puts a zone in when none is requested.
        $this->nsGroupId();
    }

    public function testAliasesApplyWhenTheGroupGrantsTheFeature(): void
    {
        $user = $this->createTestUser('nsalias-granted@test.local');

        $this->assertTrue($this->nsAliasService->shouldApplyAliases($user->getId(), true));
    }

    public function testExistingAliasRowsKeepApplyingWithoutTheFeature(): void
    {
        $user = $this->createTestUser('nsalias-kept@test.local');
        $this->givenAliasRow($user->getId());

        $this->assertTrue($this->nsAliasService->hasWhiteLabelConfiguration($user->getId()));
        $this->assertTrue($this->nsAliasService->shouldApplyAliases($user->getId(), false));
    }

    public function testACustomSoaContactAloneAlsoCountsAsConfiguration(): void
    {
        // The SOA RNAME reverts on the same code path as the NS rrset, so it has to
        // be grandfathered by the same rule.
        $user = $this->createTestUser('nsalias-soa@test.local');
        $this->nsAliasService->setSoaAdminEmail($user->getId(), 'dns@customer-brand.example');

        $this->assertTrue($this->nsAliasService->shouldApplyAliases($user->getId(), false));
    }

    public function testNothingIsAppliedWithoutTheFeatureAndWithoutConfiguration(): void
    {
        $user = $this->createTestUser('nsalias-none@test.local');

        $this->assertFalse($this->nsAliasService->hasWhiteLabelConfiguration($user->getId()));
        $this->assertFalse($this->nsAliasService->shouldApplyAliases($user->getId(), false));
    }

    #[Group('powerdns')]
    public function testZoneSyncKeepsTheCustomerHostnamesAfterTheFeatureIsRemoved(): void
    {
        // The end-to-end case: the group no longer grants ns_aliases, the zone is
        // re-synced, and the apex NS rrset must still be the customer's hostname.
        $user = $this->createTestUser('nsalias-sync@test.local');
        $this->givenAliasRow($user->getId());
        $this->givenGroupLimits($user->getId(), []);

        $zoneName = 'nsalias-' . self::testToken() . '.test';
        $zoneId = $this->zoneService->create($user, $zoneName, null);

        $nsRecords = $this->apexNsRecords($zoneName);
        $this->assertSame([self::ALIAS_HOSTNAME . '.'], $nsRecords);

        // ...and the fact that it took grandfathering to get there is recorded,
        // so the situation is visible instead of silent.
        $this->assertGreaterThan(
            0,
            (int) $this->db->fetchOne(
                "SELECT COUNT(*) FROM audit_log WHERE action = 'zone.ns_aliases_grandfathered' AND entity_id = ?",
                [(string) $zoneId],
            ),
        );

        $this->zoneService->delete($zoneId);
    }

    #[Group('powerdns')]
    public function testGroupHostnamesAreUsedWhenThereIsNoConfigurationAtAll(): void
    {
        // The control case for the test above: no alias rows means the NS group's
        // own hostname, so the grandfathering rule cannot be masking a bug.
        $user = $this->createTestUser('nsalias-default@test.local');
        $this->givenGroupLimits($user->getId(), []);

        $zoneName = 'nsdefault-' . self::testToken() . '.test';
        $zoneId = $this->zoneService->create($user, $zoneName, null);

        $this->assertNotSame([self::ALIAS_HOSTNAME . '.'], $this->apexNsRecords($zoneName));

        $this->zoneService->delete($zoneId);
    }

    /** Give the user a white-label hostname on the NS server of the default group. */
    private function givenAliasRow(int $userId): void
    {
        $this->db->executeStatement(
            'INSERT INTO user_ns_aliases (user_id, ns_server_id, alias_hostname, created_at, updated_at)
             VALUES (?, ?, ?, NOW(), NOW())',
            [$userId, $this->nsServerId(), self::ALIAS_HOSTNAME]
        );
    }

    /**
     * The zone's apex NS record contents as PowerDNS actually holds them.
     *
     * @return list<string>
     */
    private function apexNsRecords(string $zoneName): array
    {
        $pdnsName = $zoneName . '.';
        $zone = static::getContainer()->get(PowerDnsClient::class)->getZone($pdnsName);

        foreach ($zone['rrsets'] ?? [] as $rrset) {
            if (($rrset['type'] ?? '') === 'NS' && ($rrset['name'] ?? '') === $pdnsName) {
                return array_values(array_map(
                    static fn(array $r): string => (string) $r['content'],
                    $rrset['records'] ?? [],
                ));
            }
        }

        return [];
    }

    protected function tearDown(): void
    {
        $this->deleteTestRows('user_ns_aliases');

        parent::tearDown();
    }
}
