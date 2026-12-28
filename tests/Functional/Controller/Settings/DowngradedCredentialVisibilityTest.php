<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Settings;

use App\Entity\User;
use App\Tests\Functional\FunctionalTestCase;

/**
 * Losing `api_access` must not hide credentials the account already holds.
 *
 * Both settings pages used to replace their whole table with an empty
 * state as soon as the flag was absent, so a restricted account could neither see
 * nor remove a key or webhook it owned - while the row stayed in the database and
 * started working again the moment the feature returned. The
 * server never enforced that: only `create` is gated, revoke and delete are open.
 * It was purely a view decision.
 *
 * @see \App\Controller\Settings\ApiKeyController::revoke() ungated on purpose
 * @see \App\Controller\Settings\WebhookController::delete() ungated on purpose
 */
class DowngradedCredentialVisibilityTest extends FunctionalTestCase
{
    public function testAnApiKeyStaysVisibleAndRevocableAfterApiAccessIsRemoved(): void
    {
        $user = $this->loginAsNewUser('func-downgrade-key@test.local');
        $key = $this->createApiKey($user->getId());
        $this->withoutApiAccess($user);

        $crawler = $this->client->request('GET', '/settings/api-keys');
        $this->assertResponseIsSuccessful();

        $this->assertStringContainsString(
            substr($key, 0, 8),
            (string) $this->client->getResponse()->getContent(),
            'The key the account still owns must remain listed.',
        );
        $this->assertGreaterThan(
            0,
            $crawler->filter('form[action*="/revoke"]')->count(),
            'The owner must still be able to revoke it.',
        );
    }

    public function testTheApiKeyNoticeIsShownAlongsideTheList(): void
    {
        $user = $this->loginAsNewUser('func-downgrade-key-notice@test.local');
        $this->createApiKey($user->getId());
        $this->withoutApiAccess($user);

        $this->client->request('GET', '/settings/api-keys');

        $this->assertStringContainsString(
            'API access is not enabled for your account',
            (string) $this->client->getResponse()->getContent(),
        );
    }

    public function testAWebhookStaysVisibleAndDeletableAfterApiAccessIsRemoved(): void
    {
        $user = $this->loginAsNewUser('func-downgrade-webhook@test.local');
        $this->db->executeStatement(
            'INSERT INTO webhooks (user_id, url, events, secret_encrypted, secret_prefix, is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 1, NOW(), NOW())',
            [
                $user->getId(),
                'https://example.com/downgrade-hook',
                json_encode(['zone.created'], \JSON_THROW_ON_ERROR),
                'functest-not-a-real-secret',
                'whsec_fu',
            ],
        );
        $this->withoutApiAccess($user);

        $crawler = $this->client->request('GET', '/settings/webhooks');
        $this->assertResponseIsSuccessful();

        $this->assertStringContainsString(
            'https://example.com/downgrade-hook',
            (string) $this->client->getResponse()->getContent(),
            'The webhook the account still owns must remain listed.',
        );
        $this->assertGreaterThan(
            0,
            $crawler->filter('form[action*="/delete"]')->count(),
            'The owner must still be able to delete it.',
        );
    }

    public function testAnAccountWithNothingToShowStillGetsTheEmptyState(): void
    {
        $user = $this->loginAsNewUser('func-downgrade-empty@test.local');
        $this->withoutApiAccess($user);

        $this->client->request('GET', '/settings/api-keys');

        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('API access is not enabled for your account', $content);
        $this->assertStringNotContainsString('/revoke', $content);
    }

    /** Put the user in a group that grants no features at all. */
    private function withoutApiAccess(User $user): void
    {
        $this->givenGroupLimits($user->getId(), []);
    }

    protected function cleanupTestUsers(): void
    {
        $this->deleteTestRows('webhooks');
        parent::cleanupTestUsers();
    }
}
