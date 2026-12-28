<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\CspNonceService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes the per-request CSP nonce to templates as `csp_nonce()`, so inline
 * `<script>`/`<style>` tags can carry the nonce that matches the CSP header.
 *
 * @see CspNonceService the request-scoped nonce source
 */
class CspExtension extends AbstractExtension
{
    public function __construct(
        private CspNonceService $cspNonceService,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('csp_nonce', $this->getCspNonce(...)),
        ];
    }

    /**
     * `csp_nonce` function: the per-request nonce for inline `<script>`/`<style>`
     * tags so they match the `nonce-...` source in the CSP header.
     */
    public function getCspNonce(): string
    {
        return $this->cspNonceService->getNonce();
    }
}
