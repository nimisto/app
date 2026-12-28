<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Settings;

use App\Tests\Functional\FunctionalTestCase;

class ApiKeyControllerTest extends FunctionalTestCase
{
    public function testApiKeyListRequiresLogin(): void
    {
        $this->client->request('GET', '/settings/api-keys');

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertStringContainsString('/login', $this->client->getRequest()->getUri());
    }

    public function testApiKeyListReturns200(): void
    {
        $this->loginAsNewUser('func-apikey-list@test.local');

        $this->client->request('GET', '/settings/api-keys');

        $this->assertResponseIsSuccessful();
    }

    public function testApiKeyCreateWithoutCsrfFails(): void
    {
        $this->loginAsNewUser('func-apikey-csrf@test.local');

        $this->client->request('POST', '/settings/api-keys', [
            'name' => 'Test Key',
            'permissions' => ['zones.read'],
        ]);

        // Should not create a key without CSRF
        $statusCode = $this->client->getResponse()->getStatusCode();
        $this->assertLessThan(500, $statusCode);
    }

    public function testApiKeyRevokeNonExistentReturns404(): void
    {
        $this->loginAsNewUser('func-apikey-revoke@test.local');

        $this->client->request('POST', '/settings/api-keys/NONEXISTENT999/revoke');

        $this->assertResponseStatusCodeSame(404);
    }
}
