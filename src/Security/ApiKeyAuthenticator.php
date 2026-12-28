<?php

declare(strict_types=1);

namespace App\Security;

use App\Repository\ApiKeyRepository;
use App\Repository\UserRepository;
use App\Entity\User;
use App\Service\ApiKeyService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Authenticator for the stateless `api` firewall (`^/api/`): authenticates a request
 * by its `Authorization: Bearer nim_...` API key. The key is hashed and matched
 * against `api_keys`, expiry is enforced, the matched key's permission scopes are
 * stashed on the request for downstream access control, and the owning {@see User} is
 * loaded as the identity. Failures return a JSON 401 rather than redirecting. The
 * ISPmanager channel has its own, {@see CompatAuthenticator}.
 *
 * Authentication only: whether the owner's group actually grants the REST API is
 * an authorization question, answered per request by
 * {@see \App\EventSubscriber\ApiFeatureAccessSubscriber} with a 403, so a valid key on
 * an unentitled account is never mistaken for a credentials failure.
 *
 * @see ApiKeyService key hashing
 * @see ApiKeyRepository the `api_keys` table
 * @see ApiEntryPoint 401 response when no key is presented
 * @see \App\EventSubscriber\ApiFeatureAccessSubscriber `api_access` feature gate on `/api/v1`
 */
class ApiKeyAuthenticator extends AbstractAuthenticator
{
    public function __construct(
        private ApiKeyRepository $apiKeyRepository,
        private UserRepository $userRepository,
        private ApiKeyService $apiKeyService,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * Build the post-authentication token, stripping `ROLE_ADMIN` unless the key was
     * granted the `admin` scope.
     *
     * An API key only carries ROLE_ADMIN when it was explicitly granted the
     * "admin" scope. Otherwise an admin user's narrow key (e.g. zones.read) would
     * silently have full admin-API power, and reach the zones of every account:
     * {@see \App\Security\Voter\ZoneVoter} goes by the roles of this token.
     */
    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $token = parent::createToken($passport, $firewallName);

        $permissions = $this->requestStack->getCurrentRequest()?->attributes->get('_api_key_permissions', []) ?? [];

        if (!in_array('admin', $permissions, true)) {
            $user = $token->getUser();
            $roles = array_values(array_filter($user->getRoles(), static fn(string $r): bool => $r !== 'ROLE_ADMIN'));

            return new PostAuthenticationToken($user, $firewallName, $roles);
        }

        return $token;
    }

    /** Handle only requests carrying an `Authorization: Bearer nim_...` header. */
    public function supports(Request $request): ?bool
    {
        return $request->headers->has('Authorization')
            && str_starts_with($request->headers->get('Authorization', ''), 'Bearer nim_');
    }

    /**
     * Resolve the bearer key to a self-validating passport for its owner. Reads the
     * `Authorization` header; on success sets `_api_key_permissions` and `_api_key_id`
     * request attributes and bumps the key's `last_used_at`.
     *
     * @throws CustomUserMessageAuthenticationException if the key is empty, unknown,
     *         or expired (the user-lookup badge throws the same for a missing or
     *         non-authenticatable owner)
     * @throws \JsonException if the key's stored `permissions` column is malformed JSON
     */
    public function authenticate(Request $request): Passport
    {
        $authHeader = $request->headers->get('Authorization', '');
        $apiKey = substr($authHeader, 7); // Remove "Bearer "

        if ($apiKey === '') {
            throw new CustomUserMessageAuthenticationException('API key is required.');
        }

        $keyRecord = $this->apiKeyRepository->findByKeyHash($this->apiKeyService->hashKey($apiKey));

        if ($keyRecord === null) {
            throw new CustomUserMessageAuthenticationException('Invalid API key.');
        }

        // Check expiration
        if ($keyRecord['expires_at'] !== null) {
            $expiresAt = new \DateTimeImmutable($keyRecord['expires_at'], new \DateTimeZone('UTC'));
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

            if ($now > $expiresAt) {
                throw new CustomUserMessageAuthenticationException('API key has expired.');
            }
        }

        // Update last used timestamp
        $this->apiKeyRepository->updateLastUsed((int) $keyRecord['id']);

        // Store permissions on request for later access control
        $permissions = json_decode($keyRecord['permissions'] ?? '[]', true, 512, \JSON_THROW_ON_ERROR);
        $request->attributes->set('_api_key_permissions', $permissions);
        $request->attributes->set('_api_key_id', (int) $keyRecord['id']);
        $request->attributes->set('_api_key_expires_at', $keyRecord['expires_at']);

        $userId = (int) $keyRecord['user_id'];

        return new SelfValidatingPassport(
            new UserBadge((string) $userId, function (string $userIdentifier) {
                $data = $this->userRepository->findById((int) $userIdentifier);

                if ($data === null) {
                    throw new CustomUserMessageAuthenticationException('User not found.');
                }

                if (!User::isAuthenticatableStatus($data['status'])) {
                    throw new CustomUserMessageAuthenticationException('Account is not active.');
                }

                return User::fromArray($data);
            })
        );
    }

    /** No response on success – the request continues to the controller. */
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null; // Let the request continue
    }

    /** Render the failure as a JSON 401 with the exception's message key. */
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        return new JsonResponse([
            'status' => 'error',
            'error' => [
                'code' => 'unauthorized',
                'message' => $exception->getMessageKey(),
            ],
        ], Response::HTTP_UNAUTHORIZED);
    }
}
