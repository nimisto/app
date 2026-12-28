<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\UserGroupService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Panel UI for user groups (what their members may use: limits, features and
 * NS groups): the `/admin/user-groups` route group – list (with per-group user
 * counts), create, edit, update, delete. Thin layer over UserGroupService;
 * groups are addressed by `slug`. Create returns `['errors' => ...]` on failure,
 * update/delete return an `errors` array. Operator-only (`^/admin` + `ROLE_ADMIN`).
 *
 * @see \App\Service\UserGroupService user-group CRUD + membership
 */
#[IsGranted('ROLE_ADMIN')]
class UserGroupController extends AbstractController
{
    public function __construct(
        private UserGroupService $groupService,
    ) {
    }

    #[Route('/admin/user-groups', name: 'admin_user_group_list', methods: ['GET'])]
    public function list(): Response
    {
        $groups = $this->groupService->getAll();

        // Add user counts
        foreach ($groups as &$group) {
            $group['users_count'] = $this->groupService->countUsers((int) $group['id']);
        }

        return $this->render('admin/user_group/list.html.twig', [
            'groups' => $groups,
        ]);
    }

    /** Render the empty create form (default field values). */
    #[Route('/admin/user-groups/create', name: 'admin_user_group_create', methods: ['GET'])]
    public function create(): Response
    {
        return $this->render('admin/user_group/form.html.twig', [
            'group' => [
                'name' => '',
                'slug' => '',
                'description' => '',
                'is_default' => false,
                'is_active' => true,
                'allows_registration' => false,
                'sort_order' => 0,
                'max_domains' => null,
                'max_records' => null,
                'api_rate_limit' => null,
                'features' => null,
            ],
            'available_features' => UserGroupService::FEATURES,
            'users_count' => 0,
            'is_new' => true,
            'errors' => [],
        ]);
    }

    /**
     * Create a user group from the posted fields. Validates the
     * `admin_user_group` CSRF token. A service `errors` map re-renders the form
     * with the submitted values; success redirects to the edit page or the list
     * on `save_and_close`.
     */
    #[Route('/admin/user-groups', name: 'admin_user_group_store', methods: ['POST'])]
    public function store(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_user_group', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_user_group_create');
        }

        $data = [
            'name' => $request->getPayload()->getString('name'),
            'slug' => $request->getPayload()->getString('slug'),
            'description' => $request->getPayload()->getString('description'),
            'is_default' => $request->getPayload()->getBoolean('is_default'),
            'is_active' => $request->getPayload()->getBoolean('is_active'),
            'allows_registration' => $request->getPayload()->getBoolean('allows_registration'),
            'sort_order' => $request->getPayload()->getInt('sort_order'),
            'max_domains' => $request->getPayload()->getString('max_domains'),
            'max_records' => $request->getPayload()->getString('max_records'),
            'api_rate_limit' => $request->getPayload()->getString('api_rate_limit'),
            'features' => array_map(strval(...), array_values(array_filter($request->getPayload()->all('features'), is_scalar(...)))),
        ];

        $result = $this->groupService->create($data);

        if (isset($result['errors'])) {
            $this->addFlash('error', 'common.validation_failed');

            return $this->render('admin/user_group/form.html.twig', [
                'group' => $data,
                'available_features' => UserGroupService::FEATURES,
                'users_count' => 0,
                'is_new' => true,
                'errors' => $result['errors'],
            ]);
        }

        $this->addFlash('success', 'admin.user_group.created');

        $action = $request->getPayload()->getString('action');
        if ($action === 'save_and_close') {
            return $this->redirectToRoute('admin_user_group_list');
        }

        return $this->redirectToRoute('admin_user_group_edit', ['slug' => $data['slug']]);
    }

    /**
     * Render the edit form for a group resolved by slug.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if no group has that slug
     */
    #[Route('/admin/user-groups/{slug}/edit', name: 'admin_user_group_edit', methods: ['GET'], requirements: ['slug' => '[a-z0-9_-]+'])]
    public function edit(string $slug): Response
    {
        $group = $this->groupService->getBySlug($slug);

        if ($group === null) {
            throw $this->createNotFoundException();
        }

        return $this->render('admin/user_group/form.html.twig', [
            'group' => $group,
            'available_features' => UserGroupService::FEATURES,
            'users_count' => $this->groupService->countUsers((int) $group['id']),
            'is_new' => false,
            'errors' => [],
        ]);
    }

    /**
     * Update a group resolved by slug. Non-empty `errors` re-renders the form;
     * success redirects to the (possibly renamed) edit page or the list on
     * `save_and_close`.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if no group has that slug
     */
    #[Route('/admin/user-groups/{slug}', name: 'admin_user_group_update', methods: ['POST'], requirements: ['slug' => '[a-z0-9_-]+'])]
    public function update(Request $request, string $slug): Response
    {
        $group = $this->groupService->getBySlug($slug);

        if ($group === null) {
            throw $this->createNotFoundException();
        }

        $id = (int) $group['id'];

        if (!$this->isCsrfTokenValid('admin_user_group', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_user_group_edit', ['slug' => $slug]);
        }

        $data = [
            'name' => $request->getPayload()->getString('name'),
            'slug' => $request->getPayload()->getString('slug'),
            'description' => $request->getPayload()->getString('description'),
            'is_default' => $request->getPayload()->getBoolean('is_default'),
            'is_active' => $request->getPayload()->getBoolean('is_active'),
            'allows_registration' => $request->getPayload()->getBoolean('allows_registration'),
            'sort_order' => $request->getPayload()->getInt('sort_order'),
            'max_domains' => $request->getPayload()->getString('max_domains'),
            'max_records' => $request->getPayload()->getString('max_records'),
            'api_rate_limit' => $request->getPayload()->getString('api_rate_limit'),
            'features' => array_map(strval(...), array_values(array_filter($request->getPayload()->all('features'), is_scalar(...)))),
        ];

        $errors = $this->groupService->update($id, $data);

        if ($errors !== []) {
            $this->addFlash('error', 'common.validation_failed');

            return $this->render('admin/user_group/form.html.twig', [
                'group' => array_merge($group, $data),
                'available_features' => UserGroupService::FEATURES,
                'users_count' => $this->groupService->countUsers($id),
                'is_new' => false,
                'errors' => $errors,
            ]);
        }

        $this->addFlash('success', 'admin.user_group.updated');

        $action = $request->getPayload()->getString('action');
        if ($action === 'save_and_close') {
            return $this->redirectToRoute('admin_user_group_list');
        }

        return $this->redirectToRoute('admin_user_group_edit', ['slug' => $data['slug']]);
    }

    /**
     * Delete a group resolved by slug. A non-empty `errors` map (e.g. group still
     * has users) is flashed instead of deleting. Redirects to the list.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if no group has that slug
     */
    #[Route('/admin/user-groups/{slug}/delete', name: 'admin_user_group_delete', methods: ['POST'], requirements: ['slug' => '[a-z0-9_-]+'])]
    public function delete(Request $request, string $slug): Response
    {
        $group = $this->groupService->getBySlug($slug);

        if ($group === null) {
            throw $this->createNotFoundException();
        }

        $id = (int) $group['id'];

        if (!$this->isCsrfTokenValid('delete_user_group_' . $slug, $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_user_group_list');
        }

        $errors = $this->groupService->delete($id);

        if ($errors !== []) {
            $this->addFlash('error', $errors['id'] ?? 'admin.user_group.delete_failed');

            return $this->redirectToRoute('admin_user_group_list');
        }

        $this->addFlash('success', 'admin.user_group.deleted');

        return $this->redirectToRoute('admin_user_group_list');
    }
}
