<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Legacy redirect shim for the admin landing routes. `/admin`, `/admin/`, and
 * `/admin/analytics` all 302 to the operator dashboard (`app_dashboard`),
 * where the real analytics live (see DashboardController, #6, fed by
 * AnalyticsRepository). Operator-only: gated by the `^/admin` firewall rule
 * (security.yaml) plus this class-level `ROLE_ADMIN` check; these are panel
 * screens, never client-facing.
 *
 * @see \App\Controller\Dashboard\DashboardController the actual analytics screen
 */
#[IsGranted('ROLE_ADMIN')]
class AnalyticsController extends AbstractController
{
    /** Redirect every admin-landing alias to the operator dashboard. */
    #[Route('/admin', name: 'admin_index', methods: ['GET'])]
    #[Route('/admin/', name: 'admin_index_slash', methods: ['GET'])]
    #[Route('/admin/analytics', name: 'admin_analytics', methods: ['GET'])]
    public function redirectToDashboard(): RedirectResponse
    {
        return $this->redirectToRoute('app_dashboard');
    }
}
