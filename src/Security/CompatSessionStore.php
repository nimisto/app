<?php

declare(strict_types=1);

namespace App\Security;

use Psr\Cache\CacheItemPoolInterface;

/**
 * Issues and resolves opaque session tokens for the ISPmanager DNSmanager-compat
 * channel (`^/dnsmgr`). The DNSmanager protocol authenticates once via `func=auth`
 * and then sends the issued key as the `auth` parameter on every subsequent
 * request, rather than carrying an HTTP-session cookie, so the channel needs a
 * server-side token -> user-id map. Tokens are kept in the application cache with a
 * fixed TTL; ISPmanager transparently re-authenticates when a token expires.
 *
 * @see CompatAuthenticator resolves the `auth` token to a user on every request
 * @see \App\Controller\Api\Compat\CompatController issues a token on successful func=auth
 */
final class CompatSessionStore
{
    /** Token lifetime in seconds (24h); the client re-auths via func=auth on expiry. */
    private const TTL = 86400;

    private const PREFIX = 'compat_session.';

    public function __construct(private CacheItemPoolInterface $cache)
    {
    }

    /**
     * Issue a new opaque token bound to the user and to the secret they signed in with.
     *
     * @return string a 48-char hex token to return as the DNSmanager `<auth id>`
     */
    public function create(int $userId, string $secretHash): string
    {
        $token = bin2hex(random_bytes(24));

        $item = $this->cache->getItem(self::PREFIX . $token);
        $item->set(['user_id' => $userId, 'secret_hash' => $secretHash]);
        $item->expiresAfter(self::TTL);
        $this->cache->save($item);

        return $token;
    }

    /**
     * Resolve an `auth` token. The caller compares `secret_hash` with the account's current
     * one, so a new integration secret ends the sessions of the old one.
     *
     * @return array{user_id: int, secret_hash: string}|null null when the token is malformed, unknown, or expired
     */
    public function resolve(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }

        $item = $this->cache->getItem(self::PREFIX . $token);
        if (!$item->isHit()) {
            return null;
        }

        $session = $item->get();

        return is_array($session) ? $session : null;
    }
}
