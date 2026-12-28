<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Per-request Content-Security-Policy nonce. Generates one random nonce on
 * first use and memoises it for the rest of the request, so the value placed
 * in the CSP response header matches the one stamped on inline `<script>`/
 * `<style>` tags. Request-scoped (a fresh service instance per request).
 *
 * @see \App\Twig\CspExtension exposes the nonce to templates as `csp_nonce()`
 * @see \App\EventSubscriber\SecurityHeadersSubscriber writes the CSP header
 */
class CspNonceService
{
    private ?string $nonce = null;

    /**
     * The request's CSP nonce, generated once and reused for every later call.
     */
    public function getNonce(): string
    {
        if ($this->nonce === null) {
            $this->nonce = base64_encode(random_bytes(16));
        }

        return $this->nonce;
    }
}
