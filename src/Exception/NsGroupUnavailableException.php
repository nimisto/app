<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when a zone is created with an NS group the owner may not use: an
 * inactive group, an unknown id, or one restricted to a different user group.
 * Relocating the zone to another group instead would silently publish it on
 * nameservers the customer never chose, so this is a hard validation error.
 * Carries only the attempted id (getNsGroupId()) – never the group's name, as
 * it names a group the user is not entitled to see. Extends \RuntimeException
 * so an entry point without an explicit catch still degrades to the generic
 * "creation failed" path instead of a 500.
 *
 * @see \App\Service\ZoneService::create() the thrower (via resolveNsGroupForUser())
 * @see \App\Service\NsGroupService::getAvailableForUser() the matching list for the UI
 */
final class NsGroupUnavailableException extends \RuntimeException
{
    public function __construct(
        private ?int $nsGroupId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('NS group %s is not available for this account.', $nsGroupId !== null ? '"' . $nsGroupId . '"' : '(none)'),
            0,
            $previous,
        );
    }

    /** The NS group id that was rejected, when the caller submitted one. */
    public function getNsGroupId(): ?int
    {
        return $this->nsGroupId;
    }
}
