<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Service\ApiKeyService;
use App\Service\UserGroupService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * REST v1 account endpoint: `/api/v1/account` (the caller's profile) and `/api/v1/account/api-keys` (list/create/revoke the caller's
 * own keys). These endpoints have **no scope check** – any valid key may read its
 * own account; key creation is instead constrained by the `api_access` feature
 * plus a self-escalation guard (a key may only mint another whose scopes are a
 * subset of its own). Newly created keys return the raw `key` value once, in the
 * create response only.
 *
 * @see ApiKeyService key generation, validation, hashing
 * @see UserGroupService the `api_access` gate
 * @see \App\EventSubscriber\ApiFeatureAccessSubscriber the same gate on every `/api/v1` request
 */
#[Route('/api/v1/account')]
class AccountController extends AbstractApiController
{
    public function __construct(
        private UserGroupService $userGroupService,
        private ApiKeyService $apiKeyService,
    ) {
    }

    /**
     * The caller's account profile. No scope required.
     */
    #[Route('', name: 'api_account_info', methods: ['GET'])]
    public function info(): JsonResponse
    {
        $user = $this->apiUser();

        $data = [
            'id' => $user->getUuid(),
            'email' => $user->getEmail(),
            'name' => $user->getName(),
            'role' => $user->getRole(),
            'status' => $user->getStatus(),
            'language' => $user->getLanguage(),
            'timezone' => $user->getTimezone(),
            'created_at' => $user->getCreatedAt(),
        ];

        return $this->success($data);
    }

    /**
     * List the caller's API keys (metadata only – never the secret or its hash).
     * No scope required.
     */
    #[Route('/api-keys', name: 'api_account_keys_list', methods: ['GET'])]
    public function listKeys(): JsonResponse
    {
        $keys = $this->apiKeyService->getKeysForUser($this->apiUser()->getId());

        $data = array_map(fn(array $k): array => [
            'id' => $this->encodePublicId('api_key', (int) $k['id']),
            'name' => $k['name'],
            'key_prefix' => $k['key_prefix'],
            'permissions' => $k['permissions'],
            'last_used_at' => $k['last_used_at'],
            'expires_at' => $k['expires_at'],
            'created_at' => $k['created_at'],
        ], $keys);

        return $this->success($data);
    }

    /**
     * Create an API key for the caller. Payload: `name`, `permissions` (list of
     * scopes), optional `expires_at` (ISO 8601 or `Y-m-d`). Requires the
     * `api_access` feature (admins exempt), like the panel's key form. The
     * requested scopes must be a subset of the calling key's own scopes,
     * otherwise 403. A key with an end date passes it on as the default and the
     * latest allowed `expires_at`. The raw `key` is returned here once and never again.
     */
    #[Route('/api-keys', name: 'api_account_keys_create', methods: ['POST'])]
    public function createKey(Request $request): JsonResponse
    {
        // Repeated here on top of the path-level rule
        // (App\EventSubscriber\ApiFeatureAccessSubscriber): minting a key is the one
        // API call that can outlive the entitlement it was made under, so it must
        // stay refused even if the path-level rule is ever narrowed. Mirrors the
        // panel gate in Settings\ApiKeyController::create().
        $user = $this->apiUser();
        if (!$user->isAdmin() && !$this->userGroupService->hasFeature($user->getId(), 'api_access')) {
            return $this->forbidden('API access is not enabled for this account.');
        }

        $payload = $this->getJsonPayload($request);

        $name = trim($payload['name'] ?? '');
        $permissions = $payload['permissions'] ?? [];
        $expiresAt = $payload['expires_at'] ?? null;

        // Normalize expires_at: accept ISO 8601 or date string
        if ($expiresAt !== null && $expiresAt !== '') {
            $dt = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $expiresAt);
            if ($dt === false) {
                $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $expiresAt);
            }
            $expiresAt = $dt !== false ? $dt->format('Y-m-d') : $expiresAt;
        } else {
            $expiresAt = null;
        }

        $errors = $this->apiKeyService->validateCreate($name, $permissions, $expiresAt);
        if ($errors !== []) {
            return $this->validationError($this->englishErrors($errors));
        }

        // A key may only mint another key whose permissions are a subset of
        // its own – otherwise a low-privilege key could self-escalate to full access.
        $callerPermissions = $request->attributes->get('_api_key_permissions', []);
        $escalated = array_values(array_diff($permissions, $callerPermissions));
        if ($escalated !== []) {
            return $this->forbidden('An API key cannot grant permissions it does not hold: ' . implode(', ', $escalated));
        }

        // Nor may it outlive the calling key: a leaked key with an end date would never end.
        $callerExpiry = $request->attributes->get('_api_key_expires_at');
        $callerExpiry = $callerExpiry === null ? null : substr($callerExpiry, 0, 10);
        if ($callerExpiry !== null && $expiresAt !== null && $expiresAt > $callerExpiry) {
            return $this->forbidden('An API key cannot create a key that expires later than itself: ' . $callerExpiry);
        }
        $expiresAt ??= $callerExpiry;

        $result = $this->apiKeyService->createKey(
            $this->apiUser()->getId(),
            $name,
            $permissions,
            $expiresAt
        );

        return $this->created([
            'id' => $this->encodePublicId('api_key', $result['id']),
            'name' => $name,
            'key' => $result['key'],
            'key_prefix' => $result['key_prefix'],
            'permissions' => $permissions,
            'expires_at' => $expiresAt,
            'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Revoke one of the caller's own keys by public id (204). A key not owned by
     * the caller is indistinguishable from a missing one – both 404. A key with
     * scopes the calling key does not hold is refused with 403.
     */
    #[Route('/api-keys/{id}', name: 'api_account_keys_revoke', methods: ['DELETE'], requirements: ['id' => '[a-zA-Z0-9]+'])]
    public function revokeKey(Request $request, string $id): JsonResponse
    {
        $resolvedId = $this->resolveEntityId('api_key', $id);
        if ($resolvedId === null) {
            return $this->notFound('API key not found.');
        }

        $callerPermissions = $request->attributes->get('_api_key_permissions', []);
        foreach ($this->apiKeyService->getKeysForUser($this->apiUser()->getId()) as $key) {
            if ((int) $key['id'] === $resolvedId && array_diff($key['permissions'], $callerPermissions) !== []) {
                return $this->forbidden('An API key cannot revoke a key with permissions it does not hold.');
            }
        }

        if (!$this->apiKeyService->revokeKey($resolvedId, $this->apiUser()->getId())) {
            return $this->notFound('API key not found.');
        }

        return $this->noContent();
    }
}
