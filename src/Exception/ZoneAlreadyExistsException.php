<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when creating a zone whose domain name is already registered on the
 * platform (zones are globally unique). Carries the domain name (getDomainName()).
 *
 * @see \App\Service\ZoneService::create() the thrower
 */
class ZoneAlreadyExistsException extends \RuntimeException
{
    public function __construct(
        private string $domainName,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('Zone "%s" already exists for this user.', $domainName),
            0,
            $previous,
        );
    }

    /** The domain name that is already registered on the platform. */
    public function getDomainName(): string
    {
        return $this->domainName;
    }
}
