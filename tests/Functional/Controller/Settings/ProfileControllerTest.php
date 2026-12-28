<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Settings;

use App\Tests\Functional\FunctionalTestCase;

class ProfileControllerTest extends FunctionalTestCase
{
    public function testProfilePageRequiresLogin(): void
    {
        $this->client->request('GET', '/settings/profile');

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertStringContainsString('/login', $this->client->getRequest()->getUri());
    }

    public function testProfilePageReturns200(): void
    {
        $this->loginAsNewUser('func-profile@test.local');

        $this->client->request('GET', '/settings/profile');

        $this->assertResponseIsSuccessful();
    }

    public function testSecuritySettingsPageReturns200(): void
    {
        $this->loginAsNewUser('func-security@test.local');

        $this->client->request('GET', '/settings/security');

        $this->assertResponseIsSuccessful();
    }

    public function testApiKeysPageReturns200(): void
    {
        $this->loginAsNewUser('func-apikeys@test.local');

        $this->client->request('GET', '/settings/api-keys');

        $this->assertResponseIsSuccessful();
    }
}
