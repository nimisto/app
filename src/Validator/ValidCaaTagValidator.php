<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates the ValidCaaTag constraint: the value must be one of the allowed
 * CAA tags (issue, issuewild, iodef). Empty values pass.
 *
 * @see ValidCaaTag the constraint
 */
class ValidCaaTagValidator extends ConstraintValidator
{
    private const ALLOWED_TAGS = ['issue', 'issuewild', 'iodef'];

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidCaaTag) {
            throw new UnexpectedTypeException($constraint, ValidCaaTag::class);
        }

        if ($value === null || $value === '') {
            return;
        }

        if (!is_string($value) || !in_array($value, self::ALLOWED_TAGS, true)) {
            $this->context->buildViolation($constraint->message)
                ->addViolation();
        }
    }
}
