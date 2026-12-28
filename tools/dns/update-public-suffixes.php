<?php

declare(strict_types=1);

/**
 * Writes config/public-suffixes.txt from the Public Suffix List: the ICANN section, rules with at least two labels, in ACE.
 *
 *   curl -fsS https://publicsuffix.org/list/public_suffix_list.dat | php tools/dns/update-public-suffixes.php
 */

$source = (string) stream_get_contents(\STDIN);

if (preg_match('/===BEGIN ICANN DOMAINS===(.*)\/\/ ===END ICANN DOMAINS===/s', $source, $section) !== 1
    || preg_match('/^\/\/ VERSION: (\S+)/m', $source, $version) !== 1) {
    fwrite(\STDERR, "This is not the Public Suffix List.\n");
    exit(1);
}

$rules = [];

foreach (explode("\n", $section[1]) as $line) {
    $line = trim($line);

    if ($line === '' || str_starts_with($line, '//') || !str_contains($line, '.')) {
        continue;
    }

    preg_match('/^(!|\*\.)?(.+)$/', $line, $part);
    $ace = idn_to_ascii($part[2], \IDNA_NONTRANSITIONAL_TO_ASCII, \INTL_IDNA_VARIANT_UTS46);

    if ($ace === false) {
        fwrite(\STDERR, "Cannot convert: $line\n");
        exit(1);
    }

    $rules[] = $part[1] . $ace;
}

if (count($rules) < 1000) {
    fwrite(\STDERR, "Too few rules, the file stays as it is.\n");
    exit(1);
}

sort($rules);

file_put_contents(__DIR__ . '/../../config/public-suffixes.txt', <<<HEAD
// This Source Code Form is subject to the terms of the Mozilla Public
// License, v. 2.0. If a copy of the MPL was not distributed with this
// file, You can obtain one at https://mozilla.org/MPL/2.0/.
//
// Derived from https://publicsuffix.org/list/public_suffix_list.dat, version {$version[1]}:
// the ICANN section, rules with at least two labels, in ACE. Written by tools/dns/update-public-suffixes.php.

HEAD . implode("\n", $rules) . "\n");

printf("%d rules, version %s\n", count($rules), $version[1]);
