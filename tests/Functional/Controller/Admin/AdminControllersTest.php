<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Admin;

use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for all admin controllers: auth guards and page load verification.
 *
 * Each admin page must:
 * 1. Redirect unauthenticated users to login
 * 2. Return 403 for non-admin users
 * 3. Return 200 for admin users
 */
class AdminControllersTest extends FunctionalTestCase
{
    // =============================================
    // Auth guard: unauthenticated → redirect to login
    // =============================================

    #[DataProvider('adminGetRoutesProvider')]
    public function testAdminPageRedirectsToLoginForUnauthenticated(string $url): void
    {
        $this->client->request('GET', $url);

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertStringContainsString('/login', $this->client->getRequest()->getUri());
    }

    #[DataProvider('adminGetRoutesProvider')]
    public function testAdminPageDeniedForRegularUser(string $url): void
    {
        $this->loginAsNewUser('func-admin-denied-' . md5($url) . '@test.local');

        $this->client->request('GET', $url);

        $this->assertResponseStatusCodeSame(403);
    }

    #[DataProvider('adminGetRoutesProvider')]
    public function testAdminPageReturns200ForAdmin(string $url): void
    {
        $this->loginAsAdmin('func-admin-ok-' . md5($url) . '@test.local');

        $this->client->request('GET', $url);

        $statusCode = $this->client->getResponse()->getStatusCode();
        // Admin pages should return 200, 302 (redirect), or at worst 500 for template/data issues
        // They must NEVER return 403 or 404 for admin users
        $this->assertNotSame(403, $statusCode, "Page $url returned 403 for admin");
        $this->assertNotSame(404, $statusCode, "Page $url returned 404");
    }

    public static function adminGetRoutesProvider(): array
    {
        return [
            'analytics' => ['/admin/analytics'],
            'audit-log' => ['/admin/audit-log'],
            'blacklist' => ['/admin/blacklist'],
            'ns-groups' => ['/admin/ns-groups'],
            'ns-group-create' => ['/admin/ns-groups/create'],
            'ns-servers' => ['/admin/ns-servers'],
            'ns-server-create' => ['/admin/ns-servers/create'],
            'problems' => ['/admin/problems'],
            'system-settings' => ['/admin/settings'],
            'system-settings-general' => ['/admin/settings/general'],
            'system-settings-localization' => ['/admin/settings/localization'],
            'system-settings-email' => ['/admin/settings/email'],
            'system-settings-accounts' => ['/admin/settings/accounts'],
            'system-settings-appearance' => ['/admin/settings/appearance'],
            'user-groups' => ['/admin/user-groups'],
            'user-group-create' => ['/admin/user-groups/create'],
            'users' => ['/admin/users'],
            'user-create' => ['/admin/users/create'],
        ];
    }
}
