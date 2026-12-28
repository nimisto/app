<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\User;
use App\Service\NotificationService;
use App\Service\PublicIdService;
use App\Service\SettingsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Panel UI for in-app notifications: `/settings/notifications` paginated list
 * plus mark-one-read and mark-all-read. Every action is scoped to the current
 * user.
 *
 * @see NotificationService read/count/mark-read operations
 */
class NotificationController extends AbstractController
{
    private const DEFAULT_PER_PAGE = 25;

    public function __construct(
        private NotificationService $notificationService,
        private PublicIdService $publicIdService,
        private SettingsService $settingsService,
    ) {
    }

    /** Paginated notification feed (`page` query param, clamped to range). */
    #[Route('/settings/notifications', name: 'notification_list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $page = max(1, $request->query->getInt('page', 1));
        $perPage = $this->settingsService->getInt('pagination.items_per_page', self::DEFAULT_PER_PAGE);
        $total = $this->notificationService->countByUser($user->getId());
        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $notifications = $this->notificationService->getNotificationsForUser($user->getId(), $perPage, $offset);

        return $this->render('settings/notifications.html.twig', [
            'notifications' => $notifications,
            'page' => $page,
            'total_pages' => $totalPages,
            'total_records' => $total,
        ]);
    }

    /** Mark all of the user's notifications read (CSRF token `notification_read_all`). */
    #[Route('/settings/notifications/read-all', name: 'notification_read_all', methods: ['POST'])]
    public function readAll(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('notification_read_all', $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('notification_list');
        }

        $this->notificationService->markAllRead($user->getId());
        $this->addFlash('success', 'notification.all_read');

        return $this->redirectToRoute('notification_list');
    }

    /**
     * Mark one notification read (CSRF token `notification_read_{publicId}`);
     * the owner-scoped repository write is a no-op if it is not the caller's.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException when the public id is undecodable
     */
    #[Route('/settings/notifications/{publicId}/read', name: 'notification_read', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function read(string $publicId, Request $request): Response
    {
        $id = $this->publicIdService->decode('notification', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('notification_read_' . $publicId, $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('notification_list');
        }

        $this->notificationService->markRead($id, $user->getId());

        return $this->redirectToRoute('notification_list');
    }
}
