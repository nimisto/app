<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Validator\ValidationHelper;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Self-service account settings for the logged-in user: display name, UI
 * language and timezone, and password change. Validates input, writes through
 * UserRepository, audit-logs each change, and (on password change) notifies the
 * user. Also owns the curated timezone picker used by the profile form.
 * ISPmanager compat settings moved to {@see IntegrationService}.
 *
 * @see \App\Repository\UserRepository the underlying `users` table access
 * @see \App\Service\PasswordPolicyService breach check on new passwords
 * @see \App\Controller\Settings\ProfileController the form controller
 */
class ProfileService
{
    private const MAX_NAME_LENGTH = 100;

    /**
     * Curated timezone list grouped by UTC offset.
     * Each entry: IANA identifier => display cities.
     * One representative IANA zone per offset group; validation accepts any valid IANA zone.
     */
    private const TIMEZONE_GROUPS = [
        'Pacific/Midway'       => '(UTC−11:00) Midway Island, Samoa',
        'Pacific/Honolulu'     => '(UTC−10:00) Hawaii',
        'America/Anchorage'    => '(UTC−09:00) Alaska',
        'America/Los_Angeles'  => '(UTC−08:00) Los Angeles, Vancouver, Tijuana',
        'America/Denver'       => '(UTC−07:00) Denver, Phoenix, Salt Lake City',
        'America/Chicago'      => '(UTC−06:00) Chicago, Dallas, Mexico City, Guatemala',
        'America/New_York'     => '(UTC−05:00) New York, Toronto, Bogota, Lima',
        'America/Caracas'      => '(UTC−04:00) Caracas, Santiago, La Paz, Halifax',
        'America/Sao_Paulo'    => '(UTC−03:00) Sao Paulo, Buenos Aires, Montevideo',
        'Atlantic/South_Georgia' => '(UTC−02:00) South Georgia, Mid-Atlantic',
        'Atlantic/Azores'      => '(UTC−01:00) Azores, Cape Verde',
        'UTC'                  => '(UTC+00:00) London, Dublin, Lisbon, Reykjavik',
        'Europe/Berlin'        => '(UTC+01:00) Berlin, Paris, Madrid, Rome, Warsaw',
        'Europe/Kiev'          => '(UTC+02:00) Kyiv, Helsinki, Bucharest, Athens, Cairo',
        'Europe/Moscow'        => '(UTC+03:00) Moscow, St. Petersburg, Istanbul, Riyadh',
        'Asia/Dubai'           => '(UTC+04:00) Dubai, Baku, Tbilisi, Muscat',
        'Asia/Tashkent'        => '(UTC+05:00) Tashkent, Karachi, Yekaterinburg',
        'Asia/Kolkata'         => '(UTC+05:30) Mumbai, New Delhi, Colombo',
        'Asia/Kathmandu'       => '(UTC+05:45) Kathmandu',
        'Asia/Almaty'          => '(UTC+06:00) Almaty, Dhaka, Novosibirsk',
        'Asia/Yangon'          => '(UTC+06:30) Yangon',
        'Asia/Bangkok'         => '(UTC+07:00) Bangkok, Jakarta, Hanoi, Krasnoyarsk',
        'Asia/Shanghai'        => '(UTC+08:00) Beijing, Shanghai, Singapore, Hong Kong, Perth',
        'Asia/Tokyo'           => '(UTC+09:00) Tokyo, Seoul, Yakutsk',
        'Australia/Adelaide'   => '(UTC+09:30) Adelaide, Darwin',
        'Australia/Sydney'     => '(UTC+10:00) Sydney, Melbourne, Brisbane, Vladivostok',
        'Pacific/Noumea'       => '(UTC+11:00) Noumea, Magadan, Solomon Islands',
        'Pacific/Auckland'     => '(UTC+12:00) Auckland, Wellington, Fiji, Kamchatka',
        'Pacific/Tongatapu'    => '(UTC+13:00) Tonga, Samoa',
    ];

    public function __construct(
        private UserRepository $userRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private AuditLogService $auditLogService,
        private NotificationService $notificationService,
        private SettingsService $settingsService,
        private TranslatorInterface $translator,
        private PasswordPolicyService $passwordPolicy,
    ) {
    }

    /**
     * Validate and save name/language/timezone. Language must be one of the
     * instance's enabled locales and timezone a valid IANA identifier; only
     * actually-changed fields are audit-logged.
     *
     * @return array<string, string|TranslatableMessage> validation errors keyed by field name (empty on success)
     */
    public function updateProfile(User $user, string $name, string $language, string $timezone): array
    {
        $errors = [];

        $name = trim($name);

        if ($name === '') {
            $errors['name'] = 'settings.name_required';
        } elseif (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            $errors['name'] = new TranslatableMessage('validator.string.too_long', ['%max%' => self::MAX_NAME_LENGTH], 'validators');
        } elseif (ValidationHelper::containsHtml($name)) {
            $errors['name'] = new TranslatableMessage('validator.string.contains_html', [], 'validators');
        }

        if (!in_array($language, $this->settingsService->getEnabledLanguages(), true)) {
            $errors['language'] = 'settings.invalid_language';
        }

        if (!self::isValidTimezone($timezone)) {
            $errors['timezone'] = 'settings.invalid_timezone';
        }

        if ($errors !== []) {
            return $errors;
        }

        $changedFields = [];
        if ($name !== $user->getName()) {
            $changedFields['name'] = $name;
        }
        if ($language !== $user->getLanguage()) {
            $changedFields['language'] = $language;
        }
        if ($timezone !== $user->getTimezone()) {
            $changedFields['timezone'] = $timezone;
        }

        $this->userRepository->update($user->getId(), [
            'name' => $name,
            'language' => $language,
            'timezone' => $timezone,
            'updated_at' => $this->now(),
        ]);

        if ($changedFields !== []) {
            $this->auditLogService->logAction('profile.update', 'user', (string) $user->getId(), $changedFields);
        }

        return [];
    }

