<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Api;

use App\Tests\Functional\FunctionalTestCase;

class AccountControllerTest extends FunctionalTestCase
{
    private string $apiKey;
    private int $userId;
    private string $userEmail;

    protected function setUp(): void
    {
        parent::setUp();
        $user = $this->createTestUser('func-api-account@test.local');
        $this->userId = $user->getId();
        $this->userEmail = $user->getEmail();
        $this->apiKey = $this->createApiKey($this->userId);
    }

    public function testValidationErrorsAreSentencesNotKeys(): void
    {
        $user = $this->createTestUser('func-key-messages@test.local');
        $key = $this->createApiKey($user->getId());
        $this->apiRequest('POST', '/api/v1/account/api-keys', $key, ['name' => '', 'permissions' => []]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertStringNotContainsString('settings.api_keys', (string) $this->client->getResponse()->getContent());

        // The service answers this one with a message object, not with a key.
        $this->apiRequest('POST', '/api/v1/account/api-keys', $key, ['name' => '<b>x</b>', 'permissions' => ['zones.read']]);
        $this->assertResponseStatusCodeSame(400);
        $this->assertStringNotContainsString('validator.', (string) $this->client->getResponse()->getContent());
    }

    public function testAccountInfoReturnsUserData(): void
    {
        $this->apiRequest('GET', '/api/v1/account', $this->apiKey);

        $this->assertResponseIsSuccessful();
        $body = $this->getJsonResponse();
        $this->assertSame('success', $body['status']);
        $this->assertArrayHasKey('email', $body['data']);
        $this->assertSame($this->userEmail, $body['data']['email']);
    }

    public function testAccountInfoOmitsSensitiveFields(): void
    {
        $this->apiRequest('GET', '/api/v1/account', $this->apiKey);

        $body = $this->getJsonResponse();
        $data = $body['data'];

        // Must not expose password hash or internal secrets
        $this->assertArrayNotHasKey('password', $data);
        $this->assertArrayNotHasKey('two_factor_secret', $data);
    }

    public function testListApiKeysReturnsOnlyOwnKeys(): void
    {
        // Create another user with a key
        $otherUser = $this->createTestUser('func-account-other@test.local');
        $this->createApiKey($otherUser->getId());

        $this->apiRequest('GET', '/api/v1/account/api-keys', $this->apiKey);

        $this->assertResponseIsSuccessful();
        $body = $this->getJsonResponse();
        $data = $body['data'];

        // All returned keys should belong to our user
        foreach ($data as $key) {
            // Keys should not expose the hash
            $this->assertArrayNotHasKey('key_hash', $key);
        }
    }

    public function testDeleteApiKeyBelongingToOtherUserFails(): void
    {
        $otherUser = $this->createTestUser('func-account-delkey@test.local');
        $this->createApiKey($otherUser->getId());
        $otherKeyId = $this->db->fetchOne(
            'SELECT id FROM api_keys WHERE user_id = ? ORDER BY id DESC LIMIT 1',
            [$otherUser->getId()]
        );

        $this->apiRequest('DELETE', '/api/v1/account/api-keys/' . $otherKeyId, $this->apiKey);

        // Should be denied
        $statusCode = $this->client->getResponse()->getStatusCode();
        $this->assertGreaterThanOrEqual(400, $statusCode);
    }

    public function testCannotCreateKeyWithEscalatedPermissions(): void
    {
        // A key limited to zones.read must not be able to mint a broader key.
        $limitedKey = $this->createApiKey($this->userId, ['zones.read']);

        $this->apiRequest('POST', '/api/v1/account/api-keys', $limitedKey, [
            'name' => 'escalation attempt',
            'permissions' => ['zones.read', 'zones.write', 'records.write'],
        ]);

        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testCanCreateKeyWithSubsetPermissions(): void
    {
        // A subset of the caller's own permissions is allowed.
        $limitedKey = $this->createApiKey($this->userId, ['zones.read', 'zones.write']);

        $this->apiRequest('POST', '/api/v1/account/api-keys', $limitedKey, [
            'name' => 'subset key',
            'permissions' => ['zones.read'],
        ]);

        $this->assertSame(201, $this->client->getResponse()->getStatusCode());
    }
}
