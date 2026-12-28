<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Api;

use App\Service\PublicIdService;
use App\Tests\Functional\FunctionalTestCase;

class ZoneControllerTest extends FunctionalTestCase
{
    private string $apiKey;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $user = $this->createTestUser('func-api-zone@test.local');
        $this->userId = $user->getId();
        $this->apiKey = $this->createApiKey($this->userId);
        // A zone is created in, stored in or moved out of an NS group.
        $this->nsGroupId();
    }

    public function testListZonesRequiresAuth(): void
    {
        $this->client->request('GET', '/api/v1/zones', [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $this->assertResponseStatusCodeSame(401);
    }

    public function testListZonesReturnsJsonStructure(): void
    {
        $this->apiRequest('GET', '/api/v1/zones', $this->apiKey);

        $this->assertResponseIsSuccessful();
        $body = $this->getJsonResponse();
        $this->assertSame('success', $body['status']);
        $this->assertArrayHasKey('data', $body);
        $this->assertArrayHasKey('meta', $body);
    }

    public function testCreateZoneRejectsEmptyDomain(): void
    {
        $this->apiRequest('POST', '/api/v1/zones', $this->apiKey, []);

        $this->assertResponseStatusCodeSame(400);
        $body = $this->getJsonResponse();
        $this->assertSame('error', $body['status']);
    }

    public function testCreateZoneRejectsInvalidDomain(): void
    {
        // Must use the real "name" field with a syntactically invalid value: a previous
        // version of this test sent "domain", which only exercised the empty-name path and
        // let an invalid name (e.g. one containing a space) reach PowerDNS sync unchecked.
        $this->apiRequest('POST', '/api/v1/zones', $this->apiKey, [
            'name' => 'not a domain',
        ]);

        $this->assertResponseStatusCodeSame(400);
        $body = $this->getJsonResponse();
        $this->assertSame('error', $body['status']);
        $this->assertSame('validation_error', $body['error']['code']);
        $this->assertArrayHasKey('name', $body['error']['details']);
    }

    public function testCreateZoneRejectsUnknownNsGroupSlug(): void
    {
        // NS groups are referenced by slug; an unknown slug is a validation error.
        $this->apiRequest('POST', '/api/v1/zones', $this->apiKey, [
            'name' => 'ns-slug-test.example',
            'ns_group' => 'no-such-group',
        ]);

        $this->assertResponseStatusCodeSame(400);
        $body = $this->getJsonResponse();
        $this->assertSame('validation_error', $body['error']['code']);
        $this->assertArrayHasKey('ns_group', $body['error']['details']);
    }

    public function testCreateZoneRejectsNsGroupNotAvailableToAccount(): void
    {
        // A group that exists but is restricted to a user group this account is
        // not in: distinct from the unknown-slug case above, and equally refused.
        $nsGroupId = $this->createTestNsGroup('api');
        $slug = self::testNsGroupSlugPrefix() . 'api';
        $userGroupId = (int) $this->db->fetchOne('SELECT user_group_id FROM users WHERE id = ?', [$this->userId]);
        $foreignUserGroupId = $this->foreignUserGroupId($userGroupId);
        $this->db->executeStatement(
            'INSERT INTO ns_group_user_groups (ns_group_id, user_group_id) VALUES (?, ?)',
            [$nsGroupId, $foreignUserGroupId],
        );

        $this->apiRequest('POST', '/api/v1/zones', $this->apiKey, [
            'name' => 'ns-unavailable-' . self::testToken() . '.test',
            'ns_group' => $slug,
        ]);

        $this->assertResponseStatusCodeSame(400);
        $body = $this->getJsonResponse();
        $this->assertSame('validation_error', $body['error']['code']);
        $this->assertArrayHasKey('ns_group', $body['error']['details']);

        // The catalog does not offer it either, so list and validator agree.
        $this->apiRequest('GET', '/api/v1/ns-groups', $this->apiKey);
        $this->assertResponseIsSuccessful();
        $slugs = array_column($this->getJsonResponse()['data'], 'slug');
        $this->assertNotContains($slug, $slugs);
    }

    public function testCreateZoneWithUnicodeIdnStoresAceAndReturnsUnicodeName(): void
    {
        // A national (IDN) name may be sent in Unicode; it is stored as ACE and
        // the response echoes the ACE `name` plus the Unicode `unicode_name`.
        $this->apiRequest('POST', '/api/v1/zones', $this->apiKey, [
            'name' => 'педсайт.рф',
        ]);

        $this->assertResponseStatusCodeSame(201);
        $body = $this->getJsonResponse();
        $this->assertSame('success', $body['status']);
        $this->assertSame('xn--80ahcs0aoj.xn--p1ai', $body['data']['name']);
        $this->assertSame('педсайт.рф', $body['data']['unicode_name']);

        // Persisted canonically as ACE.
        $stored = $this->db->fetchOne(
            'SELECT domain_name FROM user_domains WHERE user_id = ? ORDER BY id DESC LIMIT 1',
            [$this->userId],
        );
        $this->assertSame('xn--80ahcs0aoj.xn--p1ai', $stored);
    }

    // --- PATCH /api/v1/zones/{id} ---

    public function testUpdateZoneChangesNsGroup(): void
    {
        $targetSlug = $this->createApiNsGroup('patch-target', true);
        $zoneId = $this->createApiZone($this->userId, 'api-nsgroup-move');

        $this->apiRequest('PATCH', '/api/v1/zones/' . $this->publicZoneId($zoneId), $this->apiKey, [
            'ns_group' => $targetSlug,
        ]);

        $this->assertResponseIsSuccessful();
        $body = $this->getJsonResponse();
        $this->assertSame('success', $body['status']);
        $this->assertSame($targetSlug, $body['data']['ns_group']['slug']);
        $this->assertSame(
            $targetSlug,
            $this->db->fetchOne(
                'SELECT g.slug FROM user_domains d JOIN ns_groups g ON g.id = d.ns_group_id WHERE d.id = ?',
                [$zoneId],
            ),
        );
    }

    public function testUpdateZoneRejectsNsGroupNotAvailableToAccount(): void
    {
        $targetSlug = $this->createApiNsGroup('patch-denied', true);
        $groupId = (int) $this->db->fetchOne('SELECT id FROM ns_groups WHERE slug = ?', [$targetSlug]);
        $userGroupId = (int) $this->db->fetchOne('SELECT user_group_id FROM users WHERE id = ?', [$this->userId]);
        $this->db->executeStatement(
            'INSERT INTO ns_group_user_groups (ns_group_id, user_group_id) VALUES (?, ?)',
            [$groupId, $this->foreignUserGroupId($userGroupId)],
        );

        $zoneId = $this->createApiZone($this->userId, 'api-nsgroup-denied');
        $originalGroupId = (int) $this->db->fetchOne('SELECT ns_group_id FROM user_domains WHERE id = ?', [$zoneId]);

        $this->apiRequest('PATCH', '/api/v1/zones/' . $this->publicZoneId($zoneId), $this->apiKey, [
            'ns_group' => $targetSlug,
        ]);

        // validationError() answers 400, not 422 - do not "correct" this to 422.
        $this->assertResponseStatusCodeSame(400);
        $body = $this->getJsonResponse();
        $this->assertSame('validation_error', $body['error']['code']);
        $this->assertArrayHasKey('ns_group', $body['error']['details']);
        $this->assertSame(
            $originalGroupId,
            (int) $this->db->fetchOne('SELECT ns_group_id FROM user_domains WHERE id = ?', [$zoneId]),
        );
    }

    public function testUpdateZoneRejectsAnUnknownField(): void
    {
        $zoneId = $this->createApiZone($this->userId, 'api-nsgroup-nofield');

        $this->apiRequest('PATCH', '/api/v1/zones/' . $this->publicZoneId($zoneId), $this->apiKey, [
            'name' => 'renamed.example',
        ]);

        $this->assertResponseStatusCodeSame(400);
        // The wording matters: "unknown group" would send a client hunting for a
        // slug it never sent, when the real problem is that nothing it did send
        // is updatable.
        $this->assertSame(
            ['No supported fields to update.'],
            $this->getJsonResponse()['error']['details']['ns_group'] ?? [],
        );
    }

    public function testUpdateZoneRejectsAnotherUsersZone(): void
    {
        $otherUser = $this->createTestUser('func-api-patch-other@test.local');
        $zoneId = $this->createApiZone($otherUser->getId(), 'api-nsgroup-foreign');
        $originalGroupId = (int) $this->db->fetchOne('SELECT ns_group_id FROM user_domains WHERE id = ?', [$zoneId]);
        $targetSlug = $this->createApiNsGroup('patch-foreign', true);

        $this->apiRequest('PATCH', '/api/v1/zones/' . $this->publicZoneId($zoneId), $this->apiKey, [
            'ns_group' => $targetSlug,
        ]);

        // A non-owner gets 404, not 403, so foreign ids are not confirmed.
        $this->assertResponseStatusCodeSame(404);
        $this->assertSame(
            $originalGroupId,
            (int) $this->db->fetchOne('SELECT ns_group_id FROM user_domains WHERE id = ?', [$zoneId]),
        );
    }

    public function testUpdateZoneRequiresWritePermission(): void
    {
        $readOnlyKey = $this->createApiKey($this->userId, ['zones.read']);
        $zoneId = $this->createApiZone($this->userId, 'api-nsgroup-readonly');
        $targetSlug = $this->createApiNsGroup('patch-readonly', true);

        $this->apiRequest('PATCH', '/api/v1/zones/' . $this->publicZoneId($zoneId), $readOnlyKey, [
            'ns_group' => $targetSlug,
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testUpdateZoneRequiresApiAccess(): void
    {
        // The whole v1 surface is gated on the api_access feature; a key of
        // a group without it must not reach the new route either.
        $unentitled = $this->createTestUser('func-api-patch-noaccess@test.local');
        $key = $this->createApiKey($unentitled->getId(), ['zones.read', 'zones.write'], false);
        $zoneId = $this->createApiZone($unentitled->getId(), 'api-nsgroup-noaccess');
        $targetSlug = $this->createApiNsGroup('patch-noaccess', true);

        $this->apiRequest('PATCH', '/api/v1/zones/' . $this->publicZoneId($zoneId), $key, [
            'ns_group' => $targetSlug,
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * createTestNsGroup() by the slug the API names groups with.
     *
     * @return string the new group's slug
     */
    private function createApiNsGroup(string $suffix, bool $withServers = false): string
    {
        $this->createTestNsGroup($suffix, $withServers);

        return self::testNsGroupSlugPrefix() . $suffix;
    }

    /** An active master zone in this process's default NS group, owned by $userId. */
    private function createApiZone(int $userId, string $suffix): int
    {
        $this->db->executeStatement(
            'INSERT INTO user_domains (user_id, domain_name, ns_group_id, type, status, sync_status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$userId, $suffix . '-' . self::testToken() . '.test', $this->nsGroupId(), 'master', 'active', 'synced']
        );

        return (int) $this->db->lastInsertId();
    }

    private function publicZoneId(int $zoneId): string
    {
        return static::getContainer()->get(PublicIdService::class)->encode('zone', $zoneId);
    }

    public function testShowNonExistentZoneReturns404(): void
    {
        $this->apiRequest('GET', '/api/v1/zones/999999999', $this->apiKey);

        $this->assertResponseStatusCodeSame(404);
        $body = $this->getJsonResponse();
        $this->assertSame('error', $body['status']);
        $this->assertSame('not_found', $body['error']['code']);
    }

    public function testShowZoneOwnedByOtherUserReturns404(): void
    {
        // Create another user with a zone
        $otherUser = $this->createTestUser('func-api-other@test.local');
        $this->db->executeStatement(
            'INSERT INTO user_domains (user_id, domain_name, ns_group_id, status, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
            [$otherUser->getId(), 'func-other.test', $this->nsGroupId(), 'active']
        );
        $otherZoneId = (int) $this->db->lastInsertId();

        // Resolve the other user's zone to its real, valid public id, then try to
        // access it with the first user's key – ownership (not id format) must block it.
        $publicId = static::getContainer()->get(PublicIdService::class)->encode('zone', $otherZoneId);
        $this->apiRequest('GET', '/api/v1/zones/' . $publicId, $this->apiKey);

        $this->assertResponseStatusCodeSame(404);
    }

    public function testNumericDatabaseIdIsRejected(): void
    {
        // Insert a zone owned by the caller, then confirm its raw numeric DB id is not resolvable.
        $this->db->executeStatement(
            'INSERT INTO user_domains (user_id, domain_name, ns_group_id, status, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
            [$this->userId, 'func-numeric.test', $this->nsGroupId(), 'active']
        );
        $numericId = (int) $this->db->lastInsertId();

        $this->apiRequest('GET', '/api/v1/zones/' . $numericId, $this->apiKey);

        $this->assertResponseStatusCodeSame(404);
    }

    public function testDeleteZoneRequiresWritePermission(): void
    {
        $readOnlyKey = $this->createApiKey($this->userId, ['zones.read']);

        $this->apiRequest('DELETE', '/api/v1/zones/999999', $readOnlyKey);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testPaginationDefaultsWork(): void
    {
        $this->apiRequest('GET', '/api/v1/zones?page=1&per_page=10', $this->apiKey);

        $this->assertResponseIsSuccessful();
        $body = $this->getJsonResponse();
        $this->assertSame(10, $body['meta']['per_page']);
    }

    public function testPaginationCapsPerPage(): void
    {
        $this->apiRequest('GET', '/api/v1/zones?per_page=999', $this->apiKey);

        $this->assertResponseIsSuccessful();
        $body = $this->getJsonResponse();
        $this->assertLessThanOrEqual(100, $body['meta']['per_page']);
    }

    protected function tearDown(): void
    {
        // A PATCH re-provisions the zone, so it really exists on the dev
        // PowerDNS afterwards; the suite runs against the development stack.
        $this->deleteTestZonesFromPowerDns();

        // Then parent::tearDown() removes the zone rows, the NS groups and the users.
        parent::tearDown();
    }

    /** Best-effort removal of this process's zones from the dev PowerDNS. */
    private function deleteTestZonesFromPowerDns(): void
    {
        $names = $this->db->fetchFirstColumn(
            'SELECT domain_name FROM user_domains WHERE user_id IN (SELECT id FROM users WHERE email LIKE ?)',
            [$this->testEmailPattern()]
        );

        if ($names === []) {
            return;
        }

        $client = static::getContainer()->get(\App\Service\PowerDnsClient::class);

        foreach ($names as $name) {
            try {
                $client->deleteZone($name . '.');
            } catch (\Throwable) {
                // Never provisioned, or the backend is unreachable.
            }
        }
    }
}
