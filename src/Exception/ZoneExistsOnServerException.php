<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when a zone cannot be created because a stale copy of it still exists
 * on one of the NS group's slave servers. Carries the domain name and the
 * offending server hostname (getDomainName() / getServerHostname()).
 *
 * @see \App\Service\ZoneService the thrower (pre-create server check)
 */
class ZoneExistsOnServerException extends \RuntimeException
{
    public function __construct(
        private string $domainName,
        private string $serverHostname,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('Zone "%s" already exists on DNS server "%s".', $domainName, $serverHostname),
            0,
            $previous,
        );
    }

    /** The domain name whose stale copy still exists on a slave server. */
    public function getDomainName(): string
    {
        return $this->domainName;
    }

    /** The hostname of the DNS server that still holds the stale zone. */
    public function getServerHostname(): string
    {
        return $this->serverHostname;
    }
}
