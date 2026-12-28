<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when creating a zone whose apex overlaps another user's existing zone
 * in the DNS hierarchy: a parent or child domain owned by a *different* user.
 * Blocks cross-user subdomain hijacking on the shared nameservers. Carries the
 * attempted domain name (getDomainName()); the conflicting zone is intentionally
 * not exposed, to avoid leaking another customer's domains.
 *
 * @see \App\Service\ZoneService::create() the thrower
 * @see \App\Repository\UserDomainRepository::findCrossUserConflict() the lookup
 */
class DomainConflictException extends \RuntimeException
{
    public function __construct(
        private string $domainName,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('Zone "%s" overlaps an existing zone and cannot be created.', $domainName),
            0,
            $previous,
        );
    }

    /** The domain name that was rejected for overlapping an existing zone. */
    public function getDomainName(): string
    {
        return $this->domainName;
    }
}
