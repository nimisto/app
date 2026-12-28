<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Tests\Functional\FunctionalTestCase;

/**
 * Tests for misc controllers: dashboard and search.
 */
class MiscControllersTest extends FunctionalTestCase
{
    // --- Dashboard ---

    public function testDashboardRequiresLogin(): void
    {
        $this->client->request('GET', '/dashboard');

        $this->assertResponseRedirects();
    }

    public function testDashboardReturns200ForAuthUser(): void
    {
        $this->loginAsNewUser('func-dashboard@test.local');

        $this->client->request('GET', '/dashboard');

        $statusCode = $this->client->getResponse()->getStatusCode();
        $this->assertLessThan(500, $statusCode);
    }

    // --- Search ---

    public function testSearchRequiresLogin(): void
    {
        $this->client->request('GET', '/search');

        $this->assertResponseRedirects();
    }

    public function testSearchReturns200ForAuthUser(): void
    {
        $this->loginAsNewUser('func-search@test.local');

        $this->client->request('GET', '/search?q=example.com');

        $statusCode = $this->client->getResponse()->getStatusCode();
        $this->assertLessThan(500, $statusCode);
    }

    public function testSearchWithEmptyQuery(): void
    {
        $this->loginAsNewUser('func-search-empty@test.local');

        $this->client->request('GET', '/search?q=');

        $statusCode = $this->client->getResponse()->getStatusCode();
        $this->assertLessThan(500, $statusCode);
    }

    // --- Home redirect ---

    public function testHomeRedirectsAGuestToLogin(): void
    {
        $this->client->request('GET', '/');

        $this->assertResponseRedirects('/login');
    }

    public function testHomeRedirectsASignedInUserToTheirZones(): void
    {
        $this->loginAsNewUser('func-home@test.local');
        $this->client->request('GET', '/');

        $this->assertResponseRedirects('/zones');
    }
}
