<?php

declare(strict_types=1);

namespace App\Controller\Dashboard;

use App\Repository\AnalyticsRepository;
use App\Repository\DnsProblemRepository;
use App\Repository\NsServerRepository;
use App\Service\NetworkBindingService;
use App\Service\SettingsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Post-login landing and the admin dashboard. `/` leads to the login page, or to the
 * zone list of a signed-in user; `/dashboard` is the
 * admin analytics overview (totals, a user-growth chart, recent sign-ups,
 * action items, a scheduled-health summary, and a "System & infrastructure"
 * panel: deployment facts and host network binding).
 * Non-admins hitting `/dashboard` are sent to their zone list, so it is
 * effectively the admin home.
 *
 * @see \App\Repository\AnalyticsRepository dashboard metrics
 * @see \App\Service\NetworkBindingService read-only host DNS/panel IP binding
 */
class DashboardController extends AbstractController
{
    public function __construct(
        private AnalyticsRepository $analyticsRepository,
        private NsServerRepository $nsServerRepository,
        private DnsProblemRepository $dnsProblemRepository,
        private NetworkBindingService $networkBindingService,
        private SettingsService $settingsService,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    /** Send the site root to the login page, or to the zone list when signed in. */
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function home(): RedirectResponse
    {
        return $this->redirectToRoute($this->getUser() !== null ? 'zone_list' : 'app_login');
    }

    /**
     * The admin dashboard: analytics and the health overview. Non-admins are
     * redirected to their zone list.
     */
    #[Route('/dashboard', name: 'app_dashboard', methods: ['GET'])]
    public function index(): Response
    {
        if (!$this->isGranted('ROLE_ADMIN')) {
            return $this->redirectToRoute('zone_list');
        }

        return $this->render('dashboard/index.html.twig', [
            'totals' => $this->analyticsRepository->getTotals(),
            'user_growth' => json_encode($this->analyticsRepository->getUserGrowthByMonth(12), \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_HEX_QUOT | \JSON_HEX_APOS),
            'recent_signups' => $this->analyticsRepository->getRecentSignups(5),
            'action_items' => $this->analyticsRepository->getActionItems(),
            'health_overview' => $this->buildHealthOverview(),
            'system' => $this->buildSystemOverview(),
        ]);
    }

    /**
     * Deployment and runtime facts for the dashboard "System & infrastructure"
     * section: app version (from the VERSION file at project root), environment,
     * site domain, enabled-locale count and the host network
     * binding.
     * Operator-only; assembled only in the admin branch of index().
     *
     * @return array{
     *     version: string,
     *     environment: string,
     *     domain: string,
     *     locales: int,
     *     network: array{
     *         dns: array{addresses: list<string>, all_interfaces: bool},
     *         panel: array{addresses: list<string>, all_interfaces: bool},
     *         separated: bool,
     *         shared: bool
     *     }
     * }
     */
    private function buildSystemOverview(): array
    {
        $versionRaw = @file_get_contents($this->projectDir . '/VERSION');

        return [
            'version' => $versionRaw !== false ? trim($versionRaw) : '',
            'environment' => $this->environment,
            'domain' => $this->settingsService->getSiteDomain(),
            'locales' => count($this->settingsService->getEnabledLanguages()),
            'network' => $this->networkBindingService->getBindings(),
        ];
    }

    /**
     * Status of the scheduled health checks, for the dashboard overview.
     *
     * @return array<string, array{problems: int, route: string}>
     */
    private function buildHealthOverview(): array
    {
        return [
            'ns' => [
                'problems' => $this->nsServerRepository->countActiveByHealth('error'),
                'route' => 'admin_ns_server_list',
            ],
            'dns' => [
                'problems' => $this->dnsProblemRepository->countUnresolved(),
                'route' => 'admin_problem_list',
            ],
        ];
    }
}
