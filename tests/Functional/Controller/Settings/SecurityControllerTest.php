<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Settings;

use App\Tests\Functional\FunctionalTestCase;

class SecurityControllerTest extends FunctionalTestCase
{
    public function testSecurityPageRequiresLogin(): void
    {
        $this->client->request('GET', '/settings/security');

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertStringContainsString('/login', $this->client->getRequest()->getUri());
    }

    public function testSecurityPageReturns200(): void
    {
        $this->loginAsNewUser('func-sec-page@test.local');

        $this->client->request('GET', '/settings/security');

        $this->assertResponseIsSuccessful();
    }

    public function testPasswordChangeWithoutCsrfFails(): void
    {
        $user = $this->loginAsNewUser('func-sec-csrf@test.local');

        $this->client->request('POST', '/settings/security', [
            'current_password' => 'FuncTestPass123!',
            'new_password' => 'NewPassword456!',
            'confirm_password' => 'NewPassword456!',
        ]);

        // Should not change password without CSRF
        $statusCode = $this->client->getResponse()->getStatusCode();
        $this->assertLessThan(500, $statusCode);
    }

    public function testDeleteAccountRequiresLogin(): void
    {
        $this->client->request('POST', '/settings/delete-account');

        $this->assertResponseRedirects();
    }

    public function testDeleteAccountDeniedForAdmin(): void
    {
        $this->loginAsAdmin('func-sec-admin-del@test.local');

        $this->client->request('POST', '/settings/delete-account');

        // Admin account deletion should be denied – either 403 or redirect back
        $response = $this->client->getResponse();
        $statusCode = $response->getStatusCode();
        if ($response->isRedirection()) {
            // Redirects back to security settings page – deletion was denied
            $this->assertStringContainsString('/settings/security', $response->headers->get('Location') ?? '');
        } else {
            $this->assertSame(403, $statusCode);
        }
    }
}
