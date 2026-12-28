<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Api;

use App\Tests\Functional\FunctionalTestCase;

class AdminControllerTest extends FunctionalTestCase
{
    public function testAdminEndpointsRequireAuthentication(): void
    {
        $this->client->request('GET', '/api/v1/admin/users', [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $this->assertResponseStatusCodeSame(401);
    }

    public function testAdminEndpointsReturn403ForRegularUser(): void
    {
        $user = $this->createTestUser('func-admin-regular@test.local', 'user');
        $apiKey = $this->createApiKey($user->getId());

        $this->apiRequest('GET', '/api/v1/admin/users', $apiKey);

        // A denied ROLE_ADMIN check must surface as a clean 403, not a default 500. The
        // firewall wraps the security AccessDeniedException into an AccessDeniedHttpException;
        // ExceptionSubscriber maps both to 403.
        $this->assertResponseStatusCodeSame(403);
        $body = $this->getJsonResponse();
        $this->assertSame('access_denied', $body['error']['code']);
    }

    public function testAdminEndpointsReturn200ForAdmin(): void
    {
        $admin = $this->createTestUser('func-admin-admin@test.local', 'admin');
        // The key must carry the admin scope to exercise the admin API.
        $apiKey = $this->createApiKey($admin->getId(), ['admin', 'zones.read']);

        $this->apiRequest('GET', '/api/v1/admin/users', $apiKey);

        $this->assertResponseIsSuccessful();
        $body = $this->getJsonResponse();
        $this->assertSame('success', $body['status']);
    }

    public function testAdminKeyWithoutAdminScopeIsForbidden(): void
    {
        $admin = $this->createTestUser('func-admin-noscope@test.local', 'admin');
        // An admin user's key that lacks the admin scope must not carry ROLE_ADMIN.
        $apiKey = $this->createApiKey($admin->getId(), ['zones.read']);

        $this->apiRequest('GET', '/api/v1/admin/users', $apiKey);

        $this->assertResponseStatusCodeSame(403);
        $body = $this->getJsonResponse();
        $this->assertSame('access_denied', $body['error']['code']);
    }

    public function testAdminNsGroupListReturnsOpaqueIds(): void
    {
        $admin = $this->createTestUser('func-admin-nsg-list@test.local', 'admin');
        $apiKey = $this->createApiKey($admin->getId(), ['admin']);
        $slug = (string) $this->db->fetchOne('SELECT slug FROM ns_groups WHERE id = ?', [$this->nsGroupId()]);

        // Exercises the formatter over every column it reads. With failOnWarning=true this
        // also guards against referencing a non-existent column (e.g. the removed is_default).
        $this->apiRequest('GET', '/api/v1/admin/ns-groups', $apiKey);

        $this->assertResponseIsSuccessful();
        $body = $this->getJsonResponse();
        $this->assertSame('success', $body['status']);
        $groups = array_values(array_filter($body['data'], static fn (array $g): bool => $g['slug'] === $slug));
        $this->assertCount(1, $groups);
        $this->assertSame($slug, $groups[0]['id'], 'NS group id must be its slug.');
        $this->assertArrayNotHasKey('is_default', $groups[0], 'ns_groups has no is_default column.');
    }

    public function testAdminNsGroupShowBySlugReturnsOpaqueIds(): void
    {
        $admin = $this->createTestUser('func-admin-nsg-show@test.local', 'admin');
        $apiKey = $this->createApiKey($admin->getId(), ['admin']);

        $slug = (string) $this->db->fetchOne('SELECT slug FROM ns_groups WHERE id = ?', [$this->nsGroupId()]);

        $this->apiRequest('GET', '/api/v1/admin/ns-groups/' . $slug, $apiKey);

        $this->assertResponseIsSuccessful();
        $body = $this->getJsonResponse();
        $this->assertSame($slug, $body['data']['id']);
        $this->assertArrayNotHasKey('is_default', $body['data']);
    }

    public function testADeletedAccountCannotComeBackThroughASuspension(): void
    {
        $admin = $this->createTestUser('func-admin-susp@test.local', 'admin');
        $deleted = $this->createTestUser('func-admin-susp-deleted@test.local', status: 'deleted');
        $apiKey = $this->createApiKey($admin->getId(), ['admin']);

        $this->apiRequest('POST', '/api/v1/admin/users/' . $deleted->getUuid() . '/suspend', $apiKey);

        $this->assertResponseStatusCodeSame(400);
        $this->assertSame('This user has already been deleted.', $this->getJsonResponse()['error']['message']);
        $this->assertSame('deleted', $this->db->fetchOne('SELECT status FROM users WHERE id = ?', [$deleted->getId()]));
    }

    public function testRefusalsForNameserverGroupsAreEnglishSentences(): void
    {
        $admin = $this->createTestUser('func-admin-nsg-msg@test.local', 'admin');
        $apiKey = $this->createApiKey($admin->getId(), ['admin']);
        $this->db->insert('user_domains', ['user_id' => $admin->getId(), 'domain_name' => 'nsg-message.example', 'type' => 'master', 'status' => 'active', 'ns_group_id' => $this->nsGroupId()]);
        $slug = (string) $this->db->fetchOne('SELECT slug FROM ns_groups WHERE id = ?', [$this->nsGroupId()]);

        $this->apiRequest('DELETE', '/api/v1/admin/ns-groups/' . $slug, $apiKey);
        $this->assertResponseStatusCodeSame(409);
        $this->assertStringNotContainsString('admin.ns_group', $this->getJsonResponse()['error']['message']);

        $this->apiRequest('POST', '/api/v1/admin/ns-groups', $apiKey, ['name' => '', 'slug' => '']);
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringNotContainsString('admin.ns_group', (string) $this->client->getResponse()->getContent());
    }

    public function testNameserverGroupsNameTheirMembersByPublicIdentifiers(): void
    {
        $admin = $this->createTestUser('func-admin-nsg-ids@test.local', 'admin');
        $apiKey = $this->createApiKey($admin->getId(), ['admin']);
        $this->givenGroupLimits($admin->getId());
        $userGroup = (string) $this->db->fetchOne('SELECT g.slug FROM user_groups g JOIN users u ON u.user_group_id = g.id WHERE u.id = ?', [$admin->getId()]);
        $slug = self::testNsGroupSlugPrefix() . 'api';
        $group = ['name' => 'API group', 'slug' => $slug, 'user_groups' => [$userGroup, $userGroup]];

        // An unknown group must not be dropped: an empty list would open the group to everybody.
        $this->apiRequest('POST', '/api/v1/admin/ns-groups', $apiKey, ['user_groups' => ['no-such-group']] + $group);
        $this->assertResponseStatusCodeSame(400);

        $this->apiRequest('POST', '/api/v1/admin/ns-groups', $apiKey, $group);
        $this->assertResponseStatusCodeSame(201);
        $created = $this->getJsonResponse()['data'];
        $this->assertSame([$slug, [$userGroup]], [$created['id'], $created['user_groups']]);

        $this->apiRequest('PUT', '/api/v1/admin/ns-groups/' . $slug, $apiKey, ['name' => 'Renamed']);
        $this->assertSame(['Renamed', [$userGroup]], [$this->getJsonResponse()['data']['name'], $this->getJsonResponse()['data']['user_groups']]);
    }
}
