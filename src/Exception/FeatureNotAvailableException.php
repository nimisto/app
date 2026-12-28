<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when an operation needs a feature the owner's user group does not grant
 * (`slave_zones`, `dnssec`, `api_access`, `ns_aliases`). Thrown by the service
 * layer so an optional feature is enforced at its choke point rather than
 * once per entry point, which is how the v1 API came to accept slave zones the
 * panel refused. Carries the flag name for the caller to log or branch on – it is
 * an internal identifier and must not be echoed to a client verbatim.
 *
 * Extends \RuntimeException so an entry point without an explicit catch degrades
 * to that surface's generic failure path instead of a 500; on `/api/**` the
 * ExceptionSubscriber maps it to a 403 `forbidden` with a neutral message.
 *
 * @see \App\Service\ZoneService::createSlaveZone() the thrower
 * @see \App\Service\UserGroupService::hasFeature() the lookup
 */
final class FeatureNotAvailableException extends \RuntimeException
{
    public function __construct(
        private string $feature,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('The "%s" feature is not enabled for this account.', $feature),
            0,
            $previous,
        );
    }

    /** The feature that was missing, e.g. `slave_zones`. */
    public function getFeature(): string
    {
        return $this->feature;
    }
}
