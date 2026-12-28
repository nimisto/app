<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\User;
use App\Repository\AuditLogRepository;
use App\Service\SettingsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Panel settings UI for the account activity feed (audit log): `/settings/activity`.
 * A regular user sees only their own entries; an admin can additionally search
 * and switch to an all-users view. Reads from the audit-log repository;
 * the page size comes from settings.
 *
 * @see \App\Repository\AuditLogRepository the audit-log queries
 */
class ActivityController extends AbstractController
{
    private const DEFAULT_PER_PAGE = 25;

    public function __construct(
        private AuditLogRepository $auditLogRepository,
        private SettingsService $settingsService,
    ) {
    }

    private function getPerPage(): int
    {
        return $this->settingsService->getInt('pagination.items_per_page', self::DEFAULT_PER_PAGE);
    }

    /**
     * Render one filtered, paginated page of the activity feed. Reads `page`,
     * `search`, `action`, `date_from`, `date_to`, `sort` and `user_filter` from
     * the query string. Authorization is data-scoped, not a hard gate: a
     * non-admin is forced to their own user id and the `search` filter is
     * cleared; only an admin may select the all-users view (`user_filter` other
     * than `mine`) and search. `sort` is constrained to newest/oldest.
     */
    #[Route('/settings/activity', name: 'settings_activity', methods: ['GET'])]
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $isAdmin = $this->isGranted('ROLE_ADMIN');

        $userFilter = $request->query->getString('user_filter', 'mine');
        if (!$isAdmin || $userFilter === 'mine') {
            $userId = $user->getId();
        } else {
            $userId = null;
        }

        $page = $request->query->getInt('page', 1);
        $search = $request->query->getString('search') ?: null;
        $action = $request->query->getString('action') ?: null;
        $dateFrom = $request->query->getString('date_from') ?: null;
        $dateTo = $request->query->getString('date_to') ?: null;
        $sort = $request->query->getString('sort', 'newest');

        if (!in_array($sort, ['newest', 'oldest'], true)) {
            $sort = 'newest';
        }

        // Search only available for admins
        if (!$isAdmin) {
            $search = null;
        }

        if ($page < 1) {
            $page = 1;
        }

        $total = $this->auditLogRepository->countFiltered($userId, $search, $action, $dateFrom, $dateTo);
        $totalPages = $total > 0 ? (int) ceil($total / $this->getPerPage()) : 1;

        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $logs = $this->auditLogRepository->findPaginated(
            $page,
            $this->getPerPage(),
            $userId,
            $search,
            $action,
            $dateFrom,
            $dateTo,
            $sort,
        );

        $actions = $this->auditLogRepository->getDistinctActions($userId);

        return $this->render('settings/activity.html.twig', [
            'is_admin' => $isAdmin,
            'user_filter' => $isAdmin ? $userFilter : 'mine',
            'logs' => $logs,
            'page' => $page,
            'total_pages' => $totalPages,
            'total' => $total,
            'actions' => $actions,
            'search' => $search ?? '',
            'action_filter' => $action ?? '',
            'date_from' => $dateFrom ?? '',
            'date_to' => $dateTo ?? '',
            'sort' => $sort,
        ]);
    }
}
