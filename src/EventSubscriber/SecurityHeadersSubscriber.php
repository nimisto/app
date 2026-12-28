<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\CspNonceService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Adds the security response headers on every main response (kernel.response):
 * `X-Frame-Options`, `X-Content-Type-Options`, HSTS, `Referrer-Policy`,
 * `Permissions-Policy`, `X-Permitted-Cross-Domain-Policies`, and a per-request
 * nonce-based `Content-Security-Policy`.
 *
 * This is the single source of truth for those headers on anything the
 * application renders, in every environment. The production nginx sets the same
 * values only on the responses it serves without touching PHP (static assets,
 * the maintenance page) – see `docker/nginx/snippets/security-headers.conf`.
 * Changing a value here means changing it there in the same commit.
 *
 * @see CspNonceService the per-request script nonce
 */
final class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly CspNonceService $cspNonceService,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => 'onKernelResponse',
        ];
    }

    /**
     * Adds the security response headers (frame/content-type, HSTS, referrer,
     * permissions, cross-domain policies, and the per-request nonce-based CSP)
     * to every main response.
     */
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $response = $event->getResponse();

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // HSTS: 1-year max-age + includeSubDomains + preload. The `preload` directive
        // signals to hstspreload.org that we consent to inclusion in browser preload
        // lists. Submission to https://hstspreload.org/ must be done deliberately
        // after production is stable – removal from preload lists is slow.
        $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('X-Permitted-Cross-Domain-Policies', 'none');

        $nonce = $this->cspNonceService->getNonce();
        // unsafe-eval required by Alpine.js standard build – its CSP build (@alpinejs/csp)
        // doesn't support complex x-show expressions (e.g., "type === 'A' || type === 'AAAA'").
        // Migration requires rewriting 534 inline expressions to Alpine.data() components.
        $scriptSrc = "'self' 'nonce-{$nonce}' 'unsafe-eval'";

        $csp = "default-src 'self'; script-src {$scriptSrc}; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-src 'self'; frame-ancestors 'none'";
        $response->headers->set('Content-Security-Policy', $csp);
    }
}
