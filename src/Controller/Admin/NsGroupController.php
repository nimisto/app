<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\NsGroupService;
use App\Service\NsServerService;
use App\Service\UserGroupService;
use App\Service\ZoneService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Panel UI for NS groups (named sets of authoritative servers offered to user
 * groups): the `/admin/ns-groups` route group – list, create, edit, update,
 * delete, and reconcile a group's zones with PowerDNS. Thin layer over
 * NsGroupService; groups are addressed by `slug` in the URL (not a public id).
 * The validation contract is the same as the panel exemplar: create returns the
 * new id or an `errors` array, update returns an empty array or `errors`, and on
 * error the form is re-rendered with the submitted values. Operator-only
 * (`^/admin` firewall + `ROLE_ADMIN`).
 *
 * @see \App\Service\NsGroupService NS-group CRUD + membership
 * @see \App\Service\ZoneService PowerDNS zone reconciliation
 */
#[IsGranted('ROLE_ADMIN')]
class NsGroupController extends AbstractController
{
    public function __construct(
        private NsGroupService $nsGroupService,
        private NsServerService $nsServerService,
        private UserGroupService $userGroupService,
        private ZoneService $zoneService,
        private TranslatorInterface $translator,
    ) {
    }

    #[Route('/admin/ns-groups', name: 'admin_ns_group_list', methods: ['GET'])]
    public function list(): Response
    {
        $groups = $this->nsGroupService->getAllGroups();

        return $this->render('admin/ns_group/list.html.twig', [
            'groups' => $groups,
        ]);
    }

    /** Render the empty create form with the available servers and user groups to assign. */
    #[Route('/admin/ns-groups/create', name: 'admin_ns_group_create', methods: ['GET'])]
    public function create(): Response
    {
        return $this->render('admin/ns_group/form.html.twig', [
            'group' => null,
            'errors' => [],
            'servers' => $this->nsServerService->getAllServers(),
            'selected_servers' => [],
            'user_groups' => $this->userGroupService->getAll(),
            'selected_user_groups' => [],
        ]);
    }

    /**
     * Create a group from the posted fields (servers + user-group ids as int
     * arrays). On a validation-error array the form is re-rendered with the
     * submitted values; on success it redirects to the edit page, or to the list
     * when the `action` is `save_and_close`.
     */
    #[Route('/admin/ns-groups', name: 'admin_ns_group_store', methods: ['POST'])]
    public function store(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('ns_group', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_ns_group_create');
        }

        $name = $request->getPayload()->getString('name');
        $slug = $request->getPayload()->getString('slug');
        $description = $request->getPayload()->getString('description') ?: null;
        $adminEmail = $request->getPayload()->getString('admin_email') ?: null;
        $masterServerIp = $request->getPayload()->getString('master_server_ip') ?: null;
        $masterServerIpv6 = $request->getPayload()->getString('master_server_ipv6') ?: null;
        $defaultTtl = $request->getPayload()->getInt('default_ttl', 3600);
        $isActive = $request->getPayload()->getBoolean('is_active');
        $sortOrder = $request->getPayload()->getInt('sort_order');
        $serverIds = array_map('intval', (array) $request->request->all('servers'));
        $userGroupIds = array_map('intval', (array) $request->request->all('user_groups'));

        $result = $this->nsGroupService->createGroup($name, $slug, $description, $adminEmail, $masterServerIp, $masterServerIpv6, $defaultTtl, $isActive, $sortOrder, $serverIds, $userGroupIds);

        if (is_array($result)) {
            $this->addFlash('error', 'common.validation_failed');

            return $this->render('admin/ns_group/form.html.twig', [
                'group' => null,
                'errors' => $result,
                'servers' => $this->nsServerService->getAllServers(),
                'selected_servers' => $serverIds,
                'user_groups' => $this->userGroupService->getAll(),
                'selected_user_groups' => $userGroupIds,
                'form' => [
                    'name' => $name,
                    'slug' => $slug,
                    'description' => $description,
                    'admin_email' => $adminEmail,
                    'master_server_ip' => $masterServerIp,
                    'master_server_ipv6' => $masterServerIpv6,
                    'default_ttl' => $defaultTtl,
                    'is_active' => $isActive,
                    'sort_order' => $sortOrder,
                ],
            ]);
        }

        $this->addFlash('success', 'admin.ns_group.created');

        $action = $request->getPayload()->getString('action');
        if ($action === 'save_and_close') {
            return $this->redirectToRoute('admin_ns_group_list');
        }

        return $this->redirectToRoute('admin_ns_group_edit', ['slug' => $slug]);
    }

    /**
     * Render the edit form for a group resolved by slug.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if no group has that slug
     */
    #[Route('/admin/ns-groups/{slug}/edit', name: 'admin_ns_group_edit', methods: ['GET'], requirements: ['slug' => '[a-z0-9_-]+'])]
    public function edit(string $slug): Response
    {
        $group = $this->nsGroupService->getGroupBySlug($slug);

        if ($group === null) {
            throw $this->createNotFoundException();
        }

        $id = (int) $group['id'];

        return $this->render('admin/ns_group/form.html.twig', [
            'group' => $group,
            'errors' => [],
            'servers' => $this->nsServerService->getAllServers(),
            'selected_servers' => $this->nsGroupService->getGroupServerIds($id),
            'user_groups' => $this->userGroupService->getAll(),
            'selected_user_groups' => $this->nsGroupService->getGroupUserGroupIds($id),
        ]);
    }

