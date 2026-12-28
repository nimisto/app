<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\Entity\User;
use App\EventSubscriber\SwitchUserSubscriber;
use App\Service\AuditLogService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;

class SwitchUserSubscriberTest extends TestCase
{
    private AuditLogService&MockObject $auditLogService;
    private SwitchUserSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->auditLogService = $this->createMock(AuditLogService::class);

        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturnCallback(static fn (CsrfToken $t): bool => $t->getValue() === 'good');

        $this->subscriber = new SwitchUserSubscriber(
            $this->auditLogService,
            new NullLogger(),
            $csrf,
        );
    }

    public function testLogsImpersonationStart(): void
    {
        $targetUser = User::fromArray([
            'id' => 5, 'uuid' => 'uuid', 'email' => 'target@test.com',
            'password' => 'hash', 'name' => 'Target', 'role' => 'user', 'status' => 'active',
        ]);

        $this->auditLogService->expects($this->once())->method('logAction')
            ->with('admin.switch_user.start', $this->anything(), $this->anything(), $this->anything());

        $request = Request::create('/admin/users/impersonate', 'POST', ['_switch_user' => 'target@test.com', '_token' => 'good']);
        $event = new SwitchUserEvent($request, $targetUser, $this->switchToken($targetUser));

        $this->subscriber->onSwitchUser($event);
    }

    public function testALinkCannotStartIt(): void
    {
        $user = User::fromArray(['id' => 5, 'uuid' => 'uuid', 'email' => 't@test.com', 'password' => 'hash', 'name' => 'T', 'role' => 'user', 'status' => 'active']);
        $this->auditLogService->expects($this->never())->method('logAction');
        $this->expectException(AccessDeniedException::class);

        $this->subscriber->onSwitchUser(new SwitchUserEvent(Request::create('/dashboard?_switch_user=t@test.com&_token=good'), $user, $this->switchToken($user)));
    }

    public function testAnotherAdministratorIsRefused(): void
    {
        $admin = User::fromArray(['id' => 5, 'uuid' => 'uuid', 'email' => 't@test.com', 'password' => 'hash', 'name' => 'T', 'role' => 'admin', 'status' => 'active']);
        $this->expectException(AccessDeniedException::class);

        $this->subscriber->onSwitchUser(new SwitchUserEvent(Request::create('/admin/users/impersonate', 'POST', ['_token' => 'good']), $admin, $this->switchToken($admin)));
    }

    private function switchToken(User $user): SwitchUserToken
    {
        return new SwitchUserToken($user, 'main', $user->getRoles(), new UsernamePasswordToken($user, 'main', ['ROLE_ADMIN']));
    }

    public function testLogsImpersonationExit(): void
    {
        $originalUser = User::fromArray([
            'id' => 1, 'uuid' => 'uuid', 'email' => 'admin@test.com',
            'password' => 'hash', 'name' => 'Admin', 'role' => 'admin', 'status' => 'active',
        ]);

        $this->auditLogService->expects($this->once())->method('logAction')
            ->with('admin.switch_user.exit', $this->anything(), $this->anything(), $this->anything());

        $request = Request::create('/dashboard?_switch_user=_exit');
        $event = new SwitchUserEvent($request, $originalUser);

        $this->subscriber->onSwitchUser($event);
    }
}
