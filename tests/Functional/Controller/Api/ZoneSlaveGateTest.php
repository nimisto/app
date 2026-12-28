<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Api;

use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `POST /api/v1/zones` with `type=slave` – the surface the CLI, the Terraform
 * provider and the OctoDNS provider all sit on. Two rules that were missing here
 * while the panel enforced both: secondary DNS is an optional feature, and a slave
 * zone's master IP must be a public address (it becomes an AXFR target for
 * our nameservers).
 *
 * @see \App\Service\ZoneService::createSlaveZone() the choke point that enforces the feature
 * @see \App\Validator\ValidationHelper::isPublicIpAddress() the shared rule
 */
class ZoneSlaveGateTest extends FunctionalTestCase
{
    private const PUBLIC_MASTER_IP = '203.0.113.10';

    private string $apiKey;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $user = $this->createTestUser('func-api-slave-gate@test.local');
        $this->userId = $user->getId();
        $this->apiKey = $this->createApiKey($this->userId);
        // The group ZoneService puts a zone in when none is requested.
        $this->nsGroupId();
    }

    public function testSlaveCreateIsRefusedWithoutTheFeature(): void
    {
        $this->givenGroupLimits($this->userId, ['api_access']);

        $this->apiRequest('POST', '/api/v1/zones', $this->apiKey, [
            'name' => $this->zoneName('nogate'),
            'type' => 'slave',
            'master_ip' => self::PUBLIC_MASTER_IP,
        ]);

        $this->assertResponseStatusCodeSame(403);
        $body = $this->getJsonResponse();
        $this->assertSame('forbidden', $body['error']['code']);
        $this->assertSame('Secondary (slave) DNS is not enabled for this account.', $body['error']['message']);
        $this->assertSame(0, $this->zoneCount(), 'No zone row may be written when the gate refuses the request.');
    }

    public function testMasterCreateStaysOpenWithoutTheSlaveFeature(): void
    {
        // Only secondary DNS is gated; ordinary zones are the group's quota, not a
        // capability, so a refusal here would be a regression.
        $this->givenGroupLimits($this->userId, ['api_access']);

        $this->apiRequest('POST', '/api/v1/zones', $this->apiKey, [
            'name' => $this->zoneName('master'),
        ]);

        $this->assertResponseStatusCodeSame(201);
        $this->deleteCreatedZone();
    }

    #[DataProvider('privateMasterIps')]
    public function testPrivateMasterIpIsRefusedEvenWithTheFeature(string $masterIp): void
    {
        $this->givenGroupLimits($this->userId, ['api_access', 'slave_zones']);

        $this->apiRequest('POST', '/api/v1/zones', $this->apiKey, [
            'name' => $this->zoneName('privateip'),
            'type' => 'slave',
            'master_ip' => $masterIp,
        ]);

        $this->assertResponseStatusCodeSame(400);
        $body = $this->getJsonResponse();
        $this->assertSame('validation_error', $body['error']['code']);
        $this->assertArrayHasKey('master_ip', $body['error']['details']);
        $this->assertSame(0, $this->zoneCount(), 'A rejected master IP must not leave a zone row behind.');
    }

    /** @return iterable<string, array{string}> */
    public static function privateMasterIps(): iterable
    {
        yield 'RFC 1918' => ['10.0.0.1'];
        yield 'loopback' => ['127.0.0.1'];
        yield 'link-local metadata' => ['169.254.1.1'];
        yield 'IPv6 loopback' => ['::1'];
    }

    public function testSlaveCreateIsAcceptedWithTheFeatureAndAPublicMasterIp(): void
    {
        $this->givenGroupLimits($this->userId, ['api_access', 'slave_zones']);

        $this->apiRequest('POST', '/api/v1/zones', $this->apiKey, [
            'name' => $this->zoneName('ok'),
            'type' => 'slave',
            'master_ip' => self::PUBLIC_MASTER_IP,
        ]);

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('slave', $this->getJsonResponse()['data']['type']);
        $this->deleteCreatedZone();
    }

    /** A per-process zone name so parallel test processes cannot collide on it. */
    private function zoneName(string $suffix): string
    {
        return 'slavegate-' . self::testToken() . '-' . $suffix . '.test';
    }

    private function zoneCount(): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM user_domains WHERE user_id = ?', [$this->userId]);
    }

    /**
     * Remove the zone the last successful create returned, so the test does not
     * leave it behind in PowerDNS (the DB row is cleaned up by the base class,
     * the backend zone is not).
     */
    private function deleteCreatedZone(): void
    {
        $id = $this->getJsonResponse()['data']['id'] ?? null;

        if (is_string($id)) {
            $this->apiRequest('DELETE', '/api/v1/zones/' . $id, $this->apiKey);
        }
    }
}