    /**
     * Update a group resolved by slug. Non-empty `errors` re-renders the form;
     * success redirects to the (possibly renamed) edit page or the list on
     * `save_and_close`.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if no group has that slug
     */
    #[Route('/admin/ns-groups/{slug}', name: 'admin_ns_group_update', methods: ['POST'], requirements: ['slug' => '[a-z0-9_-]+'])]
    public function update(string $slug, Request $request): Response
    {
        $group = $this->nsGroupService->getGroupBySlug($slug);

        if ($group === null) {
            throw $this->createNotFoundException();
        }

        $id = (int) $group['id'];

        if (!$this->isCsrfTokenValid('ns_group', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_ns_group_edit', ['slug' => $slug]);
        }

        $name = $request->getPayload()->getString('name');
        $newSlug = $request->getPayload()->getString('slug');
        $description = $request->getPayload()->getString('description') ?: null;
        $adminEmail = $request->getPayload()->getString('admin_email') ?: null;
        $masterServerIp = $request->getPayload()->getString('master_server_ip') ?: null;
        $masterServerIpv6 = $request->getPayload()->getString('master_server_ipv6') ?: null;
        $defaultTtl = $request->getPayload()->getInt('default_ttl', 3600);
        $isActive = $request->getPayload()->getBoolean('is_active');
        $sortOrder = $request->getPayload()->getInt('sort_order');
        $serverIds = array_map('intval', (array) $request->request->all('servers'));
        $userGroupIds = array_map('intval', (array) $request->request->all('user_groups'));

        $errors = $this->nsGroupService->updateGroup($id, $name, $newSlug, $description, $adminEmail, $masterServerIp, $masterServerIpv6, $defaultTtl, $isActive, $sortOrder, $serverIds, $userGroupIds);

        if ($errors !== []) {
            $this->addFlash('error', 'common.validation_failed');

            return $this->render('admin/ns_group/form.html.twig', [
                'group' => $group,
                'errors' => $errors,
                'servers' => $this->nsServerService->getAllServers(),
                'selected_servers' => $serverIds,
                'user_groups' => $this->userGroupService->getAll(),
                'selected_user_groups' => $userGroupIds,
                'form' => [
                    'name' => $name,
                    'slug' => $newSlug,
                    'description' => $description,
                    'admin_email' => $adminEmail,
                    'master_server_ip' => $masterServerIp,
                    'master_server_ipv6' => $masterServerIpv6,
                    'default_ttl' => $defaultTtl,
                    'is_active' => $isActive,
                    'sort_order' => $sortOrder,
                ],
            ]);
        }

        $this->addFlash('success', 'admin.ns_group.updated');

        $action = $request->getPayload()->getString('action');
        if ($action === 'save_and_close') {
            return $this->redirectToRoute('admin_ns_group_list');
        }

        return $this->redirectToRoute('admin_ns_group_edit', ['slug' => $newSlug]);
    }

    /**
     * Reconcile the group's zones with PowerDNS (sync/prune NS records to match
     * the group's server set) via ZoneService::reconcileGroup, reporting
     * synced/pruned/failed counts in the flash. CSRF token
     * `ns_group_reconcile_<slug>`.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if no group has that slug
     */
    #[Route('/admin/ns-groups/{slug}/reconcile', name: 'admin_ns_group_reconcile', methods: ['POST'], requirements: ['slug' => '[a-z0-9_-]+'])]
    public function reconcile(string $slug, Request $request): Response
    {
        $group = $this->nsGroupService->getGroupBySlug($slug);

        if ($group === null) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('ns_group_reconcile_' . $slug, $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_ns_group_edit', ['slug' => $slug]);
        }

        $stats = $this->zoneService->reconcileGroup((int) $group['id']);

        $this->addFlash('success', $this->translator->trans('admin.ns_group.reconciled', [
            '%synced%' => $stats['synced'],
            '%pruned%' => $stats['pruned'],
            '%failed%' => $stats['failed'],
        ]));

        return $this->redirectToRoute('admin_ns_group_edit', ['slug' => $slug]);
    }

    /**
     * Delete a group resolved by slug. The service returns a non-null error key
     * (e.g. group still in use) which is flashed instead of deleting. Redirects
     * to the list.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if no group has that slug
     */
    #[Route('/admin/ns-groups/{slug}/delete', name: 'admin_ns_group_delete', methods: ['POST'], requirements: ['slug' => '[a-z0-9_-]+'])]
    public function delete(string $slug, Request $request): Response
    {
        $group = $this->nsGroupService->getGroupBySlug($slug);

        if ($group === null) {
            throw $this->createNotFoundException();
        }

        $id = (int) $group['id'];

        if (!$this->isCsrfTokenValid('ns_group_delete_' . $slug, $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_ns_group_list');
        }

        $error = $this->nsGroupService->deleteGroup($id);

        if ($error !== null) {
            $this->addFlash('error', $error);
        } else {
            $this->addFlash('success', 'admin.ns_group.deleted');
        }

        return $this->redirectToRoute('admin_ns_group_list');
    }
}
