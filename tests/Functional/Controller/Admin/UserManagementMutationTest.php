<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Admin;

use App\Tests\Functional\FunctionalTestCase;

/**
 * Functional coverage for admin user-management mutations (suspend / resume /
 * update). These exercise the real CSRF-protected POST flow and assert the
 * resulting state change in the database, not just access guards.
 */
class UserManagementMutationTest extends FunctionalTestCase
{
    private function statusOf(string $uuid): ?string
    {
        $value = $this->db->fetchOne('SELECT status FROM users WHERE uuid = ?', [$uuid]);

        return $value === false ? null : (string) $value;
    }

    private function nameOf(string $uuid): string
    {
        return (string) $this->db->fetchOne('SELECT name FROM users WHERE uuid = ?', [$uuid]);
    }

    /**
     * Extract a CSRF token from a rendered form on the user edit page so it is
     * tied to the test client's session. $actionSuffix matches the form action
     * (e.g. "/suspend"); for the main edit form pass null and a field name.
     */
    private function tokenFromEditPage(string $uuid, ?string $actionSuffix, string $field = '_token'): string
    {
        $crawler = $this->client->request('GET', '/admin/users/' . $uuid . '/edit');
        self::assertResponseIsSuccessful();

        $selector = $actionSuffix !== null
            ? sprintf('form[action$="%s"] input[name="%s"]', $actionSuffix, $field)
            : sprintf('input[name="%s"]', $field);

        $node = $crawler->filter($selector)->first();
        self::assertGreaterThan(0, $node->count(), "Token field {$field} not found for {$selector}");

        return (string) $node->attr('value');
    }

    public function testSuspendUserChangesStatusToSuspended(): void
    {
        $this->loginAsAdmin('func-mut-admin-suspend@test.local');
        $uuid = $this->createTestUser('func-mut-target-suspend@test.local')->getUuid();

        $this->assertSame('active', $this->statusOf($uuid));

        $token = $this->tokenFromEditPage($uuid, '/suspend');
        $this->client->request('POST', '/admin/users/' . $uuid . '/suspend', [
            '_token' => $token,
            'reason' => 'abuse',
        ]);

        $this->assertResponseRedirects();
        $this->assertSame('suspended', $this->statusOf($uuid));
    }

    public function testResumeUserRestoresActiveStatus(): void
    {
        $this->loginAsAdmin('func-mut-admin-resume@test.local');
        $uuid = $this->createTestUser('func-mut-target-resume@test.local', 'user', 'suspended')->getUuid();

        $token = $this->tokenFromEditPage($uuid, '/resume');
        $this->client->request('POST', '/admin/users/' . $uuid . '/resume', [
            '_token' => $token,
        ]);

        $this->assertResponseRedirects();
        $this->assertSame('active', $this->statusOf($uuid));
    }

    public function testUpdateUserChangesName(): void
    {
        $this->loginAsAdmin('func-mut-admin-update@test.local');
        $target = $this->createTestUser('func-mut-target-update@test.local');
        $uuid = $target->getUuid();
        $groupId = (string) $this->db->fetchOne('SELECT user_group_id FROM users WHERE uuid = ?', [$uuid]);

        $token = $this->tokenFromEditPage($uuid, null, '_csrf_token');
        $this->client->request('POST', '/admin/users/' . $uuid, [
            '_csrf_token' => $token,
            'name' => 'Renamed Admin Target',
            'email' => $target->getEmail(),
            'user_group_id' => $groupId,
        ]);

        $this->assertResponseRedirects();
        $this->assertSame('Renamed Admin Target', $this->nameOf($uuid));
    }

    public function testSuspendWithoutValidCsrfDoesNotChangeStatus(): void
    {
        $this->loginAsAdmin('func-mut-admin-nocsrf@test.local');
        $uuid = $this->createTestUser('func-mut-target-nocsrf@test.local')->getUuid();

        $this->client->request('POST', '/admin/users/' . $uuid . '/suspend', [
            '_token' => 'definitely-not-valid',
            'reason' => 'x',
        ]);

        $this->assertResponseRedirects();
        $this->assertSame('active', $this->statusOf($uuid), 'Status must not change without a valid CSRF token');
    }

    public function testAdminCannotSuspendOwnAccount(): void
    {
        $admin = $this->loginAsAdmin('func-mut-admin-self@test.local');
        $uuid = $admin->getUuid();

        // The admin's own edit page intentionally hides the suspend form, so we
        // borrow a well-formed token from another active user's page. The
        // controller checks the self-guard before CSRF, so it is the self-guard
        // (not the token) that blocks suspending one's own account.
        $otherUuid = $this->createTestUser('func-mut-other-self@test.local')->getUuid();
        $token = $this->tokenFromEditPage($otherUuid, '/suspend');

        $this->client->request('POST', '/admin/users/' . $uuid . '/suspend', [
            '_token' => $token,
            'reason' => 'self',
        ]);

        $this->assertResponseRedirects();
        $this->assertSame('active', $this->statusOf($uuid), 'Admin must not be able to suspend themselves');
    }
}
