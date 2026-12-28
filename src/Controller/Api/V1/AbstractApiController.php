<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Entity\User;
use App\Service\PublicIdService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Base class for every `/api/v1` REST controller. Owns the shared response
 * contract so the concrete controllers only express endpoint logic: the JSON
 * envelope (`success` / `error` helpers), API-key scope checks, opaque public-id
 * resolution, JSON-body parsing, and pagination clamping.
 *
 * Authentication happens upstream on the stateless `api` firewall: the
 * {@see \App\Security\ApiKeyAuthenticator} validates the `Bearer nim_...` key and
 * stores the key's granted scopes in the `_api_key_permissions` request
 * attribute, which {@see requirePermission()} and {@see hasPermission()} read.
 * This class never authenticates; it assumes a logged-in `User`.
 *
 * Response envelope (all bodies are JSON):
 * - success: `{"status":"success","data":<data>}` (`successList()` adds `"meta"`)
 * - error:   `{"status":"error","error":{"code":..,"message":..,"details"?:..}}`
 *
 * @see \App\Security\ApiKeyAuthenticator Bearer-key authentication + scope population
 * @see PublicIdService opaque public-id encode/decode
 */
abstract class AbstractApiController extends AbstractController
{
    /** The API answers in English whatever the account's language; clients branch on `code`. */
    private const API_LOCALE = 'en';

    protected PublicIdService $publicIdService;

    private TranslatorInterface $apiTranslator;

    /** Setter injection point for the public-id service (shared by every concrete `/api/v1` controller). */
    #[Required]
    public function setPublicIdService(PublicIdService $publicIdService): void
    {
        $this->publicIdService = $publicIdService;
    }

    /** Setter injection point for the translator behind {@see english()}. */
    #[Required]
    public function setApiTranslator(TranslatorInterface $translator): void
    {
        $this->apiTranslator = $translator;
    }

    /** The English text of a translation key or message that a service returned. */
    protected function english(string|TranslatableInterface $message): string
    {
        return $message instanceof TranslatableInterface
            ? $message->trans($this->apiTranslator, self::API_LOCALE)
            : $this->apiTranslator->trans($message, [], null, self::API_LOCALE);
    }

    /**
     * Field errors of a service in the form {@see validationError()} takes.
     *
     * @param array<string, string|TranslatableInterface> $errors translation keys or messages by field
     *
     * @return array<string, list<string>>
     */
    protected function englishErrors(array $errors): array
    {
        return array_map(fn (string|TranslatableInterface $message): array => [$this->english($message)], $errors);
    }

    /**
     * Resolve an entity's numeric ID from its public ID.
     *
     * Only public IDs are accepted; raw numeric database IDs are never exposed or
     * resolved over the API. An unrecognised value yields null (handled as 404).
     *
     * @param string $entityType public-id namespace, e.g. `zone`, `api_key`, `webhook`, `document`, `ns_server`
     *
     * @return int|null the internal row id, or null when the public id is unknown / malformed
     */
    protected function resolveEntityId(string $entityType, string $publicId): ?int
    {
        return $this->publicIdService->decode($entityType, $publicId);
    }

    /**
     * Encode a database ID to a public ID string (the only id form exposed over the API).
     */
    protected function encodePublicId(string $entityType, int $id): string
    {
        return $this->publicIdService->encode($entityType, $id);
    }

    /**
     * Wrap a payload in the success envelope: `{"status":"success","data":<data>}`.
     */
    protected function success(mixed $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse([
            'status' => 'success',
            'data' => $data,
        ], $status);
    }

    /**
     * Success envelope for a paginated collection, adding a `meta` block. The
     * convention across the API is `meta: {total, page, per_page, last_page}`.
     * Always responds 200.
     *
     * @param array<mixed>         $data the page of items
     * @param array<string, mixed> $meta pagination metadata (total, page, per_page, last_page)
     */
    protected function successList(array $data, array $meta): JsonResponse
    {
        return new JsonResponse([
            'status' => 'success',
            'data' => $data,
            'meta' => $meta,
        ]);
    }

    /**
     * Success envelope with a 201 Created status (resource creation endpoints).
     */
    protected function created(mixed $data): JsonResponse
    {
        return $this->success($data, Response::HTTP_CREATED);
    }

