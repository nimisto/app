<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\NotificationRepository;
use App\Repository\UserRepository;
use App\Service\NotificationService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class NotificationServiceTest extends TestCase
{
    private NotificationRepository&MockObject $notificationRepo;
    private UserRepository&MockObject $userRepo;
    private NotificationService $service;

    protected function setUp(): void
    {
        $this->notificationRepo = $this->createMock(NotificationRepository::class);
        $this->userRepo = $this->createMock(UserRepository::class);

        $this->service = new NotificationService($this->notificationRepo, $this->userRepo);
    }

    public function testNotifyCreatesRecord(): void
    {
        $this->notificationRepo->expects($this->once())->method('create')
            ->with($this->callback(fn(array $d) =>
                $d['user_id'] === 5 && $d['type'] === 'account' && $d['title'] === 'Test'
            ))
            ->willReturn(100);

        $id = $this->service->notify(5, 'account', 'Test', 'Message');

        $this->assertSame(100, $id);
    }

    public function testNotifyAdminsSendsToAllAdmins(): void
    {
        $this->userRepo->method('findAdminIds')->willReturn([1, 2, 3]);

        $this->notificationRepo->expects($this->exactly(3))->method('create')
            ->willReturnOnConsecutiveCalls(10, 11, 12);

        $this->service->notifyAdmins('account', 'Admin Alert', 'Something happened');
    }

    public function testNotifyAdminsDoesNothingWhenNoAdmins(): void
    {
        $this->userRepo->method('findAdminIds')->willReturn([]);

        $this->notificationRepo->expects($this->never())->method('create');

        $this->service->notifyAdmins('account', 'Alert', 'Message');
    }

    public function testCountUnread(): void
    {
        $this->notificationRepo->expects($this->once())->method('countUnreadByUserId')->with(5)->willReturn(3);

        $this->assertSame(3, $this->service->countUnread(5));
    }

    public function testMarkRead(): void
    {
        $this->notificationRepo->expects($this->once())->method('markRead')->with(10, 5);

        $this->service->markRead(10, 5);
    }

    public function testMarkAllRead(): void
    {
        $this->notificationRepo->expects($this->once())->method('markAllReadForUser')->with(5);

        $this->service->markAllRead(5);
    }

    public function testGetNotificationsForUser(): void
    {
        $notifications = [['id' => 1, 'title' => 'Test']];
        $this->notificationRepo->expects($this->once())->method('findByUserId')->with(5, 50, 0)->willReturn($notifications);

        $this->assertSame($notifications, $this->service->getNotificationsForUser(5));
    }

    public function testCountByUser(): void
    {
        $this->notificationRepo->expects($this->once())->method('countByUserId')->with(5)->willReturn(10);

        $this->assertSame(10, $this->service->countByUser(5));
    }
}
