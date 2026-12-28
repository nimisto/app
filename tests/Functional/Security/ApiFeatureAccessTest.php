<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Tests\Functional\FunctionalTestCase;

/**
 * `/api/v1/**` requires the `api_access` feature of the owner's user group on
 * every request – the same rule the ISPmanager
 * compat channel has always applied. These cover the gate itself: that a valid
 * key on an unentitled account is refused as an authorization failure (403
 * `forbidden`, not a 401), that key minting is refused twice over, that an
 * entitled account is untouched, and that admins stay exempt.
 *
 * @see \App\EventSubscriber\ApiFeatureAccessSubscriber
 */
class ApiFeatureAccessTest extends FunctionalTestCase
{
    public function testValidKeyIsRefusedWhenTheGroupHasNoApiAccess(): void
    {
        $user = $this->createTestUser('plan-api-nogate@test.local');
        $key = $this->createApiKey($user->getId(), ['zones.read'], withApiAccess: false);
        $this->givenGroupLimits($user->getId(), ['dnssec']);

        $this->apiRequest('GET', '/api/v1/zones', $key);

        $this->assertResponseStatusCodeSame(403);
        $body = $this->getJsonResponse();
        $this->assertSame('error', $body['status']);
        $this->assertSame('forbidden', $body['error']['code']);
        $this->assertSame('API access is not enabled for this account.', $body['error']['message']);
    }

    public function testAnAccountWithoutAGroupIsNotRestricted(): void
    {
        $user = $this->createTestUser('plan-api-nogroup@test.local');
        $key = $this->createApiKey($user->getId(), ['zones.read']);
        $this->db->update('users', ['user_group_id' => null], ['id' => $user->getId()]);

        $this->apiRequest('GET', '/api/v1/zones', $key);

        $this->assertResponseIsSuccessful();
    }

    public function testTheGroupRateLimitIsEnforcedAndAnUnlimitedGroupIsNotMetered(): void
    {
        $user = $this->createTestUser('plan-api-rate@test.local');
        $key = $this->createApiKey($user->getId(), ['zones.read']);

        $this->apiRequest('GET', '/api/v1/zones', $key);
        $this->assertResponseIsSuccessful();
        $this->assertFalse($this->client->getResponse()->headers->has('X-RateLimit-Limit'));

        $limited = $this->createTestUser('plan-api-rate-limited@test.local');
        $limitedKey = $this->createApiKey($limited->getId(), ['zones.read']);
        $this->givenGroupLimits($limited->getId(), apiRateLimit: 1);

        $this->apiRequest('GET', '/api/v1/zones', $limitedKey);
        $this->assertResponseHeaderSame('X-RateLimit-Limit', '1');
        $this->apiRequest('GET', '/api/v1/zones', $limitedKey);
        $this->assertResponseStatusCodeSame(429);
    }

    public function testAnUnknownKeyStillFails401NotTheGate(): void
    {
        // Authentication must keep answering first, so the gate never turns an
        // invalid credential into a missing feature.
        $this->apiRequest('GET', '/api/v1/zones', 'nim_not_a_real_key');

        $this->assertResponseStatusCodeSame(401);
    }

    public function testEntitledGroupIsUnaffected(): void
    {
        $user = $this->createTestUser('plan-api-entitled@test.local');
        $key = $this->createApiKey($user->getId(), ['zones.read']);

        $this->apiRequest('GET', '/api/v1/zones', $key);

        $this->assertResponseIsSuccessful();
        $this->assertSame('success', $this->getJsonResponse()['status']);
    }

    public function testAdminIsExemptFromTheGate(): void
    {
        $admin = $this->createTestUser('plan-api-admin@test.local', 'admin');
        $key = $this->createApiKey($admin->getId(), ['zones.read'], withApiAccess: false);

        $this->apiRequest('GET', '/api/v1/zones', $key);

        $this->assertResponseIsSuccessful();
    }

    public function testKeyMintingIsRefusedWithoutApiAccess(): void
    {
        // A restricted account must not be able to re-entitle itself by issuing a
        // fresh key through the API.
        $user = $this->createTestUser('plan-api-mint@test.local');
        $key = $this->createApiKey($user->getId(), ['zones.read'], withApiAccess: false);

        $this->apiRequest('POST', '/api/v1/account/api-keys', $key, [
            'name' => 'Replacement key',
            'permissions' => ['zones.read'],
        ]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('forbidden', $this->getJsonResponse()['error']['code']);
        $this->assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM api_keys WHERE user_id = ? AND name = ?', [$user->getId(), 'Replacement key']),
            'No key row may be written when the gate refuses the request.',
        );
    }

    public function testKeyMintingWorksWithApiAccess(): void
    {
        $user = $this->createTestUser('plan-api-mint-ok@test.local');
        $key = $this->createApiKey($user->getId(), ['zones.read']);

        $this->apiRequest('POST', '/api/v1/account/api-keys', $key, [
            'name' => 'Replacement key',
            'permissions' => ['zones.read'],
        ]);

        $this->assertResponseStatusCodeSame(201);
        $this->assertStringStartsWith('nim_', $this->getJsonResponse()['data']['key']);
    }

    public function testExistingKeysAreNeverRevokedByTheGate(): void
    {
        // Enforcement is read-only: the group is consulted per request, nothing
        // touches `api_keys`. So the same key works again once the group grants
        // the feature.
        $user = $this->createTestUser('plan-api-keep@test.local');
        $key = $this->createApiKey($user->getId(), ['zones.read'], withApiAccess: false);

        $this->apiRequest('GET', '/api/v1/zones', $key);
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame(
            1,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM api_keys WHERE user_id = ?', [$user->getId()]),
        );

        $this->givenGroupLimits($user->getId(), ['api_access']);
        $this->apiRequest('GET', '/api/v1/zones', $key);
        $this->assertResponseIsSuccessful();
    }
}
