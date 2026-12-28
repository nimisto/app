<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Validator\Constraints\NotCompromisedPassword;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Rejects passwords known to have appeared in a breach, using the
 * Have I Been Pwned range API via Symfony's NotCompromisedPassword constraint
 * (k-anonymity – only a SHA-1 prefix is sent). The administrator can switch it off
 * ({@see self::BREACH_CHECK_SETTING}); disabled in the test environment
 * via framework.validation.not_compromised_password.enabled.
 */
class PasswordPolicyService
{
    /** Setting that switches the check on ('1', the default) or off. */
    public const BREACH_CHECK_SETTING = 'security.breached_password_check';

    public function __construct(
        private ValidatorInterface $validator,
        private SettingsService $settingsService,
    ) {
    }

    /**
     * True when the password is known to have appeared in a breach. Fails open:
     * returns false (treats the password as acceptable) if the breach API is
     * unreachable, so an outage never blocks a registration or password change.
     * Always false, and no request leaves the server, when an administrator has
     * switched the check off.
     */
    public function isCompromised(string $password): bool
    {
        if (!$this->settingsService->getBool(self::BREACH_CHECK_SETTING, true)) {
            return false;
        }

        try {
            return count($this->validator->validate($password, [new NotCompromisedPassword()])) > 0;
        } catch (\Throwable) {
            // Fail open: never block a password change because HIBP is unreachable.
            return false;
        }
    }
}
