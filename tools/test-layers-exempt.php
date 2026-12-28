<?php

declare(strict_types=1);

/**
 * Project-local exemptions for the layering guard (`tools/test-layers.php`).
 *
 * The guard itself is a verbatim copy of the canon template, so declaring an
 * exemption inside it would fork the copy and cut this project off from every
 * later fix. They live here instead.
 *
 * **An entry exempts the whole file, not the test that earned it.** Every reason
 * below is a claim about the tests in that file *today*; a test added tomorrow
 * inherits the exemption in silence, and nothing re-checks the claim. So re-read
 * the reason whenever the file grows, and prefer removing the entry outright by
 * giving the service an injected-resolver seam.
 *
 * @return array<string, string> test file, relative to the app root => the reason it is safe
 */

return [
    'tests/Unit/Service/DnsHealthServiceTest.php' =>
        'Constructs DnsHealthService, whose NS-reachability probe is reached only through NS records supplied by the PowerDNS client - mocked here, and returning none, so the probe never runs.',
];
