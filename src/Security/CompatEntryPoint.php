<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Entry point for the `compat` firewall (`^/dnsmgr`): returns a 401 in the
 * ISPmanager-compatible envelope (XML by default, JSON when `out=json`) so legacy
 * clients receive a recognisable auth error rather than a redirect.
 *
 * @see CompatAuthenticator the authenticator for this firewall
 */
class CompatEntryPoint implements AuthenticationEntryPointInterface
{
    /** Build the 401 challenge in the requested format (XML default, JSON on `out=json`). */
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return CompatErrorResponse::create(1, 'auth', 'auth', 'Authentication is required.', CompatErrorResponse::format($request), Response::HTTP_UNAUTHORIZED);
    }
}
