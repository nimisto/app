<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\NsGroupServerRepository;
use App\Repository\UserNsAliasRepository;
use App\Repository\UserRepository;
use App\Validator\ValidationHelper;

/**
 * Resolves the *effective* nameserver hostnames and SOA contact email for a
 * user's zones: white-label users (`ns_aliases` feature) can override the NS group's
 * server hostnames and SOA email with their own; everyone else falls back to
 * the group defaults. Also the CRUD for a user's NS aliases and SOA contact.
 *
 * Owns the entitlement policy for this capability in {@see shouldApplyAliases()}:
 * creating white-label configuration needs the feature, an existing one keeps
 * serving without it. Alias rows and the SOA contact are **retained** when the
 * feature is withdrawn (nothing purges them) and take effect again if the flag
 * returns.
 *
 * @see ZoneService consumes the effective hostnames / SOA email when building rrsets
 * @see \App\Repository\UserNsAliasRepository the `user_ns_aliases` table
 */
class NsAliasService
{
    public function __construct(
        private UserNsAliasRepository $aliasRepository,
        private NsGroupServerRepository $nsGroupServerRepository,
        private UserRepository $userRepository,
    ) {
    }

    /**
     * Get effective NS hostnames for zone creation.
     * Uses aliases when available, otherwise falls back to server hostnames.
     *
     * @param array<array{hostname: string, id: int}> $servers
     * @return array<string> List of NS hostnames (with trailing dot)
     */
    public function getEffectiveNsHostnames(int $userId, int $nsGroupId, array $servers, bool $useAliases = true): array
    {
        $aliases = [];

        if ($useAliases) {
            $aliases = $this->aliasRepository->findByUserAndGroup($userId, $nsGroupId);
        }

        return array_map(
            function (array $server) use ($aliases): string {
                $serverId = (int) $server['id'];
                $hostname = isset($aliases[$serverId])
                    ? $aliases[$serverId]
                    : $server['hostname'];

                return rtrim($hostname, '.') . '.';
            },
            $servers
        );
    }

    /**
     * Get the SOA contact email (RNAME) to use for a user's zones.
     *
     * Mirrors getEffectiveNsHostnames: when the user is on a white-label
     * (ns_aliases) plan and has set their own SOA contact, use it; otherwise
     * fall back to the NS group's admin email. Returning null lets the caller
     * fall back further (soaRname -> admin.{zone}).
     */
    public function getEffectiveSoaEmail(int $userId, ?string $nsGroupAdminEmail, bool $useAliases): ?string
    {
        if ($useAliases) {
            $userEmail = $this->getSoaAdminEmail($userId);
            if ($userEmail !== null && $userEmail !== '') {
                return $userEmail;
            }
        }

        return $nsGroupAdminEmail;
    }

    /**
     * Read the user's custom SOA contact email (null when unset).
     */
    public function getSoaAdminEmail(int $userId): ?string
    {
        $user = $this->userRepository->findById($userId);
        $email = $user['soa_admin_email'] ?? null;

        return is_string($email) && $email !== '' ? $email : null;
    }

    /**
     * Persist the user's custom SOA contact email. Pass null/empty to clear it.
     */
    public function setSoaAdminEmail(int $userId, ?string $email): void
    {
        $email = $email !== null ? trim($email) : '';
        $this->userRepository->update($userId, ['soa_admin_email' => $email !== '' ? $email : null]);
    }

    /**
     * Check if user has any NS aliases configured.
     */
    public function hasAliases(int $userId): bool
    {
        return $this->aliasRepository->hasAliases($userId);
    }

    /**
     * Whether the user has a white-label configuration in place at all: at least
     * one NS alias, or a custom SOA contact. Both are rewritten by the same code
     * path, so they are one state as far as a zone's apex is concerned.
     */
    public function hasWhiteLabelConfiguration(int $userId): bool
    {
        return $this->hasAliases($userId) || $this->getSoaAdminEmail($userId) !== null;
    }

    /**
     * Whether a zone sync should apply the user's white-label NS hostnames and SOA
     * contact – the `$useAliases` argument for {@see getEffectiveNsHostnames()} and
     * {@see getEffectiveSoaEmail()}.
     *
     * True when the user's group grants `ns_aliases`, **and also** when it does not but the
     * user already has a configuration in place. That second clause is the point of
     * this method: the flag is consumed at *sync* time, not at save time, so without
     * it removing the flag would not disable a page – it would silently rewrite the
     * apex NS rrset and the SOA RNAME of every zone the user owns back to our
     * hostnames, at the next unrelated re-sync (an admin NS-server edit, a retried
     * failed write, a group reconcile), while the customer's registrar delegation
     * still points at their own nameservers. That is a delegation inconsistency we
     * would have introduced in a paying customer's zone, at an unpredictable moment,
     * with no notification: an outage disguised as a sync.
     *
     * So an existing configuration keeps serving until it is deliberately changed,
     * and only *new* configuration is gated – at the one place it is created,
     * {@see \App\Controller\Settings\NsAliasController}, which still requires the
     * flag to save or re-apply. This is the same "creation is gated, existing
     * resources keep working" rule the DNSSEC and slave-zone capabilities follow.
     *
     * @param bool $groupGrantsAliases whether the owner's group grants `ns_aliases`
     */
    public function shouldApplyAliases(int $userId, bool $groupGrantsAliases): bool
    {
        if ($groupGrantsAliases) {
            return true;
        }

        return $this->hasWhiteLabelConfiguration($userId);
    }

    /**
     * Save user's NS aliases.
     *
     * @param array<int, string> $aliases [ns_server_id => alias_hostname]
     * @return array<string> Validation errors (empty = success)
     */
    public function saveAliases(int $userId, array $aliases): array
    {
        $errors = [];

        // Filter out empty values
        $aliases = array_filter($aliases, fn (string $v): bool => $v !== '');

        // Validate each alias
        foreach ($aliases as $serverId => $hostname) {
            $hostname = mb_strtolower(trim($hostname));
            $hostname = rtrim($hostname, '.');
            $aliases[$serverId] = $hostname;

            if (!ValidationHelper::isValidFqdn($hostname)) {
                $errors[] = sprintf('Invalid hostname: %s', $hostname);
            }
        }

        if ($errors !== []) {
            return $errors;
        }

        $this->aliasRepository->syncAliases($userId, $aliases);

        return [];
    }

    /**
     * Get all NS servers available to a user with current alias values.
     *
     * @return array<array{id: int, hostname: string, name: string, alias: string|null}>
     */
    public function getServersWithAliases(int $userId, ?int $userGroupId): array
    {
        $servers = $this->nsGroupServerRepository->findServersForUserGroup($userGroupId);

        $currentAliases = $this->aliasRepository->findByUserId($userId);
        $aliasMap = [];
        foreach ($currentAliases as $alias) {
            $aliasMap[(int) $alias['ns_server_id']] = $alias['alias_hostname'];
        }

        $result = [];
        $seen = [];
        foreach ($servers as $server) {
            $serverId = (int) $server['id'];
            if (isset($seen[$serverId])) {
                continue;
            }
            $seen[$serverId] = true;

            $result[] = [
                'id' => $serverId,
                'hostname' => $server['hostname'],
                'name' => $server['name'],
                'alias' => $aliasMap[$serverId] ?? null,
            ];
        }

        return $result;
    }
}
