<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Api;

use App\Service\PublicIdService;
use App\Tests\Functional\FunctionalTestCase;

/**
 * Enabling DNSSEC is gated on the `dnssec`
 * feature. These cover the gate itself: reaching PowerDNS is out of scope, and a
 * rejected request never gets that far.
 *
 * Every fixture group grants `api_access` because the v1 API as a whole requires
 * it ({@see \App\EventSubscriber\ApiFeatureAccessSubscriber}); the variable under
 * test here is only `dnssec`.
 */
class DnssecControllerTest extends FunctionalTestCase
{
    private int $userId;
    private string $apiKey;
    private string $zonePublicId;

    protected function setUp(): void
    {
        parent::setUp();

        $user = $this->createTestUser('func-api-dnssec@test.local');
        $this->userId = $user->getId();
        $this->apiKey = $this->createApiKey($this->userId);
        $this->db->executeStatement(
            'INSERT INTO user_domains (user_id, domain_name, ns_group_id, status, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
            [$this->userId, 'func-dnssec-gate.test', $this->nsGroupId(), 'active']
        );
        $zoneId = (int) $this->db->lastInsertId();
        $this->zonePublicId = static::getContainer()->get(PublicIdService::class)->encode('zone', $zoneId);
    }

    public function testEnableIsRejectedWithoutTheFeature(): void
    {
        $this->givenGroupLimits($this->userId, ['api_access']);

        $this->apiRequest('POST', '/api/v1/zones/' . $this->zonePublicId . '/dnssec/enable', $this->apiKey);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('forbidden', $this->getJsonResponse()['error']['code']);
    }

    public function testReadingTheStatusStaysOpenWithoutTheFeature(): void
    {
        // A zone signed while the feature was granted must remain inspectable, otherwise a
        // downgrade would hide the DS records the customer needs at the registrar.
        $this->givenGroupLimits($this->userId, ['api_access']);

        $this->apiRequest('GET', '/api/v1/zones/' . $this->zonePublicId . '/dnssec', $this->apiKey);

        $this->assertNotSame(403, self::getClient()->getResponse()->getStatusCode());
    }

    public function testEnableIsAllowedWithTheFeature(): void
    {
        $this->givenGroupLimits($this->userId, ['api_access', 'dnssec']);

        $this->apiRequest('POST', '/api/v1/zones/' . $this->zonePublicId . '/dnssec/enable', $this->apiKey);

        // Whether PowerDNS then signs the zone is not this test's business; the
        // point is that the gate no longer rejects the call.
        $this->assertNotSame(403, self::getClient()->getResponse()->getStatusCode());
    }
}
