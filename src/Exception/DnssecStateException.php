<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised when a DNSSEC operation does not fit the present state of the zone: signing a zone
 * that holds ALIAS records, or rotating a key while the previous rotation is still running.
 * Nothing has been changed. Carries the translation key of the reason for the panel; the
 * message is the English text for the API and the log.
 *
 * @see \App\Service\DnssecService the thrower
 */
final class DnssecStateException extends \RuntimeException
{
    public function __construct(
        private string $translationKey,
        string $message,
    ) {
        parent::__construct($message);
    }

    /** Translation key of the reason, in the `messages` domain. */
    public function getTranslationKey(): string
    {
        return $this->translationKey;
    }
}
