<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Dns;

use App\Tests\Functional\FunctionalTestCase;

class DnssecControllerTest extends FunctionalTestCase
{
    public function testDnssecPageRequiresLogin(): void
    {
        $this->client->request('GET', '/zones/1/dnssec');

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertStringContainsString('/login', $this->client->getRequest()->getUri());
    }

    public function testDnssecPageNonExistentZoneReturns404(): void
    {
        $this->loginAsNewUser('func-dnssec-404@test.local');

        $this->client->request('GET', '/zones/999999/dnssec');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testDnssecEnableRequiresAuth(): void
    {
        $this->client->request('POST', '/zones/1/dnssec/enable');

        $this->assertResponseRedirects();
    }

    public function testDnssecOtherUserZoneReturns404(): void
    {
        $userA = $this->loginAsNewUser('func-dnssec-a@test.local');
        $userB = $this->createTestUser('func-dnssec-b@test.local');

        $this->db->executeStatement(
            'INSERT INTO user_domains (user_id, domain_name, ns_group_id, status, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
            [$userB->getId(), 'func-dnssec-other.test', $this->nsGroupId(), 'active']
        );
        $otherZoneId = (int) $this->db->lastInsertId();

        $this->client->request('GET', '/zones/' . $otherZoneId . '/dnssec');

        $this->assertResponseStatusCodeSame(404);
    }

    // --- API DNSSEC ---

    public function testApiDnssecStatusRequiresAuth(): void
    {
        $this->client->request('GET', '/api/v1/zones/1/dnssec', [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $this->assertResponseStatusCodeSame(401);
    }

    public function testApiDnssecStatusNonExistentZone(): void
    {
        $user = $this->createTestUser('func-dnssec-api@test.local');
        $apiKey = $this->createApiKey($user->getId(), ['zones.read']);

        $this->apiRequest('GET', '/api/v1/zones/999999/dnssec', $apiKey);

        $this->assertResponseStatusCodeSame(404);
    }

    public function testApiDnssecEnableRequiresWritePermission(): void
    {
        $user = $this->createTestUser('func-dnssec-perm@test.local');
        $readOnlyKey = $this->createApiKey($user->getId(), ['zones.read']);

        $this->apiRequest('POST', '/api/v1/zones/1/dnssec/enable', $readOnlyKey);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testApiDnssecDisableRequiresWritePermission(): void
    {
        $user = $this->createTestUser('func-dnssec-disable@test.local');
        $readOnlyKey = $this->createApiKey($user->getId(), ['zones.read']);

        $this->apiRequest('POST', '/api/v1/zones/1/dnssec/disable', $readOnlyKey);

        $this->assertResponseStatusCodeSame(403);
    }
}