    /**
     * Change the user's password: verify the current password, enforce strength
     * and the breach (too-common) check, confirm the repeat matches, then rehash
     * and notify the user. All checks accumulate into the error map.
     *
     * @return array<string, string|TranslatableMessage> validation errors keyed by field name (empty on success)
     */
    public function changePassword(User $user, string $currentPassword, string $newPassword, string $confirmPassword): array
    {
        $errors = [];

        if ($currentPassword === '') {
            $errors['current_password'] = 'settings.current_password_required';
        } elseif (!$this->passwordHasher->isPasswordValid($user, $currentPassword)) {
            $errors['current_password'] = 'settings.current_password_wrong';
        }

        if ($newPassword === '') {
            $errors['new_password'] = 'auth.password_required';
        } else {
            $passwordCheck = ValidationHelper::validatePasswordStrength($newPassword);
            if ($passwordCheck !== true) {
                $errors['new_password'] = new TranslatableMessage($passwordCheck, [], 'validators');
            } elseif ($this->passwordPolicy->isCompromised($newPassword)) {
                $errors['new_password'] = new TranslatableMessage('validator.password.too_common', [], 'validators');
            }
        }

        if ($newPassword !== $confirmPassword) {
            $errors['confirm_password'] = 'auth.passwords_do_not_match';
        }

        if ($errors !== []) {
            return $errors;
        }

        $hashedPassword = $this->passwordHasher->hashPassword($user, $newPassword);

        $this->userRepository->update($user->getId(), [
            'password' => $hashedPassword,
            'updated_at' => $this->now(),
        ]);

        $this->auditLogService->logAction('user.password_change', 'user', (string) $user->getId());

        $this->notificationService->notify(
            $user->getId(),
            'security',
            $this->translator->trans('notification.security.password_changed_title'),
            $this->translator->trans('notification.security.password_changed_message'),
        );

        return [];
    }

    /**
     * The locales enabled on this instance, for the language picker.
     *
     * @return list<string>
     */
    public function getSupportedLanguages(): array
    {
        return $this->settingsService->getEnabledLanguages();
    }

    /**
     * The curated set of IANA timezone identifiers offered by the picker (one
     * representative per UTC offset). Any valid IANA zone still passes validation.
     *
     * @return string[]
     */
    public static function getSupportedTimezones(): array
    {
        return array_keys(self::TIMEZONE_GROUPS);
    }

    /**
     * Returns timezone options with formatted labels, sorted by UTC offset.
     * If $currentTimezone is set and not in the curated list, it is prepended.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public static function getTimezoneChoices(?string $currentTimezone = null): array
    {
        $choices = [];

        foreach (self::TIMEZONE_GROUPS as $tz => $label) {
            $choices[] = [
                'value' => $tz,
                'label' => $label,
            ];
        }

        // If user has a valid timezone not in the curated list, add it
        if ($currentTimezone !== null && !isset(self::TIMEZONE_GROUPS[$currentTimezone])) {
            try {
                $zone = new \DateTimeZone($currentTimezone);
                $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                $offset = $zone->getOffset($now);
                $hours = intdiv($offset, 3600);
                $minutes = abs(intdiv($offset % 3600, 60));
                $sign = $offset >= 0 ? '+' : "\u{2212}";
                $utcLabel = sprintf('UTC%s%02d:%02d', $sign, abs($hours), $minutes);
                $parts = explode('/', $currentTimezone);
                $city = str_replace('_', ' ', end($parts));

                // Insert at the correct position by offset
                $entry = ['value' => $currentTimezone, 'label' => sprintf('(%s) %s', $utcLabel, $city)];
                $inserted = false;

                foreach ($choices as $i => $c) {
                    $cZone = new \DateTimeZone($c['value']);
                    if ($cZone->getOffset($now) > $offset) {
                        array_splice($choices, $i, 0, [$entry]);
                        $inserted = true;
                        break;
                    }
                }

                if (!$inserted) {
                    $choices[] = $entry;
                }
            } catch (\Exception) {
                // Invalid timezone – ignore
            }
        }

        return $choices;
    }

    /**
     * Validates that a timezone string is a recognized IANA timezone.
     */
    private static function isValidTimezone(string $timezone): bool
    {
        try {
            new \DateTimeZone($timezone);

            return true;
        } catch (\Exception) {
            return false;
        }
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
