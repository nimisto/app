<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Validation constraint: the value must be a syntactically valid hostname –
 * one or more DNS labels, optionally with a trailing dot (so single labels and
 * subdomains both pass). Empty values pass; combine with NotBlank to require
 * one. Paired with HostnameValidator.
 *
 * @see HostnameValidator the validator
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
class Hostname extends Constraint
{
    public string $message = 'validator.hostname.invalid';

    public function __construct(
        ?string $message = null,
        ?array $groups = null,
        mixed $payload = null,
    ) {
        parent::__construct([], $groups, $payload);

        $this->message = $message ?? $this->message;
    }
}
