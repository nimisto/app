<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Validation constraint: the value must be a recognised CAA record tag
 * (issue, issuewild, iodef). Empty values pass; combine with NotBlank to
 * require one. Paired with ValidCaaTagValidator.
 *
 * @see ValidCaaTagValidator the validator
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
class ValidCaaTag extends Constraint
{
    public string $message = 'validator.caa_tag.invalid';

    public function __construct(
        ?string $message = null,
        ?array $groups = null,
        mixed $payload = null,
    ) {
        parent::__construct([], $groups, $payload);

        $this->message = $message ?? $this->message;
    }
}
