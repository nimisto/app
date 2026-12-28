<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Admin;

use App\Service\UserGroupService;
use App\Tests\Functional\FunctionalTestCase;

/**
 * The limits and features of a user group, from the admin form to the check that
 * reads them.
 *
 * @see \App\Controller\Admin\UserGroupController
 * @see \App\Service\UserGroupService
 */
class UserGroupLimitsTest extends FunctionalTestCase
{
    public function testSavedLimitsApplyToTheMembers(): void
    {
        $member = $this->createTestUser('group-limits-member@test.local');
        $groupId = $this->givenGroupLimits($member->getId());

        $this->submit($groupId, ['max_domains' => '3', 'max_records' => '', 'api_rate_limit' => '120', 'features' => ['dnssec']]);
        $this->assertResponseRedirects();

        $groups = static::getContainer()->get(UserGroupService::class);
        $this->assertSame(3, $groups->getMaxDomains($member->getId()));
        $this->assertNull($groups->getMaxRecords($member->getId()));
        $this->assertSame(120, $groups->getApiRateLimit($member->getId()));
        $this->assertTrue($groups->hasFeature($member->getId(), 'dnssec'));
        $this->assertFalse($groups->hasFeature($member->getId(), 'api_access'));
    }

    public function testNoCheckedFeatureMeansNoneAndEveryCheckedMeansUnrestricted(): void
    {
        $member = $this->createTestUser('group-limits-features@test.local');
        $groupId = $this->givenGroupLimits($member->getId());

        $this->submit($groupId, []);
        $this->assertSame('[]', $this->db->fetchOne('SELECT features FROM user_groups WHERE id = ?', [$groupId]));

        $this->submit($groupId, ['features' => UserGroupService::FEATURES]);
        $this->assertNull($this->db->fetchOne('SELECT features FROM user_groups WHERE id = ?', [$groupId]));
    }

    public function testAnInvalidLimitIsRefusedAndNothingIsSaved(): void
    {
        $member = $this->createTestUser('group-limits-invalid@test.local');
        $groupId = $this->givenGroupLimits($member->getId(), maxDomains: 7);

        $this->submit($groupId, ['max_domains' => '0']);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('leave the field empty for unlimited', (string) $this->client->getResponse()->getContent());
        $this->assertSame(7, (int) $this->db->fetchOne('SELECT max_domains FROM user_groups WHERE id = ?', [$groupId]));
    }

    public function testTheUserFormPreselectsTheDefaultGroup(): void
    {
        $this->loginAsAdmin('group-limits-userform@test.local');
        $crawler = $this->client->request('GET', '/admin/users/create');

        $this->assertResponseIsSuccessful();
        $this->assertSame(
            (string) $this->db->fetchOne('SELECT id FROM user_groups WHERE is_default = 1'),
            $crawler->filter('input[name="user_group_id"]')->attr('value'),
        );
    }

    /**
     * Post the edit form of a group as an administrator.
     *
     * @param array<string, mixed> $fields
     */
    private function submit(int $groupId, array $fields): void
    {
        static $admins = 0;
        $this->loginAsAdmin('group-limits-admin' . ++$admins . '@test.local');
        $slug = (string) $this->db->fetchOne('SELECT slug FROM user_groups WHERE id = ?', [$groupId]);
        $crawler = $this->client->request('GET', '/admin/user-groups/' . $slug . '/edit');
        $this->assertResponseIsSuccessful();

        $this->client->request('POST', '/admin/user-groups/' . $slug, $fields + [
            '_csrf_token' => (string) $crawler->filter('input[name="_csrf_token"]')->attr('value'),
            'name' => 'Functional Test Limits',
            'slug' => $slug,
            'is_active' => '1',
        ]);
    }
}
