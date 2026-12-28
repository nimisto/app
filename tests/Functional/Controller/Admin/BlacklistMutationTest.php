<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Admin;

use App\Service\PublicIdService;
use App\Tests\Functional\FunctionalTestCase;

/**
 * Functional coverage for the admin DNS-blacklist mutations (add / delete).
 * Exercises the real CSRF-protected POST flow and asserts the dns_blacklist
 * table state.
 */
class BlacklistMutationTest extends FunctionalTestCase
{
    private function pattern(string $suffix): string
    {
        // Lowercase + namespaced with the process token so concurrent runs and
        // tearDown never collide (domain_pattern is unique).
        return 'blk-' . self::testToken() . '-' . $suffix . '.example';
    }

    private function patternExists(string $pattern): bool
    {
        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM dns_blacklist WHERE domain_pattern = ?',
            [$pattern],
        );
    }

    private function tokenFromListPage(string $selector): string
    {
        $crawler = $this->client->request('GET', '/admin/blacklist');
        self::assertResponseIsSuccessful();

        $node = $crawler->filter($selector)->first();
        self::assertGreaterThan(0, $node->count(), "Token not found for {$selector}");

        return (string) $node->attr('value');
    }

    public function testStoreAddsBlacklistPattern(): void
    {
        $this->loginAsAdmin('func-blk-admin-add@test.local');
        $pattern = $this->pattern('add');

        $token = $this->tokenFromListPage('form[action$="/admin/blacklist"] input[name="_csrf_token"]');
        $this->client->request('POST', '/admin/blacklist', [
            '_csrf_token' => $token,
            'patterns' => $pattern,
            'reason' => 'functional test',
        ]);

        $this->assertResponseRedirects('/admin/blacklist');
        $this->assertTrue($this->patternExists($pattern), 'Pattern should be persisted');
    }

    public function testStoreWithoutValidCsrfDoesNotAdd(): void
    {
        $this->loginAsAdmin('func-blk-admin-nocsrf@test.local');
        $pattern = $this->pattern('nocsrf');

        $this->client->request('POST', '/admin/blacklist', [
            '_csrf_token' => 'invalid',
            'patterns' => $pattern,
        ]);

        $this->assertResponseRedirects('/admin/blacklist');
        $this->assertFalse($this->patternExists($pattern), 'Pattern must not be added without a valid CSRF token');
    }

    public function testStoreAddsMultiplePatternsOnePerLine(): void
    {
        $this->loginAsAdmin('func-blk-admin-bulk@test.local');
        $a = $this->pattern('bulk-a');
        $b = $this->pattern('bulk-b');

        $token = $this->tokenFromListPage('form[action$="/admin/blacklist"] input[name="_csrf_token"]');
        $this->client->request('POST', '/admin/blacklist', [
            '_csrf_token' => $token,
            'patterns' => $a . "\n" . $b,
        ]);

        $this->assertResponseRedirects('/admin/blacklist');
        $this->assertTrue($this->patternExists($a));
        $this->assertTrue($this->patternExists($b));
    }

    public function testDeleteRemovesPattern(): void
    {
        $this->loginAsAdmin('func-blk-admin-del@test.local');
        $pattern = $this->pattern('del');

        // Seed a pattern directly, then resolve its public id.
        $this->db->executeStatement(
            'INSERT INTO dns_blacklist (domain_pattern, reason, created_at) VALUES (?, ?, NOW())',
            [$pattern, 'seed'],
        );
        $id = (int) $this->db->lastInsertId();
        $publicId = static::getContainer()->get(PublicIdService::class)->encode('blacklist', $id);

        $token = $this->tokenFromListPage(
            sprintf('form[action$="/admin/blacklist/%s/delete"] input[name="_token"]', $publicId),
        );

        $this->client->request('POST', '/admin/blacklist/' . $publicId . '/delete', [
            '_token' => $token,
        ]);

        $this->assertResponseRedirects('/admin/blacklist');
        $this->assertFalse($this->patternExists($pattern), 'Pattern should be removed');
    }

    protected function tearDown(): void
    {
        // dns_blacklist rows are not user-owned; clean up by the process token.
        $this->db->executeStatement(
            'DELETE FROM dns_blacklist WHERE domain_pattern LIKE ?',
            ['blk-' . self::testToken() . '-%'],
        );

        parent::tearDown();
    }
}
