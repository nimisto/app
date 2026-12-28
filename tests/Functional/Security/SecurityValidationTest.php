<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Tests\Functional\FunctionalTestCase;
use Symfony\Component\Finder\Finder;

class SecurityValidationTest extends FunctionalTestCase
{
    // --- CSRF ---

    public function testPostFormsContainCsrfToken(): void
    {
        $templatesDir = __DIR__ . '/../../../templates';

        $finder = new Finder();
        $finder->files()->in($templatesDir)->name('*.html.twig');

        $missingCsrf = [];

        foreach ($finder as $file) {
            $content = $file->getContents();

            // Check for POST forms
            if (!preg_match('/<form[^>]*method=["\']post["\']/i', $content)) {
                continue;
            }

            // Skip forms that submit to external URLs
            if (preg_match('/<form[^>]*action=["\']https?:\/\//i', $content)) {
                continue;
            }

            // Check for CSRF token presence
            $hasCsrf = str_contains($content, 'csrf_token(')
                || str_contains($content, '_token')
                || str_contains($content, 'form_widget(form')
                || str_contains($content, 'form_rest(form');

            if (!$hasCsrf) {
                $missingCsrf[] = $file->getRelativePathname();
            }
        }

        $this->assertSame(
            [],
            $missingCsrf,
            "POST forms without CSRF token:\n" . implode("\n", $missingCsrf)
        );
    }

    // --- API Auth ---

    public function testApiReturns401WithoutAuth(): void
    {
        $this->client->request('GET', '/api/v1/zones', [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $this->assertResponseStatusCodeSame(401);
    }

    public function testApiReturns401WithExpiredApiKey(): void
    {
        $user = $this->createTestUser('sec-expired@test.local');
        $apiKey = $this->createApiKey($user->getId());

        // Expire the key
        $keyHash = $this->hashApiKey($apiKey);
        $this->db->executeStatement(
            "UPDATE api_keys SET expires_at = '2020-01-01 00:00:00' WHERE key_hash = ?",
            [$keyHash]
        );

        $this->apiRequest('GET', '/api/v1/zones', $apiKey);

        $this->assertResponseStatusCodeSame(401);
    }

    public function testApiReturns401WithDeletedApiKey(): void
    {
        $user = $this->createTestUser('sec-deleted@test.local');
        $apiKey = $this->createApiKey($user->getId());

        // Delete the key
        $keyHash = $this->hashApiKey($apiKey);
        $this->db->executeStatement('DELETE FROM api_keys WHERE key_hash = ?', [$keyHash]);

        $this->apiRequest('GET', '/api/v1/zones', $apiKey);

        $this->assertResponseStatusCodeSame(401);
    }

    // --- Switch User ---

    public function testSwitchUserForbiddenForRegularUser(): void
    {
        $this->loginAsNewUser('sec-user@test.local');
        $target = $this->createTestUser('sec-target@test.local');

        $this->client->request('GET', '/dashboard?_switch_user=' . urlencode($target->getEmail()));

        $this->assertResponseStatusCodeSame(403);
    }

    public function testSwitchUserAllowedForAdmin(): void
    {
        $admin = $this->loginAsAdmin('sec-admin@test.local');
        $target = $this->createTestUser('sec-switch-target@test.local');

        // A link from outside must not do it.
        $this->client->request('GET', '/dashboard?_switch_user=' . urlencode($target->getEmail()));
        $this->assertResponseStatusCodeSame(403);

        $this->actAs($target->getEmail());
        $this->assertResponseRedirects();
        $this->client->request('GET', '/admin/users');
        $this->assertResponseStatusCodeSame(403);

        self::assertSame(1, $this->db->update('users', ['status' => 'suspended'], ['id' => $admin->getId()]));
        $this->client->request('GET', '/zones');
        $this->assertResponseRedirects('/login');
    }

    // --- Session cookie config ---

    public function testSessionCookieIsSecure(): void
    {
        $config = self::getContainer()->getParameter('session.storage.options');

        // In test env, cookie_secure may be 'auto' or true
        $this->assertContains(
            $config['cookie_secure'] ?? 'auto',
            ['auto', true],
            'Session cookie must be secure'
        );
    }

    public function testSessionCookieIsHttpOnly(): void
    {
        $config = self::getContainer()->getParameter('session.storage.options');

        $this->assertTrue($config['cookie_httponly'] ?? false, 'Session cookie must be httponly');
    }

    public function testSessionCookieHasSameSite(): void
    {
        $config = self::getContainer()->getParameter('session.storage.options');

        $this->assertNotNull($config['cookie_samesite'] ?? null, 'Session cookie must have SameSite attribute');
    }
}
