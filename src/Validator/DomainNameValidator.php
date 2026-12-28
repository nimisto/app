<?php

declare(strict_types=1);

namespace App\Validator;

use App\Service\Dns\IdnNormalizer;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates the DomainName constraint: the value must match a registrable-FQDN
 * pattern (one or more labels and a 2+ letter TLD). Internationalized (national)
 * domain names are accepted – the value is converted to its ACE (punycode) form
 * via {@see IdnNormalizer} before the pattern is applied, so `педсайт.рф`
 * validates by the same rule as `example.com`. Empty values pass. Also exposes a
 * static isValid() helper for imperative checks outside the validator.
 *
 * @see DomainName the constraint
 * @see IdnNormalizer IDN -> ACE conversion
 */
class DomainNameValidator extends ConstraintValidator
{
    // The TLD label is `[a-z](?:[a-z0-9-]{0,61}[a-z0-9])` (2-63 chars, starts
    // with a letter, ends alphanumeric) rather than a letters-only `[a-z]{2,}`,
    // so a punycode TLD from an IDN conversion (`.рф` -> `xn--p1ai`,
    // `.中国` -> `xn--fiqs8s`) is accepted. Single-character TLDs (`example.c`)
    // stay invalid because the trailing group is mandatory.
    private const PATTERN = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])\z/i';

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof DomainName) {
            throw new UnexpectedTypeException($constraint, DomainName::class);
        }

        if ($value === null || $value === '') {
            return;
        }

        if (!is_string($value) || !self::matches($value)) {
            $this->context->buildViolation($constraint->message)
                ->addViolation();
        }
    }

    /**
     * Imperative domain-name check for use outside the validator pipeline (e.g.
     * in controllers): whether $value is a valid registrable domain name (IDN
     * accepted).
     */
    public static function isValid(string $value): bool
    {
        return $value !== '' && self::matches($value);
    }

    /**
     * Convert an IDN to its ACE form and match the registrable-FQDN pattern
     * against it; a non-convertible IDN (null from the normalizer) never matches.
     */
    private static function matches(string $value): bool
    {
        $ascii = IdnNormalizer::toAscii($value);

        return $ascii !== null && (bool) preg_match(self::PATTERN, $ascii);
    }
}
