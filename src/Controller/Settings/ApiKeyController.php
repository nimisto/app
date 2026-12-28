<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\User;
use App\Service\ApiKeyService;
use App\Service\PublicIdService;
use App\Service\UserGroupService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Panel UI for the user's API keys: `/settings/api-keys` list/create/revoke. The
 * key catalog, validation, hashing, and audit/notify live in {@see ApiKeyService};
 * this controller adds the web concerns – CSRF, the `api_access` feature gate
 * (admins exempt), and stashing the freshly created raw key in the session so the
 * template can show it once. Public ids are resolved via {@see PublicIdService}.
 *
 * @see ApiKeyService key lifecycle
 * @see UserGroupService api_access feature check
 */
class ApiKeyController extends AbstractController
{
    public function __construct(
        private ApiKeyService $apiKeyService,
        private PublicIdService $publicIdService,
        private UserGroupService $userGroupService,
    ) {
    }

    /**
     * Render the key list, the available scopes, and whether the user's group grants
     * `api_access` (admins always do).
     */
    #[Route('/settings/api-keys', name: 'api_key_list', methods: ['GET'])]
    public function list(): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $hasApiAccess = $user->isAdmin() || $this->userGroupService->hasFeature($user->getId(), 'api_access');

        return $this->render('settings/api_keys.html.twig', [
            'keys' => $this->apiKeyService->getKeysForUser($user->getId()),
            'permissions' => ApiKeyService::getSelectablePermissions($user->isAdmin()),
            'errors' => [],
            'has_api_access' => $hasApiAccess,
        ]);
    }

    /**
     * Create a key from the form (CSRF token `api_key_create`). Non-admins are
     * redirected when their group lacks
     * `api_access`; validation errors re-render the form. On success the raw key is
     * put in the session (`_created_api_key`) for one-time display and the user is
     * redirected back to the list.
     */
    #[Route('/settings/api-keys', name: 'api_key_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('api_key_create', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('api_key_list');
        }

        // Require the api_access feature for non-admin users
        if (!$user->isAdmin() && !$this->userGroupService->hasFeature($user->getId(), 'api_access')) {
            $this->addFlash('warning', 'settings.api_keys.feature_required');

            return $this->redirectToRoute('api_key_list');
        }

        $name = $request->getPayload()->getString('name');
        $permissions = $request->request->all('permissions');
        $expiresAt = $request->getPayload()->getString('expires_at');

        // Non-admins may not grant operator-only scopes, even via a crafted request
        // (the create form never offers them). Access is also gated at the endpoint.
        if (!$user->isAdmin()) {
            $permissions = array_values(array_intersect($permissions, ApiKeyService::getSelectablePermissions(false)));
        }

        if ($expiresAt === '') {
            $expiresAt = null;
        }

        $errors = $this->apiKeyService->validateCreate($name, $permissions, $expiresAt);

        if ($errors !== []) {
            $this->addFlash('error', 'common.validation_failed');

            return $this->render('settings/api_keys.html.twig', [
                'keys' => $this->apiKeyService->getKeysForUser($user->getId()),
                'permissions' => ApiKeyService::getSelectablePermissions($user->isAdmin()),
                'errors' => $errors,
                'form_name' => $name,
                'form_permissions' => $permissions,
                'form_expires_at' => $expiresAt,
            ]);
        }

        $result = $this->apiKeyService->createKey($user->getId(), $name, $permissions, $expiresAt);

        $this->addFlash('success', 'settings.api_keys.key_created');
        $request->getSession()->set('_created_api_key', $result['key']);

        return $this->redirectToRoute('api_key_list');
    }

    /**
     * Revoke a key by public id (CSRF token `revoke-key-<publicId>`). An
     * unresolvable public id 404s; a successful revoke flashes and redirects.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException when the public id does not decode
     */
    #[Route('/settings/api-keys/{publicId}/revoke', name: 'api_key_revoke', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function revoke(Request $request, string $publicId): Response
    {
        $id = $this->publicIdService->decode('api_key', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('revoke-key-' . $publicId, $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('api_key_list');
        }

        if ($this->apiKeyService->revokeKey($id, $user->getId())) {
            $this->addFlash('success', 'settings.api_keys.revoked');
        }

        return $this->redirectToRoute('api_key_list');
    }
}
