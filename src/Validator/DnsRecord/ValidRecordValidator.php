<?php

declare(strict_types=1);

namespace App\Validator\DnsRecord;

use App\Service\RecordService;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates the ValidRecord constraint: reads type / name / ttl / fields /
 * pdns_zone_name from the value array, runs RecordService::validateRecord(), and
 * raises one violation per returned error, each at the offending field's path.
 * Non-array values and missing type / zone are skipped.
 *
 * @see ValidRecord the constraint
 */
class ValidRecordValidator extends ConstraintValidator
{
    public function __construct(
        private RecordService $recordService,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidRecord) {
            throw new UnexpectedTypeException($constraint, ValidRecord::class);
        }

        if (!is_array($value)) {
            return;
        }

        $type = (string) ($value['type'] ?? '');
        $name = (string) ($value['name'] ?? '');
        $ttl = (int) ($value['ttl'] ?? 0);
        $fields = $value['fields'] ?? [];
        $pdnsZoneName = (string) ($value['pdns_zone_name'] ?? '');

        if ($type === '' || $pdnsZoneName === '') {
            return;
        }

        $errors = $this->recordService->validateRecord($type, $name, $ttl, $fields, $pdnsZoneName);

        foreach ($errors as $field => $translationKey) {
            $this->context->buildViolation($translationKey)
                ->atPath($field)
                ->addViolation();
        }
    }
}
