<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates the ValidTtl constraint: the value must be numeric and within
 * [MIN, MAX] (0 to 2147483647, the 32-bit TTL range). Empty values pass.
 *
 * @see ValidTtl the constraint
 */
class ValidTtlValidator extends ConstraintValidator
{
    public const MIN = 0;
    public const MAX = 2147483647;

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidTtl) {
            throw new UnexpectedTypeException($constraint, ValidTtl::class);
        }

        if ($value === null || $value === '') {
            return;
        }

        if (!is_numeric($value)) {
            $this->context->buildViolation($constraint->message)
                ->addViolation();

            return;
        }

        $intVal = (int) $value;

        if ($intVal < self::MIN || $intVal > self::MAX) {
            $this->context->buildViolation($constraint->message)
                ->addViolation();
        }
    }
}
