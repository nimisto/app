<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Entity\User;
use App\Security\Voter\ZoneVoter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class ZoneVoterTest extends TestCase
{
    private ZoneVoter $voter;

    protected function setUp(): void
    {
        $this->voter = new ZoneVoter();
    }

    public function testAccessGrantedForZoneOwner(): void
    {
        $user = $this->createUser(5, 'user');
        $token = $this->createToken($user);
        $zone = ['user_id' => 5, 'status' => 'active'];

        $result = $this->voter->vote($token, $zone, [ZoneVoter::ACCESS]);

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $result);
    }

    public function testAccessDeniedForNonOwner(): void
    {
        $user = $this->createUser(5, 'user');
        $token = $this->createToken($user);
        $zone = ['user_id' => 99, 'status' => 'active'];

        $result = $this->voter->vote($token, $zone, [ZoneVoter::ACCESS]);

        $this->assertSame(VoterInterface::ACCESS_DENIED, $result);
    }

    public function testAccessGrantedForAdmin(): void
    {
        $user = $this->createUser(1, 'admin');
        $token = $this->createToken($user);
        $zone = ['user_id' => 99, 'status' => 'active'];

        $result = $this->voter->vote($token, $zone, [ZoneVoter::ACCESS]);

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $result);
    }

    public function testEditGrantedForOwnerWithActiveZone(): void
    {
        $user = $this->createUser(5, 'user');
        $token = $this->createToken($user);
        $zone = ['user_id' => 5, 'status' => 'active'];

        $result = $this->voter->vote($token, $zone, [ZoneVoter::EDIT]);

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $result);
    }

    public function testEditDeniedForOwnerWithSuspendedZone(): void
    {
        $user = $this->createUser(5, 'user');
        $token = $this->createToken($user);
        $zone = ['user_id' => 5, 'status' => 'suspended'];

        $result = $this->voter->vote($token, $zone, [ZoneVoter::EDIT]);

        $this->assertSame(VoterInterface::ACCESS_DENIED, $result);
    }

    public function testEditGrantedForAdminEvenOnSuspendedZone(): void
    {
        $user = $this->createUser(1, 'admin');
        $token = $this->createToken($user);
        $zone = ['user_id' => 99, 'status' => 'suspended'];

        $result = $this->voter->vote($token, $zone, [ZoneVoter::EDIT]);

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $result);
    }

    public function testAbstainsForUnsupportedAttribute(): void
    {
        $user = $this->createUser(5, 'user');
        $token = $this->createToken($user);
        $zone = ['user_id' => 5, 'status' => 'active'];

        $result = $this->voter->vote($token, $zone, ['ZONE_DELETE']);

        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $result);
    }

    public function testAbstainsForInvalidSubject(): void
    {
        $user = $this->createUser(5, 'user');
        $token = $this->createToken($user);

        $result = $this->voter->vote($token, 'not_an_array', [ZoneVoter::ACCESS]);

        $this->assertSame(VoterInterface::ACCESS_ABSTAIN, $result);
    }

    public function testDeniedForNonUserToken(): void
    {
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn(null);
        $zone = ['user_id' => 5, 'status' => 'active'];

        $result = $this->voter->vote($token, $zone, [ZoneVoter::ACCESS]);

        $this->assertSame(VoterInterface::ACCESS_DENIED, $result);
    }

    private function createUser(int $id, string $role): User
    {
        return User::fromArray([
            'id' => $id, 'uuid' => 'uuid-' . $id, 'email' => "user{$id}@test.com",
            'password' => 'hash', 'name' => 'User', 'role' => $role, 'status' => 'active',
        ]);
    }

    private function createToken(User $user): TokenInterface
    {
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($user);
        $token->method('getRoleNames')->willReturn($user->getRoles());

        return $token;
    }
}
