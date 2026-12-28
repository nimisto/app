<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when a domain matches a blacklist pattern, or is a public suffix, and so may not be added as a
 * zone. Carries the rejected domain name (getDomainName()).
 *
 * @see \App\Service\DnsBlacklistService the thrower
 */
class DomainBlacklistedException extends \RuntimeException
{
    public function __construct(
        private string $domainName,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('Domain "%s" is blacklisted.', $domainName),
            0,
            $previous,
        );
    }

    /** The domain name that was rejected as blacklisted. */
    public function getDomainName(): string
    {
        return $this->domainName;
    }
}
