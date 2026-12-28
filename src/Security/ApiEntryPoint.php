<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Entry point for the `api` firewall: returns a 401 JSON response when an
 * unauthenticated request reaches `^/api/` and no authenticator
 * {@see ApiKeyAuthenticator::supports()} it (e.g. a missing `Authorization` header or
 * a non-Bearer token). The body hints at the expected `Bearer nim_...` scheme.
 *
 * @see ApiKeyAuthenticator the authenticator whose failures it complements
 */
class ApiEntryPoint implements AuthenticationEntryPointInterface
{
    /** Build the 401 JSON challenge response. */
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new JsonResponse([
            'status' => 'error',
            'error' => [
                'code' => 'unauthorized',
                'message' => 'Authentication is required. Provide a valid API key via the Authorization header: Bearer nim_...',
            ],
        ], Response::HTTP_UNAUTHORIZED);
    }
}
