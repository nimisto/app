<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when a record mutation fails validation (e.g. a CNAME coexistence
 * conflict or an apex-NS edit by a non-admin). Carries a field => translation-key
 * error map (getErrors()) the controller renders inline or returns as JSON.
 *
 * @see \App\Service\RecordService the thrower
 */
class RecordValidationException extends \RuntimeException
{
    /**
     * @param array<string, string> $errors Field name => translation key
     */
    public function __construct(
        private array $errors,
        string $message = 'Record validation failed',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * @return array<string, string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
