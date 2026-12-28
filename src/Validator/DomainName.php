<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Validation constraint: the value must be a syntactically valid registrable
 * domain name (labels plus a 2+ letter TLD, e.g. "example.com"). Empty values
 * pass – combine with NotBlank to require one. Paired with DomainNameValidator.
 *
 * @see DomainNameValidator the validator
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
class DomainName extends Constraint
{
    public string $message = 'validator.domain_name.invalid';

    public function __construct(
        ?string $message = null,
        ?array $groups = null,
        mixed $payload = null,
    ) {
        parent::__construct([], $groups, $payload);

        $this->message = $message ?? $this->message;
    }
}
