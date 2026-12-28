<?php

declare(strict_types=1);

namespace App\Validator;

use App\Service\Dns\IdnNormalizer;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates the Hostname constraint: the value must be one or more DNS labels,
 * optionally with a trailing dot. Internationalized (national) hostnames are
 * accepted – the value (minus any trailing dot) is converted to its ACE
 * (punycode) form via {@see IdnNormalizer} before the pattern is applied, so
 * `почта.педсайт.рф` validates like an ASCII hostname. Empty values pass. Also
 * exposes a static isValid() helper for imperative checks outside the validator.
 *
 * @see Hostname the constraint
 * @see IdnNormalizer IDN -> ACE conversion
 */
class HostnameValidator extends ConstraintValidator
{
    private const PATTERN = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.?$/i';

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof Hostname) {
            throw new UnexpectedTypeException($constraint, Hostname::class);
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
     * Imperative hostname check for use outside the validator pipeline: whether
     * $value is a syntactically valid hostname (IDN accepted).
     */
    public static function isValid(string $value): bool
    {
        return $value !== '' && self::matches($value);
    }

    /**
     * Convert the name to ACE (IDN-aware, trailing dot preserved by the pattern)
     * and match the hostname label pattern against it; a non-convertible IDN
     * (null from the normalizer) never matches.
     */
    private static function matches(string $value): bool
    {
        $ascii = IdnNormalizer::toAscii(rtrim($value, '.'));

        return $ascii !== null && (bool) preg_match(self::PATTERN, $ascii);
    }
}
