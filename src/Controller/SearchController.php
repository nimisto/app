<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\UserDomainRepository;
use App\Service\PublicIdService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Backs the panel header's global search box: the single `/search` AJAX endpoint
 * (JSON) for any logged-in user. Combines two result sources – the user's own
 * zones (matched via UserDomainRepository) and a static list of quick-navigation
 * targets filtered by the caller's granted roles.
 *
 * @see \App\Repository\UserDomainRepository per-user zone lookup
 * @see \App\Service\PublicIdService opaque public-id encode for the result links
 */
class SearchController extends AbstractController
{
    public function __construct(
        private UserDomainRepository $userDomainRepository,
        private TranslatorInterface $translator,
        private PublicIdService $publicIdService,
    ) {
    }

    /**
     * Combined zone + navigation search. Reads the `q` query param; queries under
     * 2 characters return an empty result set. Responds with up to 15 results as
     * JSON (`{results: [...]}`), each carrying a `type`, label, description and a
     * panel URL.
     */
    #[Route('/search', name: 'app_search', methods: ['GET'])]
    public function search(Request $request): JsonResponse
    {
        $query = trim($request->query->getString('q', ''));

        if (mb_strlen($query) < 2) {
            return $this->json(['results' => []]);
        }

        /** @var User $user */
        $user = $this->getUser();
        $results = [];

        // Search zones
        $zones = $this->userDomainRepository->searchByDomain($user->getId(), $query, 10);
        foreach ($zones as $zone) {
            $results[] = [
                'type' => 'zone',
                'label' => $zone['domain_name'],
                'description' => $this->translator->trans('zone.type_' . $zone['type']) . ' – ' . $this->translator->trans('status.' . $zone['status']),
                'url' => $this->generateUrl('zone_show', ['publicId' => $this->publicIdService->encode('zone', (int) $zone['id'])]),
            ];
        }

        // Quick navigation items matching query
        $navItems = $this->getNavigationItems();
        $lowerQuery = mb_strtolower($query);
        foreach ($navItems as $item) {
            if (mb_strpos(mb_strtolower($item['label']), $lowerQuery) !== false
                || mb_strpos(mb_strtolower($item['keywords']), $lowerQuery) !== false) {
                if (isset($item['role']) && !$this->isGranted($item['role'])) {
                    continue;
                }
                $results[] = [
                    'type' => 'page',
                    'label' => $item['label'],
                    'description' => $item['description'],
                    'url' => $this->generateUrl($item['route']),
                ];
            }
        }

        return $this->json(['results' => array_slice($results, 0, 15)]);
    }

    /**
     * @return list<array{label: string, description: string, route: string, keywords: string, role?: string}>
     */
    private function getNavigationItems(): array
    {
        return [
            ['label' => $this->translator->trans('nav.dashboard'), 'description' => '', 'route' => 'app_dashboard', 'keywords' => 'dashboard home'],
            ['label' => $this->translator->trans('nav.zones'), 'description' => $this->translator->trans('nav.dns'), 'route' => 'zone_list', 'keywords' => 'zones dns domains'],
            ['label' => $this->translator->trans('zone.add'), 'description' => $this->translator->trans('nav.dns'), 'route' => 'zone_create', 'keywords' => 'create add zone domain new'],
            ['label' => $this->translator->trans('nav.profile'), 'description' => $this->translator->trans('nav.settings'), 'route' => 'profile_edit', 'keywords' => 'profile account name email'],
            ['label' => $this->translator->trans('nav.api_keys'), 'description' => $this->translator->trans('nav.settings'), 'route' => 'api_key_list', 'keywords' => 'api keys tokens'],
            ['label' => $this->translator->trans('nav.security'), 'description' => $this->translator->trans('nav.settings'), 'route' => 'security_settings', 'keywords' => 'security password 2fa two-factor'],
            ['label' => $this->translator->trans('nav.notifications'), 'description' => $this->translator->trans('nav.settings'), 'route' => 'notification_list', 'keywords' => 'notifications alerts'],
            ['label' => $this->translator->trans('nav.admin_users'), 'description' => $this->translator->trans('nav.admin'), 'route' => 'admin_user_list', 'keywords' => 'users admin manage', 'role' => 'ROLE_ADMIN'],

            ['label' => $this->translator->trans('nav.admin_audit_log'), 'description' => $this->translator->trans('nav.admin'), 'route' => 'admin_audit_log', 'keywords' => 'audit log activity', 'role' => 'ROLE_ADMIN'],
            ['label' => $this->translator->trans('nav.admin_settings'), 'description' => $this->translator->trans('nav.admin'), 'route' => 'admin_settings', 'keywords' => 'settings system admin', 'role' => 'ROLE_ADMIN'],
        ];
    }
}
