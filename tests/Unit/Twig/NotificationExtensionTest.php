<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Entity\User;
use App\Service\NotificationService;
use App\Twig\NotificationExtension;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

class NotificationExtensionTest extends TestCase
{
    private NotificationService&MockObject $notificationService;
    private Security&MockObject $security;

    protected function setUp(): void
    {
        $this->notificationService = $this->createMock(NotificationService::class);
        $this->security = $this->createMock(Security::class);
    }

    public function testGetUnreadNotificationCountReturnsCountForAuthUser(): void
    {
        $user = User::fromArray([
            'id' => 5, 'uuid' => 'u', 'email' => 'a@b.com',
            'password' => 'h', 'name' => 'T', 'role' => 'user', 'status' => 'active',
        ]);
        $this->security->method('getUser')->willReturn($user);
        $this->notificationService->expects($this->once())->method('countUnread')->with(5)->willReturn(3);

        $extension = new NotificationExtension($this->notificationService, $this->security);

        $this->assertSame(3, $extension->getUnreadNotificationCount());
    }

    public function testGetUnreadNotificationCountReturnsZeroForGuest(): void
    {
        $this->security->method('getUser')->willReturn(null);

        $extension = new NotificationExtension($this->notificationService, $this->security);

        $this->assertSame(0, $extension->getUnreadNotificationCount());
    }

    public function testGetFunctionsRegistersUnreadCount(): void
    {
        $extension = new NotificationExtension($this->notificationService, $this->security);

        $functions = $extension->getFunctions();
        $names = array_map(fn($f) => $f->getName(), $functions);

        $this->assertContains('unread_notification_count', $names);
    }
}
