<?php

declare(strict_types=1);

namespace App\Service;

use Hashids\Hashids;

/**
 * Encodes/decodes opaque public IDs for database row IDs exposed in URLs and
 * API responses. Each entity type gets its own keyspace (so the same numeric
 * id yields different strings per type and ids are non-sequential), hiding
 * record counts and blocking enumeration. Reversible and stable: the same
 * (type, id) always maps to the same string and back.
 *
 * Decoding is total - an unknown, malformed or wrong-type string returns null
 * rather than throwing, so controllers treat a bad id as a 404. Unknown entity
 * types fall back to the type name itself as the keyspace separator.
 *
 * @see \App\Twig\PublicIdExtension the `public_id()` Twig function (encode side)
 * @see \App\Controller\Api\V1\AbstractApiController encodePublicId()/resolveEntityId() in the API envelope
 */
class PublicIdService
{
    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    private const MIN_LENGTH = 8;

    /**
     * Entity type prefixes for creating unique salts per entity.
     */
    private const ENTITY_PREFIXES = [
        'zone' => 'zn',
        'ns_server' => 'ns',
        'api_key' => 'ak',
        'record' => 'rc',
        'notification' => 'nf',
        'blacklist' => 'bl',
        'problem' => 'pr',
        'webhook' => 'wh',
        'webhook_delivery' => 'wd',
    ];

    /** @var array<string, Hashids> */
    private array $hashidsInstances = [];

    public function __construct(
        private string $publicIdSalt,
    ) {
    }

    /**
     * Encodes a row id into its opaque public id for the given entity type
     * (e.g. `zone`, `record`, `api_key` - see ENTITY_PREFIXES).
     *
     * @param string $entityType keyspace selector (one of ENTITY_PREFIXES, else its own name)
     * @return string a min-8-char alphanumeric public id
     */
    public function encode(string $entityType, int $id): string
    {
        return $this->getHashids($entityType)->encode($id);
    }

    /**
     * Decodes a public id back to its row id, or null when the string is empty,
     * malformed, or does not belong to this entity type's keyspace.
     *
     * @return int|null the decoded row id, or null if invalid for $entityType
     */
    public function decode(string $entityType, string $publicId): ?int
    {
        if ($publicId === '') {
            return null;
        }

        $decoded = $this->getHashids($entityType)->decode($publicId);

        if (count($decoded) !== 1) {
            return null;
        }

        return (int) $decoded[0];
    }

    /**
     * Whether $publicId decodes to a valid row id for the given entity type.
     */
    public function isValid(string $entityType, string $publicId): bool
    {
        return $this->decode($entityType, $publicId) !== null;
    }

    /**
     * Lazily builds (and memoises) the per-entity-type codec, so each type
     * encodes into a distinct, non-overlapping keyspace.
     */
    private function getHashids(string $entityType): Hashids
    {
        if (!isset($this->hashidsInstances[$entityType])) {
            $prefix = self::ENTITY_PREFIXES[$entityType] ?? $entityType;
            $salt = $this->publicIdSalt . ':' . $prefix;

            $this->hashidsInstances[$entityType] = new Hashids(
                $salt,
                self::MIN_LENGTH,
                self::ALPHABET
            );
        }

        return $this->hashidsInstances[$entityType];
    }
}
