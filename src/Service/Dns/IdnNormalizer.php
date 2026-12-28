<?php

declare(strict_types=1);

namespace App\Service\Dns;

/**
 * The single boundary that converts internationalized (national) domain names
 * between their canonical ACE (punycode, `xn--…`) form and their Unicode
 * display form. Storage is always ACE – `педсайт.рф` is stored, queried, and
 * sent to PowerDNS as `xn--80ahcs0aoj.xn--p1ai`; the panel converts back to
 * Unicode only for display. Every call site that persists or displays a zone or
 * record name goes through here, so the ACE/Unicode rule lives in exactly one
 * place.
 *
 * A thin, pure-function wrapper over ext-intl's `idn_to_ascii` / `idn_to_utf8`,
 * using UTS46 non-transitional processing (the same flags as the public
 * DNS-tools domain validator). It holds no state, touches no DB or config, and
 * mirrors PHP's own global `idn_*` functions. It is deliberately **static**:
 * it must be callable from the static validator helpers
 * (`DomainNameValidator::isValid()`, `HostnameValidator::isValid()`) and from a
 * Twig filter without dependency-injection plumbing. That makes it an accepted
 * exception to the "inject collaborators" convention – it is a stateless
 * utility, not a service collaborator.
 *
 * @see \App\Validator\DomainNameValidator IDN-aware domain validation
 * @see \App\Validator\HostnameValidator IDN-aware hostname validation
 * @see \App\Service\ZoneService stores the ACE zone name
 * @see \App\Service\RecordService converts record names/targets to ACE
 */
final class IdnNormalizer
{
    /**
     * Maximum length of a DNS name in octets, excluding the trailing dot
     * (RFC 1035 §3.1). Both the ASCII input and the produced ACE are capped
     * against this before being accepted.
     */
    private const MAX_LENGTH = 253;

    /**
     * Convert a domain or host name to its canonical ACE (punycode) form for
     * storage. Idempotent: an already-ACE or pure-ASCII name is returned
     * unchanged, so calling this again at any boundary is safe.
     *
     * @param string $name a domain/host name, or a record-name sentinel
     *                     (`@`, `*`, `''`, `_dmarc`, `in-addr.arpa`, …)
     * @return string|null the ACE form (lowercased by ICU for IDN input), or
     *                     null when the name is empty, over-long, or not a
     *                     convertible IDN (ICU rejects it)
     */
    public static function toAscii(string $name): ?string
    {
        // Never call idn_to_ascii('') – ext-intl throws a ValueError on it.
        if ($name === '') {
            return null;
        }

        // Pure ASCII (no byte outside printable \x20-\x7E): already in a
        // DNS-presentable form. Short-circuit BEFORE idn_to_ascii so record
        // sentinels (@, *, ., _dmarc, _sip._tcp, in-addr.arpa) and already-ACE
        // labels pass through untouched, and the empty-label edge in a formed
        // ASCII name (e.g. "a..b") never triggers a UTS46 ValueError. Per-label
        // length here is the caller's PATTERN/isValidHostname concern; only the
        // 253-octet total is enforced.
        if (preg_match('/[^\x20-\x7E]/', $name) !== 1) {
            return strlen($name) <= self::MAX_LENGTH ? $name : null;
        }

        // A non-ASCII (internationalized) label is present. Guard the length in
        // characters first, then convert via UTS46 non-transitional processing.
        // ICU lowercases the result and enforces the per-label 63-octet limit,
        // returning false on any violation.
        if (mb_strlen($name) > self::MAX_LENGTH) {
            return null;
        }

        $ace = idn_to_ascii($name, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

        if ($ace === false || strlen($ace) > self::MAX_LENGTH) {
            return null;
        }

        return $ace;
    }

    /**
     * Convert a stored ACE (punycode) name to its Unicode display form. Never
     * throws and is a safe no-op on ASCII, already-Unicode, or a legacy/garbled
     * `xn--` value (returns the input unchanged when ICU cannot decode it), so
     * it is always safe to apply in a template.
     */
    public static function toUnicode(string $name): string
    {
        if ($name === '') {
            return '';
        }

        $unicode = idn_to_utf8($name, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46);

        return $unicode === false ? $name : $unicode;
    }
}
