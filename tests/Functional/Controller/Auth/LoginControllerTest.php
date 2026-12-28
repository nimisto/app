<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Auth;

use App\Tests\Functional\FunctionalTestCase;

class LoginControllerTest extends FunctionalTestCase
{
    public function testLoginPageReturns200(): void
    {
        $this->client->request('GET', '/login');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form');
    }

    public function testLoginFormContainsCsrfToken(): void
    {
        $this->client->request('GET', '/login');

        $this->assertSelectorExists('input[name="_csrf_token"]');
    }

    public function testLoginWithInvalidCredentialsStaysOnLogin(): void
    {
        $this->client->request('GET', '/login');

        $this->client->submitForm('', [
            '_email' => 'nobody@test.local',
            '_password' => 'wrongpassword',
        ]);

        $this->assertResponseRedirects('/login');
    }

    public function testLoginWithValidCredentialsRedirects(): void
    {
        $user = $this->createTestUser('func-login@test.local');

        $this->client->request('GET', '/login');

        $this->client->submitForm('', [
            '_email' => $user->getEmail(),
            '_password' => 'FuncTestPass123!',
        ]);

        // Should redirect away from login (to dashboard or target)
        $response = $this->client->getResponse();
        $this->assertTrue($response->isRedirection());
        $this->assertStringNotContainsString('/login', $response->headers->get('Location') ?? '');
    }

    public function testAccountLockedAfterTooManyFailedAttempts(): void
    {
        $user = $this->createTestUser('func-login-lock@test.local');

        // 5 recent failures for this email from different IPs (the firewall
        // throttle is email + IP scoped, so IP rotation would otherwise evade it).
        for ($i = 0; $i < 5; $i++) {
            $this->db->executeStatement(
                'INSERT INTO login_attempts (email, ip_address, success, created_at) VALUES (?, ?, 0, UTC_TIMESTAMP())',
                [$user->getEmail(), '10.0.0.' . $i]
            );
        }

        $this->client->request('GET', '/login');
        $this->client->submitForm('', [
            '_email' => $user->getEmail(),
            '_password' => 'FuncTestPass123!', // correct password
        ]);

        // Even with the correct password the account is locked → stays on /login.
        $this->assertResponseRedirects('/login');
    }

    public function testLogoutRedirectsToLogin(): void
    {
        $user = $this->loginAsNewUser('func-logout@test.local');

        $this->client->request('GET', '/logout');

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertStringContainsString('/login', $this->client->getRequest()->getUri());
    }

    public function testProtectedPageRedirectsToLoginWhenUnauthenticated(): void
    {
        $this->client->request('GET', '/dashboard');

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertStringContainsString('/login', $this->client->getRequest()->getUri());
    }
}
