<?php

declare(strict_types=1);

/**
 * Shared read of the Symfony route table for the standalone tools/ scripts.
 *
 * Two of them need it - the client/API drift gate and the API-reference
 * generator - and neither may boot the kernel, so both shell out to
 * `debug:router --format=json`. That mechanism used to live in each of them,
 * the same six lines twice, and the cost showed up the first time it had to
 * change: the inherited-verbosity bug was fixed in one copy and then in the
 * other. It has one owner here.
 *
 * What stays with the caller is policy: which routes it keeps, and what a
 * failure means to it. The drift gate hands the error back to code that
 * reports; the generator exits non-zero, because a reference regenerated from
 * an empty route table would silently publish an empty matrix.
 */

/**
 * Read the route table as `debug:router` reports it, without filtering.
 *
 * @return array{0: list<array<string, mixed>>, 1: string} the raw route rows,
 *     and an error message when the list came back empty
 */
function readRouteTable(string $appRoot): array
{
    // SHELL_VERBOSITY=0: a quiet caller (`composer -q` exports -1) otherwise silences
    // the console and debug:router returns nothing, failing on the caller, not the
    // content. stderr is discarded so an Xdebug notice cannot corrupt the JSON.
    $cmd = 'cd ' . escapeshellarg($appRoot)
        . ' && SHELL_VERBOSITY=0 php bin/console debug:router --format=json 2>/dev/null';
    $json = shell_exec($cmd);
    if (!is_string($json) || trim($json) === '') {
        return [[], 'could not read the route table (php bin/console debug:router produced nothing)'];
    }

    $data = json_decode($json, true);
    if (!is_array($data)) {
        return [[], 'debug:router returned something that is not JSON'];
    }

    return [array_values($data), ''];
}
