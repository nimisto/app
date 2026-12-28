<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\PublicIdService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig extension for encoding database IDs to public IDs.
 */
class PublicIdExtension extends AbstractExtension
{
    public function __construct(
        private PublicIdService $publicIdService,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('public_id', $this->publicId(...)),
        ];
    }

    /**
     * Encode a database ID to a public ID for use in URLs.
     *
     * Usage in Twig:
     *   {{ path('zone_show', { publicId: public_id('zone', zone.id) }) }}
     */
    public function publicId(string $entityType, int $id): string
    {
        return $this->publicIdService->encode($entityType, $id);
    }
}
