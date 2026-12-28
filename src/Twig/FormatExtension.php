<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\SettingsService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * The filter `format_date`: a date in the configured `appearance.date_format`. Unlike AppExtension's `user_time`/`user_date`, it does no timezone conversion.
 *
 * @see SettingsService the `appearance.date_format` setting
 */
class FormatExtension extends AbstractExtension
{
    public function __construct(
        private SettingsService $settingsService,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('format_date', $this->formatDate(...)),
        ];
    }

    /**
     * Format a date according to system settings.
     */
    public function formatDate(string|\DateTimeInterface|null $date): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        if (is_string($date)) {
            try {
                $date = new \DateTimeImmutable($date);
            } catch (\Exception) {
                return $date;
            }
        }

        $format = $this->settingsService->get('appearance.date_format', 'Y-m-d');

        return $date->format($format);
    }
}