    /**
     * 204 No Content with a null body (successful deletes / side-effect-only writes).
     */
    protected function noContent(): JsonResponse
    {
        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Error envelope: `{"status":"error","error":{"code":..,"message":..}}`, with an
     * optional `details` map appended only when non-empty.
     *
     * @param string               $code    machine-readable error code (e.g. `not_found`, `validation_error`, `server_error`)
     * @param array<string, mixed> $details per-field or contextual detail, omitted from the body when empty
     */
    protected function error(string $code, string $message, int $status = Response::HTTP_BAD_REQUEST, array $details = []): JsonResponse
    {
        $body = [
            'status' => 'error',
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];

        if ($details !== []) {
            $body['error']['details'] = $details;
        }

        return new JsonResponse($body, $status);
    }

    /**
     * 400 error with code `validation_error`; the field-error map is carried in `details`.
     *
     * @param array<string, mixed> $errors field => message(s) map (each value may be a string or a list of strings)
     */
    protected function validationError(array $errors): JsonResponse
    {
        return $this->error('validation_error', 'Validation failed.', Response::HTTP_BAD_REQUEST, $errors);
    }

    /**
     * 404 error with code `not_found`.
     */
    protected function notFound(string $message = 'Resource not found.'): JsonResponse
    {
        return $this->error('not_found', $message, Response::HTTP_NOT_FOUND);
    }

    /**
     * 403 error with code `forbidden`.
     */
    protected function forbidden(string $message = 'Insufficient permissions.'): JsonResponse
    {
        return $this->error('forbidden', $message, Response::HTTP_FORBIDDEN);
    }

    /**
     * 409 error with code `conflict` (duplicate resource / state collision).
     */
    protected function conflict(string $message): JsonResponse
    {
        return $this->error('conflict', $message, Response::HTTP_CONFLICT);
    }

    /**
     * The authenticated API caller. Safe to assume non-null: the `api` firewall
     * rejects unauthenticated requests before any action runs.
     */
    protected function apiUser(): User
    {
        /** @var User $user */
        $user = $this->getUser();

        return $user;
    }

    /**
     * Whether the calling key holds the given scope. Reads the scopes the
     * authenticator stored in `_api_key_permissions`; an absent/empty scope set
     * is never a match.
     */
    protected function hasPermission(Request $request, string $permission): bool
    {
        $permissions = $request->attributes->get('_api_key_permissions', []);

        if ($permissions === []) {
            return false;
        }

        return in_array($permission, $permissions, true);
    }

    /**
     * Scope guard used at the top of an action: returns a 403 `JsonResponse` to
     * return early, or null when the key holds the scope. A key with no scopes at
     * all gets a distinct "regenerate the key" message from a key that merely
     * lacks this one scope.
     *
     * @return JsonResponse|null the 403 response to return, or null to proceed
     */
    protected function requirePermission(Request $request, string $permission): ?JsonResponse
    {
        $permissions = $request->attributes->get('_api_key_permissions', []);

        if ($permissions === []) {
            return $this->forbidden('API key has no permissions assigned. Please regenerate the key with the required permissions.');
        }

        if (!in_array($permission, $permissions, true)) {
            return $this->forbidden('API key lacks the "' . $permission . '" permission.');
        }

        return null;
    }

    /**
     * Decode the JSON request body to an associative array. An empty body or
     * malformed JSON both yield `[]` (never throws); callers then validate the
     * individual fields they expect.
     *
     * @return array<string, mixed> the decoded payload, or `[]` when empty/invalid
     */
    protected function getJsonPayload(Request $request): array
    {
        $content = $request->getContent();

        if ($content === '') {
            return [];
        }

        try {
            return (array) json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
    }

    /**
     * Read and clamp the `page` / `per_page` query params. `page` is at least 1;
     * `per_page` is clamped to 1..100 and defaults to 25. Out-of-range values are
     * clamped, not rejected.
     *
     * @return array{int, int} `[page, perPage]`
     */
    protected function paginationParams(Request $request): array
    {
        $page = max(1, (int) $request->query->get('page', '1'));
        $perPage = min(100, max(1, (int) $request->query->get('per_page', '25')));

        return [$page, $perPage];
    }
}
