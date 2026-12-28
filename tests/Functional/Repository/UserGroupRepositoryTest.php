<?php

declare(strict_types=1);

namespace App\Tests\Functional\Repository;

use App\Repository\UserGroupRepository;
use App\Tests\Functional\FunctionalTestCase;

/**
 * The members of a user group against the real database.
 */
class UserGroupRepositoryTest extends FunctionalTestCase
{
    public function testADeletedAccountIsNoMemberOfItsGroup(): void
    {
        $repository = static::getContainer()->get(UserGroupRepository::class);
        $user = $this->createTestUser('group-members@test.local');
        $groupId = $this->givenGroupLimits($user->getId());

        self::assertSame(1, $repository->countUsers($groupId));
        self::assertCount(1, $repository->findUsersByGroupId($groupId));

        $this->db->update('users', ['status' => 'suspended'], ['id' => $user->getId()]);
        self::assertSame(1, $repository->countUsers($groupId));

        $this->db->update('users', ['status' => 'deleted'], ['id' => $user->getId()]);
        self::assertSame(0, $repository->countUsers($groupId));
        self::assertSame([], $repository->findUsersByGroupId($groupId));
    }
}
