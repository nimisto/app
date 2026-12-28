<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\AuthService;
use App\Service\EmailService;
use App\Service\UserGroupService;
use App\Service\TwoFactorService;
use App\Service\UserManagementService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Panel UI for user administration: the `/admin/users` route group – list/filter,
 * create, edit, update, suspend/resume, reset-2FA, delete, and
 * resend-verification. Thin layer over UserManagementService (the admin lifecycle
 * hub); users are addressed by `uuid` in the URL. Note the convention here
 * differs from the public-id controllers: an unknown uuid is **not** a 404 – the
 * action flashes "not found" and redirects to the list, so these actions declare
 * no framework `@throws`. Self-modification (suspend/delete) is blocked. Operator-only (`^/admin` firewall + `ROLE_ADMIN`).
 *
 * @see \App\Service\UserManagementService admin user lifecycle
 * @see \App\Service\TwoFactorService 2FA reset
 */
#[IsGranted('ROLE_ADMIN')]
class UserController extends AbstractController
{
    public function __construct(
        private UserManagementService $userManagementService,
        private UserGroupService $userGroupService,
        private AuthService $authService,
        private EmailService $emailService,
        private TwoFactorService $twoFactorService,
    ) {
    }

    /**
     * List users. Reads `search`, `status`, `role`, `user_group`, and a
     * whitelisted `sort` from the query; `per_page` 0 lets the service apply its
     * default. Also passes the user groups for the filter dropdown.
     */
    #[Route('/admin/users', name: 'admin_user_list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $page = max(1, $request->query->getInt('page', 1));
        $search = $request->query->get('search');
        $status = $request->query->get('status');
        $role = $request->query->get('role');
        $userGroup = $request->query->get('user_group');
        $sort = $request->query->get('sort', 'newest');

        if (!in_array($sort, ['newest', 'oldest', 'name_asc', 'name_desc'], true)) {
            $sort = 'newest';
        }

        $userGroupId = $userGroup !== null && $userGroup !== '' ? (int) $userGroup : null;
        $result = $this->userManagementService->getUsers($page, 0, $search, $status, $role, $sort, $userGroupId);

