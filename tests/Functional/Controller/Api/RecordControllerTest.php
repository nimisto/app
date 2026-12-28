<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Api;

use App\Entity\User;
use App\Service\PublicIdService;
use App\Service\ZoneService;
use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Group;

class RecordControllerTest extends FunctionalTestCase
{
    private string $apiKey;
    private int $userId;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->createTestUser('func-api-record@test.local');
        $this->userId = $this->user->getId();
        $this->apiKey = $this->createApiKey($this->userId);
    }

    /**
     * Records are stored in lower case and DNS names are case-insensitive, so
     * `?name=` must find a record whatever case the caller names it in. A
     * case-sensitive filter let the acme.sh hook report a mixed-case challenge
     * record as already gone and leave it in the zone.
     */
    #[Group('powerdns')]
    public function testNameFilterIgnoresCase(): void
    {
        $zoneService = static::getContainer()->get(ZoneService::class);
        $zoneId = $zoneService->create($this->user, 'func-api-case-' . self::testToken() . '.test', $this->nsGroupId());
        $publicId = static::getContainer()->get(PublicIdService::class)->encode('zone', $zoneId);

        try {
            $this->apiRequest('POST', '/api/v1/zones/' . $publicId . '/records', $this->apiKey, [
                'type' => 'TXT',
                'name' => 'acmetestXyzRandomName',
                'content' => 'case-test',
                'ttl' => 120,
            ]);
            $this->assertResponseStatusCodeSame(201);

            foreach (['acmetestXyzRandomName', 'ACMETESTXYZRANDOMNAME', 'XyzRandom'] as $name) {
                $this->apiRequest('GET', '/api/v1/zones/' . $publicId . '/records?type=TXT&name=' . $name, $this->apiKey);
                $this->assertResponseIsSuccessful();
                $this->assertSame(
                    ['"case-test"'],
                    array_column($this->getJsonResponse()['data'], 'content'),
                    "?name={$name} must find the record stored as acmetestxyzrandomname"
                );
            }
        } finally {
            $zoneService->delete($zoneId);
        }
    }

    public function testListRecordsRequiresAuth(): void
    {
        $this->client->request('GET', '/api/v1/zones/1/records', [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $this->assertResponseStatusCodeSame(401);
    }

    public function testListRecordsForNonExistentZoneReturns404(): void
    {
        $this->apiRequest('GET', '/api/v1/zones/999999/records', $this->apiKey);

        $this->assertResponseStatusCodeSame(404);
    }

    public function testCreateRecordForNonExistentZoneReturns404(): void
    {
        $this->apiRequest('POST', '/api/v1/zones/999999/records', $this->apiKey, [
            'type' => 'A',
            'name' => 'test',
            'content' => '1.2.3.4',
            'ttl' => 3600,
        ]);

        $this->assertResponseStatusCodeSame(404);
    }

    public function testCreateRecordRequiresWritePermission(): void
    {
        $readOnlyKey = $this->createApiKey($this->userId, ['records.read']);

        $this->apiRequest('POST', '/api/v1/zones/1/records', $readOnlyKey, [
            'type' => 'A',
            'name' => 'test',
            'content' => '1.2.3.4',
            'ttl' => 3600,
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testCreateRecordCrossZoneForbidden(): void
    {
        // Create another user with a zone
        $otherUser = $this->createTestUser('func-record-other@test.local');
        $this->db->executeStatement(
            'INSERT INTO user_domains (user_id, domain_name, ns_group_id, status, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
            [$otherUser->getId(), 'func-record-other.test', $this->nsGroupId(), 'active']
        );
        $otherZoneId = (int) $this->db->lastInsertId();

        // Use the other zone's real public id so ownership (not id format) is what blocks it.
        $publicId = static::getContainer()->get(PublicIdService::class)->encode('zone', $otherZoneId);
        $this->apiRequest('POST', '/api/v1/zones/' . $publicId . '/records', $this->apiKey, [
            'type' => 'A',
            'name' => 'hack',
            'content' => '1.2.3.4',
            'ttl' => 3600,
        ]);

        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * `/api/v1` answers in English whatever language the account is set to.
     * This is the only v1 endpoint group that renders the service's validation
     * keys as prose, so it is the only place the account language could leak
     * into a machine response - see docs/guides/05-translation-guidelines.md.
     */
    public function testValidationMessagesStayEnglishForANonEnglishAccount(): void
    {
        $this->db->executeStatement('UPDATE users SET language = ? WHERE id = ?', ['ru', $this->userId]);

        $this->db->executeStatement(
            'INSERT INTO user_domains (user_id, domain_name, ns_group_id, status, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
            [$this->userId, 'func-api-locale-' . self::testToken() . '.test', $this->nsGroupId(), 'active']
        );
        $zoneId = (int) $this->db->lastInsertId();
        $publicId = static::getContainer()->get(PublicIdService::class)->encode('zone', $zoneId);

        $this->apiRequest('POST', '/api/v1/zones/' . $publicId . '/records', $this->apiKey, [
            'type' => 'A',
            'name' => 'www',
            'content' => 'not-an-ip',
            'ttl' => 3600,
        ]);

        $this->assertResponseStatusCodeSame(400);
        $body = (string) $this->client->getResponse()->getContent();
        $payload = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);

        $translator = static::getContainer()->get('translator');
        $this->assertSame(
            [$translator->trans('record.error.ipv4_invalid', [], null, 'en')],
            $payload['error']['details']['address'] ?? $payload['error']['details']['content'] ?? null,
            'API validation messages must be English regardless of the account language'
        );
        $this->assertStringNotContainsString(
            $translator->trans('record.error.ipv4_invalid', [], null, 'ru'),
            $body,
            'The account language leaked into a machine-API response'
        );
    }
}
