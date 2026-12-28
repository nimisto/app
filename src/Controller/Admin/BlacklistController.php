<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\DnsBlacklistService;
use App\Service\PublicIdService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Panel UI for the global DNS domain blacklist: the `/admin/blacklist` route
 * group – paginated list, bulk add (one pattern per line), and delete. Thin
 * layer over DnsBlacklistService; pattern ids travel as opaque public ids
 * (namespace `blacklist`) decoded by PublicIdService. Operator-only (`^/admin`
 * firewall + `ROLE_ADMIN`); not a client screen.
 *
 * @see \App\Service\DnsBlacklistService blacklist storage + pattern matching
 * @see \App\Service\PublicIdService opaque public-id <-> internal-id mapping
 */
#[IsGranted('ROLE_ADMIN')]
class BlacklistController extends AbstractController
{
    public function __construct(
        private DnsBlacklistService $dnsBlacklistService,
        private PublicIdService $publicIdService,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Render the blacklist. Reads `page` (int), `search` (free text), and `sort`
     * (whitelisted to newest/oldest/pattern_asc/pattern_desc) from the query
     * string; `per_page` 0 lets the service apply its default.
     */
    #[Route('/admin/blacklist', name: 'admin_blacklist', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $page = max(1, $request->query->getInt('page', 1));
        $search = $request->query->get('search');
        $sort = $request->query->get('sort', 'newest');

        if (!in_array($sort, ['newest', 'oldest', 'pattern_asc', 'pattern_desc'], true)) {
            $sort = 'newest';
        }

        $result = $this->dnsBlacklistService->getPaginated($page, 0, $search, $sort);

        return $this->render('admin/blacklist/list.html.twig', [
            'patterns' => $result['items'],
            'page' => $result['page'],
            'total_pages' => $result['total_pages'],
            'total' => $result['total'],
            'search' => $search ?? '',
            'sort' => $sort,
        ]);
    }

    /**
     * Bulk-add patterns. Validates the `blacklist_add` CSRF token, then splits the
     * `patterns` textarea by line and adds each via DnsBlacklistService::addPattern;
     * a duplicate/invalid pattern throws `\InvalidArgumentException` per line, which
     * is caught and reported in the "skipped" flash. Always redirects back to the list.
     */
    #[Route('/admin/blacklist', name: 'admin_blacklist_store', methods: ['POST'])]
    public function store(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('blacklist_add', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_blacklist');
        }

        $patternsInput = trim($request->getPayload()->getString('patterns'));
        $reason = trim($request->getPayload()->getString('reason'));
        $reason = $reason !== '' ? $reason : null;

        if ($patternsInput === '') {
            $this->addFlash('error', 'admin.blacklist.pattern_required');

            return $this->redirectToRoute('admin_blacklist');
        }

        // Parse patterns: one per line
        $lines = preg_split('/\r?\n/', $patternsInput);
        $patterns = array_filter(array_map('trim', $lines), fn($p) => $p !== '');

        if (count($patterns) === 0) {
            $this->addFlash('error', 'admin.blacklist.pattern_required');

            return $this->redirectToRoute('admin_blacklist');
        }

        $added = 0;
        $duplicates = [];

        foreach ($patterns as $pattern) {
            try {
                $this->dnsBlacklistService->addPattern($pattern, $reason);
                $added++;
            } catch (\InvalidArgumentException) {
                $duplicates[] = $pattern;
            }
        }

        if ($added > 0) {
            $message = $this->translator->trans('admin.blacklist.created_bulk', ['%count%' => $added]);
            $this->addFlash('success', $message);
        }

        if (count($duplicates) > 0) {
            $message = $this->translator->trans('admin.blacklist.duplicates_skipped', ['%count%' => count($duplicates)]);
            $this->addFlash('warning', $message);
        }

        return $this->redirectToRoute('admin_blacklist');
    }

    /**
     * Delete one pattern. 404s on an undecodable public id; on a bad
     * `blacklist_delete_<publicId>` CSRF token it flashes and redirects without
     * deleting. Redirects to the list afterwards.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id does not decode
     */
    #[Route('/admin/blacklist/{publicId}/delete', name: 'admin_blacklist_delete', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function delete(string $publicId, Request $request): Response
    {
        $id = $this->publicIdService->decode('blacklist', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('blacklist_delete_' . $publicId, $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_blacklist');
        }

        $this->dnsBlacklistService->removePattern($id);
        $this->addFlash('success', 'admin.blacklist.deleted');

        return $this->redirectToRoute('admin_blacklist');
    }
}
