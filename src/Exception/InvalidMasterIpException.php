<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when a secondary zone would be created with a master IP our nameservers
 * must not AXFR from – a private, loopback, link-local or otherwise reserved
 * address (see ValidationHelper::isPublicIpAddress()).
 *
 * The rule itself is {@see \App\Validator\ValidationHelper::isPublicIpAddress()},
 * applied by every entry point so each can word its own field error; this
 * exception is the choke-point backstop for an entry point that does not, which
 * is exactly how the hole was re-opened twice.
 *
 * Extends \RuntimeException so a surface without an explicit catch degrades to
 * its generic failure path instead of a 500; on `/api/**` the ExceptionSubscriber
 * maps it to a 422 `validation_error`.
 *
 * @see \App\Service\ZoneService::createSlaveZone() the thrower
 */
final class InvalidMasterIpException extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('A slave zone master IP must be a public address.', 0, $previous);
    }
}
