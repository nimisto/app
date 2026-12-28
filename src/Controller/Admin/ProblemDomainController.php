<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\DnsProblemRepository;
use App\Service\PublicIdService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Panel UI for the DNS health-problem queue: the `/admin/problems` route group –
 * list unresolved problems (optionally filtered by severity) and mark one
 * resolved. Reads directly from DnsProblemRepository (no service layer); the
 * `details` JSON column is decoded for the template. Problems are detected and
 * emitted by DnsHealthService; problem ids travel as opaque public ids
 * (namespace `problem`). Operator-only (`^/admin` firewall + `ROLE_ADMIN`).
 *
 * @see \App\Repository\DnsProblemRepository unresolved-problem queries + resolve
 * @see \App\Service\PublicIdService opaque public-id <-> internal-id mapping
 */
#[IsGranted('ROLE_ADMIN')]
class ProblemDomainController extends AbstractController
{
    public function __construct(
        private DnsProblemRepository $dnsProblemRepository,
        private PublicIdService $publicIdService,
        private TranslatorInterface $translator,
    ) {
    }

    /** List unresolved problems; reads optional `severity` filter from the query. */
    #[Route('/admin/problems', name: 'admin_problem_list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $severity = $request->query->getString('severity');
        $problems = $this->dnsProblemRepository->findAllUnresolved(
            $severity !== '' ? $severity : null
        );

        foreach ($problems as &$problem) {
            if (is_string($problem['details'] ?? null)) {
                $problem['details'] = json_decode($problem['details'], true) ?? [];
            }
        }
        unset($problem);

        return $this->render('admin/problems/list.html.twig', [
            'problems' => $problems,
            'current_severity' => $severity,
        ]);
    }

    /**
     * Mark a problem resolved (stamps `resolved_at` UTC). 404s on an undecodable
     * public id; a bad `problem_resolve_<publicId>` CSRF token or an
     * already-gone problem flashes and redirects without writing.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id does not decode
     */
    #[Route('/admin/problems/{publicId}/resolve', name: 'admin_problem_resolve', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function resolve(string $publicId, Request $request): Response
    {
        $id = $this->publicIdService->decode('problem', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('problem_resolve_' . $publicId, $request->request->getString('_csrf_token'))) {
            $this->addFlash('error', $this->translator->trans('common.csrf_error'));

            return $this->redirectToRoute('admin_problem_list');
        }

        $problem = $this->dnsProblemRepository->findById($id);
        if ($problem === null) {
            $this->addFlash('error', $this->translator->trans('health.problem_not_found'));

            return $this->redirectToRoute('admin_problem_list');
        }

        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $this->dnsProblemRepository->resolve($id, $now);

        $this->addFlash('success', $this->translator->trans('health.problem_resolved'));

        return $this->redirectToRoute('admin_problem_list');
    }
}
