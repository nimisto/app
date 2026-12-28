<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Tests\Functional\FunctionalTestCase;

/**
 * What an API key may not do beyond its scopes: act for the administrator who made it,
 * outlive itself through another key, or revoke a stronger one.
 */
final class ApiKeyBoundaryTest extends FunctionalTestCase
{
    protected function tearDown(): void
    {
        $this->cleanupTestUsers();
        parent::tearDown();
    }

    public function testAnAdministratorsKeyWithoutTheAdminScopeSeesOnlyOwnZones(): void
    {
        $owner = $this->createTestUser('func-zone-owner@test.local');
        $admin = $this->createTestUser('func-key-admin@test.local', role: 'admin');
        $name = 'scope-' . self::testToken() . '.example';
        $this->db->insert('user_domains', [
            'user_id' => $owner->getId(),
            'domain_name' => $name,
            'ns_group_id' => $this->nsGroupId(),
            'status' => 'active',
        ]);

        $names = function (array $scopes) use ($admin, $name): array {
            $this->apiRequest('GET', '/api/v1/zones?search=' . $name, $this->createApiKey($admin->getId(), $scopes));

            return array_column($this->getJsonResponse()['data'], 'name');
        };

        self::assertSame([], $names(['zones.read']));
        self::assertSame([$name], $names(['zones.read', 'admin']));
    }

    public function testAKeyCannotCreateOneThatOutlivesIt(): void
    {
        $user = $this->createTestUser('func-key-expiry@test.local');
        $key = $this->createApiKey($user->getId(), ['zones.read']);
        $end = (new \DateTimeImmutable('+5 days', new \DateTimeZone('UTC')))->format('Y-m-d');
        $this->db->update('api_keys', ['expires_at' => $end . ' 23:59:59'], ['user_id' => $user->getId()]);

        $this->apiRequest('POST', '/api/v1/account/api-keys', $key, ['name' => 'later', 'permissions' => ['zones.read'], 'expires_at' => '2099-01-01']);
        self::assertResponseStatusCodeSame(403);

        $this->apiRequest('POST', '/api/v1/account/api-keys', $key, ['name' => 'default', 'permissions' => ['zones.read']]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($end, $this->getJsonResponse()['data']['expires_at']);
    }

    public function testAKeyCannotRevokeAStrongerOne(): void
    {
        $user = $this->createTestUser('func-key-revoke@test.local');
        $this->createApiKey($user->getId(), ['zones.read', 'zones.write']);
        $weak = $this->createApiKey($user->getId(), ['zones.read']);

        $this->apiRequest('GET', '/api/v1/account/api-keys', $weak);
        $status = [];
        foreach ($this->getJsonResponse()['data'] as $key) {
            $this->apiRequest('DELETE', '/api/v1/account/api-keys/' . $key['id'], $weak);
            $status[count($key['permissions'])] ??= $this->client->getResponse()->getStatusCode();
        }

        self::assertSame(403, $status[2]);
    }

    public function testTheAdminApiNeverReturnsANameserverKey(): void
    {
        $admin = $this->createTestUser('func-ns-admin@test.local', role: 'admin');
        $key = $this->createApiKey($admin->getId(), ['admin']);
        $this->nsServerId();

        $this->apiRequest('GET', '/api/v1/admin/ns-servers', $key);
        $this->apiRequest('GET', '/api/v1/admin/ns-servers/' . $this->getJsonResponse()['data'][0]['id'], $key);

        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('api_key', $this->getJsonResponse()['data']);
    }
}
