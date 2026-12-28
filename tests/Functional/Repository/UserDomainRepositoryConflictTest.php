<?php

declare(strict_types=1);

namespace App\Tests\Functional\Repository;

use App\Repository\UserDomainRepository;
use App\Tests\Functional\FunctionalTestCase;

/**
 * Exercises UserDomainRepository::findCrossUserConflict() against the real
 * database: the cross-user parent/child overlap guard that blocks one customer
 * from creating a subdomain (or parent) of another customer's zone.
 */
class UserDomainRepositoryConflictTest extends FunctionalTestCase
{
    private UserDomainRepository $repo;
    private string $suffix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = static::getContainer()->get(UserDomainRepository::class);
        // Per-process unique, collision-free apex under the reserved .example TLD.
        $this->suffix = self::testToken() . '.example';
    }

    private function insertZone(int $userId, string $domainName): void
    {
        $this->db->executeStatement(
            'INSERT INTO user_domains (user_id, domain_name, ns_group_id, type, status, sync_status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$userId, $domainName, $this->nsGroupId(), 'master', 'active', 'pending'],
        );
    }

    public function testAZoneBeingDeletedIsNotPublishedAgain(): void
    {
        $user = $this->createTestUser('sync-owner@test.local');
        $this->insertZone($user->getId(), 'stays-' . $this->suffix);
        $this->insertZone($user->getId(), 'leaves-' . $this->suffix);
        $this->db->update('user_domains', ['status' => 'pending_delete'], ['domain_name' => 'leaves-' . $this->suffix]);

        $names = array_column($this->repo->findPendingSync(100000), 'domain_name');

        self::assertContains('stays-' . $this->suffix, $names);
        self::assertNotContains('leaves-' . $this->suffix, $names);
    }

    public function testASyncThatDiedIsPickedUpAgain(): void
    {
        $user = $this->createTestUser('sync-owner@test.local');
        foreach (['running-' => 'UTC_TIMESTAMP()', 'dead-' => 'UTC_TIMESTAMP() - INTERVAL 11 MINUTE'] as $prefix => $since) {
            $this->insertZone($user->getId(), $prefix . $this->suffix);
            $this->db->executeStatement(
                "UPDATE user_domains SET sync_status = 'syncing', updated_at = $since WHERE domain_name = ?",
                [$prefix . $this->suffix],
            );
        }

        $names = array_column($this->repo->findPendingSync(100000), 'domain_name');

        self::assertContains('dead-' . $this->suffix, $names);
        self::assertNotContains('running-' . $this->suffix, $names);
    }

    public function testDetectsSubdomainOfAnotherUsersZone(): void
    {
        $owner = $this->createTestUser('conflict-owner@test.local');
        $other = $this->createTestUser('conflict-other@test.local');
        $parent = 'parent-' . $this->suffix;
        $this->insertZone($owner->getId(), $parent);

        // The other user tries to create a subdomain of the owner's zone.
        $conflict = $this->repo->findCrossUserConflict('sub.' . $parent, $other->getId());

        self::assertNotNull($conflict);
        self::assertSame($parent, $conflict['domain_name']);
        self::assertSame($owner->getId(), $conflict['user_id']);
    }

    public function testDetectsParentOfAnotherUsersZone(): void
    {
        $owner = $this->createTestUser('conflict-owner@test.local');
        $other = $this->createTestUser('conflict-other@test.local');
        $child = 'child.apex-' . $this->suffix;
        $this->insertZone($owner->getId(), $child);

        // The other user tries to create the parent of the owner's subdomain zone.
        $conflict = $this->repo->findCrossUserConflict('apex-' . $this->suffix, $other->getId());

        self::assertNotNull($conflict);
        self::assertSame($child, $conflict['domain_name']);
    }

    public function testAllowsSameUserOverlap(): void
    {
        $owner = $this->createTestUser('conflict-owner@test.local');
        $parent = 'self-' . $this->suffix;
        $this->insertZone($owner->getId(), $parent);

        // The same user may hold both a zone and a subdomain zone.
        self::assertNull($this->repo->findCrossUserConflict('sub.' . $parent, $owner->getId()));
    }

    public function testIgnoresUnrelatedDomain(): void
    {
        $owner = $this->createTestUser('conflict-owner@test.local');
        $other = $this->createTestUser('conflict-other@test.local');
        $this->insertZone($owner->getId(), 'unrelated-' . $this->suffix);

        self::assertNull($this->repo->findCrossUserConflict('totally-different-' . $this->suffix, $other->getId()));
    }

    public function testDoesNotMatchLabelSuffixWithoutDotBoundary(): void
    {
        $owner = $this->createTestUser('conflict-owner@test.local');
        $other = $this->createTestUser('conflict-other@test.local');
        // Owner holds "boundary-<suffix>"; "xboundary-<suffix>" only shares a
        // suffix string, not a DNS label boundary, so it must NOT conflict.
        $this->insertZone($owner->getId(), 'boundary-' . $this->suffix);

        self::assertNull($this->repo->findCrossUserConflict('xboundary-' . $this->suffix, $other->getId()));
    }
}
