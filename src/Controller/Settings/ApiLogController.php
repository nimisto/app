<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\User;
use App\Repository\ApiRequestLogRepository;
use App\Service\SettingsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Panel UI for the API request log: `GET /settings/api-logs`. Reads
 * {@see ApiRequestLogRepository} with method/status/date filters. Authorization is
 * **data-scoping, not a hard gate**: a non-admin is forced to their own user id
 * (the `user_filter` param is honoured only for admins, who may also view all
 * users), so the controller throws no framework exception. Page size comes from
 * {@see SettingsService}.
 *
 * @see ApiRequestLogRepository log reads + filters
 */
class ApiLogController extends AbstractController
{
    private const DEFAULT_PER_PAGE = 25;

    public function __construct(
        private ApiRequestLogRepository $apiRequestLogRepository,
        private SettingsService $settingsService,
    ) {
    }

    /**
     * Render a filtered, paginated log page. Filters (`method`, `status_code`,
     * `date_from`/`date_to`, `sort`) are sanitised to known values; a non-admin is
     * scoped to their own entries regardless of `user_filter`.
     */
    #[Route('/settings/api-logs', name: 'settings_api_logs', methods: ['GET'])]
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $isAdmin = $this->isGranted('ROLE_ADMIN');

        // Admin: filter by user or show all; regular user: own logs only
        $userFilter = $request->query->getString('user_filter', 'mine');
        if (!$isAdmin || $userFilter === 'mine') {
            $userId = $user->getId();
        } else {
            $userId = null;
        }

        $page = $request->query->getInt('page', 1);
        $method = $request->query->getString('method') ?: null;
        $statusCode = $request->query->getInt('status_code') ?: null;
        $dateFrom = $request->query->getString('date_from') ?: null;
        $dateTo = $request->query->getString('date_to') ?: null;
        $sort = $request->query->getString('sort', 'newest');

        if (!in_array($sort, ['newest', 'oldest'], true)) {
            $sort = 'newest';
        }

        if ($method !== null && !in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $method = null;
        }

        if ($page < 1) {
            $page = 1;
        }

        $perPage = $this->settingsService->getInt('pagination.items_per_page', self::DEFAULT_PER_PAGE);

        $total = $this->apiRequestLogRepository->countFiltered(
            $userId,
            null,
            $method,
            $statusCode,
            null,
            $dateFrom,
            $dateTo,
        );
        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;

        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $logs = $this->apiRequestLogRepository->findPaginated(
            $page,
            $perPage,
            $userId,
            null,
            $method,
            $statusCode,
            null,
            $dateFrom,
            $dateTo,
            $sort === 'oldest',
        );

        return $this->render('settings/api_logs.html.twig', [
            'is_admin' => $isAdmin,
            'user_filter' => $isAdmin ? $userFilter : 'mine',
            'logs' => $logs,
            'page' => $page,
            'total_pages' => $totalPages,
            'total' => $total,
            'method_filter' => $method ?? '',
            'status_filter' => $statusCode ?? '',
            'date_from' => $dateFrom ?? '',
            'date_to' => $dateTo ?? '',
            'sort' => $sort,
        ]);
    }
}
