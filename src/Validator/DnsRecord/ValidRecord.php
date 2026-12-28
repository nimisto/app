<?php

declare(strict_types=1);

namespace App\Validator\DnsRecord;

use Symfony\Component\Validator\Constraint;

/**
 * Class-level validation constraint for a DNS-record input array (keys: type,
 * name, ttl, fields, pdns_zone_name). Delegates the per-type content rules to
 * RecordService::validateRecord(), mapping each error to a violation on its
 * field. Paired with ValidRecordValidator.
 *
 * @see ValidRecordValidator the validator
 * @see \App\Service\RecordService::validateRecord() the underlying rules
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class ValidRecord extends Constraint
{
    public string $message = 'validator.record.invalid';

    public function __construct(
        ?string $message = null,
        ?array $groups = null,
        mixed $payload = null,
    ) {
        parent::__construct([], $groups, $payload);

        $this->message = $message ?? $this->message;
    }

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
