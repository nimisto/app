<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised by PowerDnsClient when a PowerDNS API call fails: a >= 400 HTTP
 * response or a transport error (statusCode 0). Carries the HTTP status
 * (getStatusCode(), e.g. 404 = zone absent) and the raw PowerDNS error message
 * (getPdnsError()) so callers can branch (404 = already-deleted) or surface it.
 *
 * @see \App\Service\PowerDnsClient the thrower
 */
class PowerDnsException extends \RuntimeException
{
    public function __construct(
        string $message,
        private int $statusCode = 0,
        private string $pdnsError = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    /** The HTTP status of the failed PowerDNS call (0 = transport error). */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /** The raw error message returned by the PowerDNS API. */
    public function getPdnsError(): string
    {
        return $this->pdnsError;
    }
}