        return $this->render('admin/user/list.html.twig', [
            'users' => $result['users'],
            'page' => $result['page'],
            'total_pages' => $result['total_pages'],
            'total' => $result['total'],
            'search' => $search ?? '',
            'status_filter' => $status ?? '',
            'role_filter' => $role ?? '',
            'user_group_filter' => $userGroup ?? '',
            'user_groups' => $this->userGroupService->getAll(),
            'sort' => $sort,
        ]);
    }

    /**
     * Target of the "act as user" form. The firewall switches the user and redirects before
     * a controller runs, so this answers only when the form named nobody.
     *
     * @see \App\EventSubscriber\SwitchUserSubscriber the checks
     */
    #[Route('/admin/users/impersonate', name: 'admin_user_impersonate', methods: ['POST'])]
    public function impersonate(): Response
    {
        return $this->redirectToRoute('admin_user_list');
    }

    /** Render the empty create form with the active user groups to assign. */
    #[Route('/admin/users/create', name: 'admin_user_create', methods: ['GET'])]
    public function create(): Response
    {
        return $this->render('admin/user/form.html.twig', [
            'user' => null,
            'errors' => [],
            // Without a group nothing is restricted, so that has to be a choice.
            'form_user_group_id' => (string) ($this->userGroupService->getDefault()['id'] ?? ''),
            'user_groups' => $this->userGroupService->getActive(),
        ]);
    }

    /**
     * Create a user. A validation-error array re-renders the form with the
     * submitted values; success redirects to the new user's edit page (or the
     * list on `save_and_close`).
     */
    #[Route('/admin/users', name: 'admin_user_store', methods: ['POST'])]
    public function store(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_user', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_user_create');
        }

        $name = $request->getPayload()->getString('name');
        $email = $request->getPayload()->getString('email');
        $password = $request->getPayload()->getString('password');
        $role = $request->getPayload()->getString('role', 'user');
        $userGroupId = $request->getPayload()->getString('user_group_id');
        $userGroupIdInt = $userGroupId !== '' ? (int) $userGroupId : null;

        $result = $this->userManagementService->createUser($name, $email, $password, $role, $userGroupIdInt);

        if (is_array($result)) {
            $this->addFlash('error', 'common.validation_failed');

            return $this->render('admin/user/form.html.twig', [
                'user' => null,
                'errors' => $result,
                'form_name' => $name,
                'form_email' => $email,
                'form_role' => $role,
                'form_user_group_id' => $userGroupId,
                'user_groups' => $this->userGroupService->getActive(),
            ]);
        }

        $this->addFlash('success', 'admin.users.created');

        $action = $request->getPayload()->getString('action');
        if ($action === 'save_and_close') {
            return $this->redirectToRoute('admin_user_list');
        }

        $createdUser = $this->userManagementService->getUserById($result);

        return $this->redirectToRoute('admin_user_edit', ['uuid' => $createdUser['uuid']]);
    }

    /**
     * Render the edit form. Unknown uuid flashes and redirects to the list (not a
     * 404).
     */
    #[Route('/admin/users/{uuid}/edit', name: 'admin_user_edit', methods: ['GET'], requirements: ['uuid' => '[a-f0-9-]{36}'])]
    public function edit(string $uuid): Response
    {
        $user = $this->userManagementService->getUserByUuid($uuid);

        if ($user === null) {
            $this->addFlash('error', 'admin.users.not_found');

            return $this->redirectToRoute('admin_user_list');
        }

        return $this->render('admin/user/form.html.twig', [
            'user' => $user,
            'errors' => [],
            'user_groups' => $this->userGroupService->getActive(),
        ]);
    }

    /**
     * Update a user's profile and (for non-admins) their user group; the group
     * change is persisted separately and audit-logged via the service. Empty
     * password leaves it unchanged. Non-empty `errors` re-renders the form;
     * success redirects to edit or the list on `save_and_close`.
     */
    #[Route('/admin/users/{uuid}', name: 'admin_user_update', methods: ['POST'], requirements: ['uuid' => '[a-f0-9-]{36}'])]
    public function update(Request $request, string $uuid): Response
    {
        $user = $this->userManagementService->getUserByUuid($uuid);

        if ($user === null) {
            $this->addFlash('error', 'admin.users.not_found');

            return $this->redirectToRoute('admin_user_list');
        }

        $id = (int) $user['id'];

        if (!$this->isCsrfTokenValid('admin_user', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_user_edit', ['uuid' => $uuid]);
        }

        $name = $request->getPayload()->getString('name');
        $email = $request->getPayload()->getString('email');
        $password = $request->getPayload()->getString('password') ?: null;
        $userGroupId = $request->getPayload()->getString('user_group_id');

        $errors = $this->userManagementService->updateUser($id, $name, $email, $password);

        if ($errors !== []) {
            $this->addFlash('error', 'common.validation_failed');

            return $this->render('admin/user/form.html.twig', [
                'user' => $user,
                'errors' => $errors,
                'form_name' => $name,
                'form_email' => $email,
                'user_groups' => $this->userGroupService->getActive(),
            ]);
        }

        // Update user group if changed
        // Admins should not belong to any user group
        $user = $this->userManagementService->getUserById($id);
        $currentGroupId = $user['user_group_id'] ?? null;
        $newGroupId = $user['role'] === 'admin' ? null : ($userGroupId !== '' ? (int) $userGroupId : null);

        if ($newGroupId !== $currentGroupId) {
            /** @var \App\Entity\User $currentUser */
            $currentUser = $this->getUser();
            $this->userManagementService->updateUserGroup($id, $newGroupId, $currentUser->getId());
        }

        $this->addFlash('success', 'admin.users.updated');

        $action = $request->getPayload()->getString('action');
        if ($action === 'save_and_close') {
            return $this->redirectToRoute('admin_user_list');
        }

        return $this->redirectToRoute('admin_user_edit', ['uuid' => $uuid]);
    }

    /**
     * Suspend a user (optional `reason`). Refuses to act on the acting admin's own
     * account. Returns to the edit page when invoked from there, else the list.
     */
    #[Route('/admin/users/{uuid}/suspend', name: 'admin_user_suspend', methods: ['POST'], requirements: ['uuid' => '[a-f0-9-]{36}'])]
    public function suspend(Request $request, string $uuid): Response
    {
        $user = $this->userManagementService->getUserByUuid($uuid);

        if ($user === null) {
            $this->addFlash('error', 'admin.users.not_found');

            return $this->redirectToRoute('admin_user_list');
        }

        $id = (int) $user['id'];

        /** @var \App\Entity\User $currentUser */
        $currentUser = $this->getUser();
        if ($id === $currentUser->getId()) {
            $this->addFlash('error', 'admin.users.cannot_modify_self');

            return $this->redirectToRoute('admin_user_list');
        }

        if (!$this->isCsrfTokenValid('user-suspend-' . $uuid, $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_user_list');
        }

        $reason = $request->getPayload()->getString('reason') ?: null;

        $result = $this->userManagementService->suspendUser($id, $reason);
        $this->addFlash($result === true ? 'success' : 'error', $result === true ? 'admin.users.suspended' : $result);

        $returnTo = $request->headers->get('referer', '');
        if (str_contains($returnTo, '/edit')) {
            return $this->redirectToRoute('admin_user_edit', ['uuid' => $uuid]);
        }

        return $this->redirectToRoute('admin_user_list');
    }

    /** Resume a suspended user. Returns to the edit page when invoked from there, else the list. */
    #[Route('/admin/users/{uuid}/resume', name: 'admin_user_resume', methods: ['POST'], requirements: ['uuid' => '[a-f0-9-]{36}'])]
    public function resume(Request $request, string $uuid): Response
    {
        $user = $this->userManagementService->getUserByUuid($uuid);

        if ($user === null) {
            $this->addFlash('error', 'admin.users.not_found');

            return $this->redirectToRoute('admin_user_list');
        }

        $id = (int) $user['id'];

        if (!$this->isCsrfTokenValid('user-resume-' . $uuid, $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_user_list');
        }

        if ($this->userManagementService->resumeUser($id)) {
            $this->addFlash('success', 'admin.users.resumed');
        } else {
            $this->addFlash('error', 'admin.users.already_deleted');
        }

        $returnTo = $request->headers->get('referer', '');
        if (str_contains($returnTo, '/edit')) {
            return $this->redirectToRoute('admin_user_edit', ['uuid' => $uuid]);
        }

        return $this->redirectToRoute('admin_user_list');
    }

    /**
     * Disable a user's 2FA (admin recovery). No-op with a warning flash when 2FA
     * was not enabled. Redirects to the edit page.
     */
    #[Route('/admin/users/{uuid}/reset-2fa', name: 'admin_user_reset_2fa', methods: ['POST'], requirements: ['uuid' => '[a-f0-9-]{36}'])]
    public function reset2fa(Request $request, string $uuid): Response
    {
        $user = $this->userManagementService->getUserByUuid($uuid);

        if ($user === null) {
            $this->addFlash('error', 'admin.users.not_found');

            return $this->redirectToRoute('admin_user_list');
        }

        if (!$this->isCsrfTokenValid('user-reset-2fa-' . $uuid, $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_user_edit', ['uuid' => $uuid]);
        }

        $id = (int) $user['id'];

        if (empty($user['two_factor_enabled'])) {
            $this->addFlash('warning', 'admin.users.2fa_not_enabled');

            return $this->redirectToRoute('admin_user_edit', ['uuid' => $uuid]);
        }

        $this->twoFactorService->disable($id);
        $this->addFlash('success', 'admin.users.2fa_reset_success');

        return $this->redirectToRoute('admin_user_edit', ['uuid' => $uuid]);
    }

    /**
     * Delete a user (soft delete in the service: row kept + anonymised, but zones
     * and credentials are purged – see UserManagementService). Refuses to act
     * on the acting admin's own account. Redirects to the list.
     */
    #[Route('/admin/users/{uuid}/delete', name: 'admin_user_delete', methods: ['POST'], requirements: ['uuid' => '[a-f0-9-]{36}'])]
    public function delete(Request $request, string $uuid): Response
    {
        $user = $this->userManagementService->getUserByUuid($uuid);

        if ($user === null) {
            $this->addFlash('error', 'admin.users.not_found');

            return $this->redirectToRoute('admin_user_list');
        }

        $id = (int) $user['id'];

        /** @var \App\Entity\User $currentUser */
        $currentUser = $this->getUser();
        if ($id === $currentUser->getId()) {
            $this->addFlash('error', 'admin.users.cannot_modify_self');

            return $this->redirectToRoute('admin_user_list');
        }

        if (!$this->isCsrfTokenValid('delete-user-' . $uuid, $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_user_list');
        }

        $result = $this->userManagementService->deleteUser($id);
        $this->addFlash($result === true ? 'success' : 'error', $result === true ? 'admin.users.deleted' : $result);

        return $this->redirectToRoute('admin_user_list');
    }

    /**
     * Re-issue and e-mail an email-verification token (only for `pending` users),
     * in the user's own language. Redirects to the list.
     */
    #[Route('/admin/users/{uuid}/resend-verification', name: 'admin_user_resend_verification', methods: ['POST'], requirements: ['uuid' => '[a-f0-9-]{36}'])]
    public function resendVerification(Request $request, string $uuid): Response
    {
        if (!$this->isCsrfTokenValid('user-resend-verification-' . $uuid, $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_user_list');
        }

        $user = $this->userManagementService->getUserByUuid($uuid);

        if ($user === null) {
            $this->addFlash('error', 'admin.users.not_found');

            return $this->redirectToRoute('admin_user_list');
        }

        if ($user['status'] !== 'pending') {
            $this->addFlash('error', 'admin.users.not_pending');

            return $this->redirectToRoute('admin_user_list');
        }

        $token = $this->authService->createEmailVerificationToken($user['email']);
        if ($token !== null) {
            $locale = $user['language'] ?? 'en';
            $this->emailService->sendVerificationEmail($user['email'], $user['name'], $token, $locale);
            $this->addFlash('success', 'admin.users.verification_sent');
        } else {
            $this->addFlash('error', 'admin.users.verification_failed');
        }

        return $this->redirectToRoute('admin_user_list');
    }
}
