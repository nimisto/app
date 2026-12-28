<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when an action would exceed the user group quota for a resource (e.g.
 * "domains" or "records"). Carries the resource name and the limit
 * (getResource() / getLimit()) for the user-facing message.
 *
 * @see \App\Service\ZoneService domain-quota check
 * @see \App\Service\RecordService record-quota check
 */
class QuotaExceededException extends \RuntimeException
{
    public function __construct(
        private string $resource,
        private int $limit,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('Quota exceeded for %s: limit is %d.', $resource, $limit),
            0,
            $previous,
        );
    }

    /** The resource whose quota was exceeded (e.g. "domains" or "records"). */
    public function getResource(): string
    {
        return $this->resource;
    }

    /** The limit that was reached for the resource. */
    public function getLimit(): int
    {
        return $this->limit;
    }
}
