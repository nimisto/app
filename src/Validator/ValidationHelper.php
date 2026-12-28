<?php

declare(strict_types=1);

namespace App\Validator;

/**
 * Stateless, general-purpose validation/sanitisation helpers used imperatively
 * from services and controllers (email, IP, URL, slug, phone, password
 * strength, Russian tax identifiers, money/TTL/port ranges). These are plain
 * static checks, distinct from the attribute-driven DNS constraints in
 * `Validator/{DomainName,Hostname,ValidTtl,ValidCaaTag,DnsRecord}`, which
 * plug into the Symfony Validator. A few methods are currently unwired (see the
 * individual notes) - kept as a ready toolkit, not removed.
 *
 */
class ValidationHelper
{
    /**
     * Validate email format.
     */
    public static function isValidEmail(string $email): bool
    {
        return filter_var($email, \FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Validate fully qualified domain name.
     */
    public static function isValidFqdn(string $fqdn): bool
    {
        // Remove trailing dot if present
        $fqdn = rtrim($fqdn, '.');

        if ($fqdn === '' || strlen($fqdn) > 253) {
            return false;
        }

        $labels = explode('.', $fqdn);

        if (count($labels) < 2) {
            return false;
        }

        foreach ($labels as $label) {
            if (strlen($label) === 0 || strlen($label) > 63) {
                return false;
            }

            // Label must start with alphanumeric, can contain hyphens, must end with alphanumeric
            if (!preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$/', $label)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validate IP address (IPv4 or IPv6). No production caller (unit-tested) -
     * callers use the type-specific isValidIpv4()/isValidIpv6() instead.
     */
    public static function isValidIpAddress(string $ip, bool $allowV6 = true): bool
    {
        $flags = \FILTER_FLAG_IPV4;

        if ($allowV6) {
            $flags |= \FILTER_FLAG_IPV6;
        }

        return filter_var($ip, \FILTER_VALIDATE_IP, $flags) !== false;
    }

    /**
     * Whether the value is an IP address a customer may point our infrastructure
     * at: a syntactically valid IPv4/IPv6 address that is **not** in a private or
     * reserved range (loopback, RFC 1918, link-local, multicast, …).
     *
     * The single source of the rule for primary-server addresses:
     * a slave zone's `master_ip` becomes an AXFR target for our nameservers, so a
     * private or reserved value turns zone creation into internal network probing
     * on TCP 53. Every surface that accepts a master IP from outside must run the
     * value through here – the panel form, the v1 API and the ISPmanager compat
     * channel each did their own `filter_var()` and two of the three got it wrong.
     */
    public static function isPublicIpAddress(string $ip): bool
    {
        return filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * Validate IPv4 address only.
     */
    public static function isValidIpv4(string $ip): bool
    {
        return filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) !== false;
    }

    /**
     * Validate IPv6 address only.
     */
    public static function isValidIpv6(string $ip): bool
    {
        return filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) !== false;
    }

    /**
     * Validate URL format.
     */
    public static function isValidUrl(string $url): bool
    {
        return filter_var($url, \FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Validate slug format (lowercase alphanumeric with hyphens).
     */
    public static function isValidSlug(string $slug): bool
    {
        // Must start with alphanumeric, can contain hyphens, must end with alphanumeric
        return preg_match('/^[a-z0-9][a-z0-9-]*[a-z0-9]$/', $slug) === 1
            || preg_match('/^[a-z0-9]$/', $slug) === 1; // Single character slug
    }

    /**
     * Check if string contains HTML tags.
     */
    public static function containsHtml(string $input): bool
    {
        return $input !== strip_tags($input);
    }

    /**
     * Validate port number (1-65535).
     */
    public static function isValidPort(int $port): bool
    {
        return $port >= 1 && $port <= 65535;
    }

    /**
     * Validate TTL value (0 to max signed 32-bit integer).
     */
    public static function isValidTtl(int $ttl): bool
    {
        return $ttl >= 0 && $ttl <= 2147483647;
    }

    /**
     * Validate password strength.
     * Requirements: min 10 chars, at least one lowercase, one uppercase, one digit, one special char.
     * Also rejects common passwords.
     *
     * @return true|string true if valid, or a translation key describing the failure
     */
    public static function validatePasswordStrength(string $password): true|string
    {
        if (strlen($password) < 10) {
            return 'validator.password.min_length';
        }

        if (!preg_match('/[a-z]/', $password)) {
            return 'validator.password.needs_lowercase';
        }

        if (!preg_match('/[A-Z]/', $password)) {
            return 'validator.password.needs_uppercase';
        }

        if (!preg_match('/[0-9]/', $password)) {
            return 'validator.password.needs_digit';
        }

        if (!preg_match('/[^a-zA-Z0-9]/', $password)) {
            return 'validator.password.needs_special';
        }

        if (self::isCommonPassword($password)) {
            return 'validator.password.too_common';
        }

        return true;
    }

    private static function isCommonPassword(string $password): bool
    {
        static $commonPasswords = [
            'password123', 'password1234', 'password12345', 'qwerty12345',
            'qwerty1234', 'letmein123', 'welcome123', 'admin12345',
            'admin1234', 'monkey1234', 'master1234', 'dragon1234',
            'login12345', 'princess123', 'football123', 'shadow1234',
            'sunshine123', 'trustno123', 'iloveyou123', 'batman1234',
            'access1234', 'hello12345', 'charlie123', 'donald1234',
            '1234567890a', 'a1234567890', 'qwerty123456', 'password1!',
            'changeme123', 'welcome1234', 'p@ssword123', 'p@ssw0rd123',
            'Pa$$w0rd123', 'Password123', 'Password1234', 'Passw0rd123',
            'Admin12345!', 'Qwerty12345', 'Abc123456!', 'Test1234567',
        ];

        $lower = strtolower($password);

        foreach ($commonPasswords as $common) {
            if (strtolower($common) === $lower) {
                return true;
            }
        }

        // Reject sequential/repeated patterns
        if (preg_match('/^(.)\1{5,}/', $password)) {
            return true;
        }

        return false;
    }
}
