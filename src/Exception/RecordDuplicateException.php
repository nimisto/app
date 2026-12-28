<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when a record mutation would add a value that already exists in the
 * same rrset (identical name, type, and content). PowerDNS rejects the duplicate
 * with a generic API failure, so the collision is detected under the per-zone
 * lock and reported as a conflict rather than a server error.
 *
 * @see \App\Service\RecordService::createRecord() the thrower
 */
class RecordDuplicateException extends \RuntimeException
{
}
