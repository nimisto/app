<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Validation constraint: the value must be a TTL in the valid range (a 32-bit
 * unsigned-second count). Empty values pass; combine with NotBlank to require
 * one. Paired with ValidTtlValidator.
 *
 * @see ValidTtlValidator the validator
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
class ValidTtl extends Constraint
{
    public string $message = 'validator.ttl.invalid';

    public function __construct(
        ?string $message = null,
        ?array $groups = null,
        mixed $payload = null,
    ) {
        parent::__construct([], $groups, $payload);

        $this->message = $message ?? $this->message;
    }
}
