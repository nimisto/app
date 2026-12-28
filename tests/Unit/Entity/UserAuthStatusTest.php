<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * The blocked-status list is the single source of truth shared by the form,
 * API-key and compat authenticators.
 */
class UserAuthStatusTest extends TestCase
{
    public function testBlockedStatusesCannotAuthenticate(): void
    {
        foreach (User::BLOCKED_AUTH_STATUSES as $status) {
            $this->assertFalse(User::isAuthenticatableStatus($status), $status . ' must be blocked');
        }
    }

    public function testActiveAndPendingCanAuthenticate(): void
    {
        $this->assertTrue(User::isAuthenticatableStatus('active'));
        $this->assertTrue(User::isAuthenticatableStatus('pending'));
    }

    public function testCanAuthenticateReflectsStatus(): void
    {
        $base = [
            'id' => 1, 'uuid' => 'u', 'email' => 'a@b.c', 'password' => '',
            'name' => 'N', 'role' => 'user',
        ];

        $this->assertTrue(User::fromArray($base + ['status' => 'active'])->canAuthenticate());
        $this->assertFalse(User::fromArray($base + ['status' => 'suspended'])->canAuthenticate());
    }
}
