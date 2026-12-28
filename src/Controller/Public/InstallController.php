<?php

declare(strict_types=1);

namespace App\Controller\Public;

use App\Service\Dns\IdnNormalizer;
use App\Service\SettingsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves the CLI installer that `get.<domain>/cli` points at, and the version it asks for.
 *
 * `curl -sL https://get.<domain>/cli | sh` runs the answer at once, and the script then
 * installs a binary, so both come from the installation the reader chose and not from a
 * third party. `cli()` hands out the script, `latest()` names the version held on disk,
 * and nginx serves the archives from the artifacts directory. The version comes from the
 * disk, so an installation can never advertise an archive it does not have.
 *
 * The domain is interpolated into a shell script, so it is validated as a hostname first
 * and the response fails if it is not one.
 *
 * @see SettingsService::getSiteDomain() where the domain comes from
 */
class InstallController extends AbstractController
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/templates/public/install/cli.sh')]
        private readonly string $scriptPath,
        #[Autowire('%cli_artifacts_dir%')]
        private readonly string $artifactsDir,
        private readonly SettingsService $settings,
    ) {
    }

    /**
     * The install script, as `text/plain` so a browser shows it instead of downloading it.
     *
     * Not locale-prefixed: an installer has no locale.
     *
     * @throws ServiceUnavailableHttpException when `APP_URL` holds no usable hostname
     */
    #[Route('/cli', name: 'public_install_cli', methods: ['GET'])]
    public function cli(): Response
    {
        if (!is_file($this->scriptPath)) {
            throw $this->createNotFoundException();
        }

        $script = str_replace(
            '%site_domain%',
            $this->siteDomain(),
            (string) file_get_contents($this->scriptPath),
        );

        return new Response(
            $script,
            Response::HTTP_OK,
            [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Cache-Control' => 'public, max-age=300',
            ],
        );
    }

    /**
     * The CLI version this instance holds, as a bare `vX.Y.Z` line.
     *
     * This is the first thing the install script asks for, and the answer is
     * read off the disk that will serve the archive a moment later - not from a
     * release feed, which could name a version this host has not mirrored yet.
     *
     * 404 while the artifacts directory is empty: an installer that stops with
     * "could not detect latest version" is a better outcome than one that goes
     * on to request an archive nothing can deliver.
     */
    #[Route('/cli/latest', name: 'public_install_cli_latest', methods: ['GET'])]
    public function latest(): Response
    {
        $version = $this->heldVersion();

        if ($version === null) {
            throw $this->createNotFoundException();
        }

        return new Response(
            $version . "\n",
            Response::HTTP_OK,
            [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Cache-Control' => 'public, max-age=300',
            ],
        );
    }

    /**
     * The panel's domain, refused unless it is a hostname.
     *
     * The value ends up inside double quotes in a script that is executed, and
     * `parse_url()` returns `a$(id).example` as a host without complaint. It is
     * lowercased, stripped of a trailing dot and punycoded, then matched against letters,
     * digits, hyphens and dots at standard lengths. Anything else fails the response, and so does an IP address: an
     * installation whose DNS is not ready has no `get.` and `api.` hosts yet.
     *
     * @throws ServiceUnavailableHttpException when the value is unusable
     */
    private function siteDomain(): string
    {
        $domain = strtolower(
            IdnNormalizer::toAscii(rtrim($this->settings->getSiteDomain(), '.')) ?? '',
        );

        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        // Anchored with \z, never $: PCRE matches $ before a final newline too,
        // and this value is interpolated into a double-quoted shell string.
        if (preg_match('/^(?=.{1,253}\z)' . $label . '(?:\.' . $label . ')*\z/', $domain) !== 1
            || filter_var($domain, \FILTER_VALIDATE_IP) !== false
        ) {
            throw new ServiceUnavailableHttpException(
                null,
                'APP_URL holds no usable hostname, so the install script cannot be rendered safely.',
            );
        }

        return $domain;
    }

    /**
     * The highest complete stable release under the artifacts directory, or
     * `null`.
     *
     * A directory counts only once its `checksums.txt` is in place, which is
     * the last file `sync-cli-artifacts.sh` publishes. That makes a half-copied
     * release invisible instead of installable-but-unverifiable.
     *
     * Only plain `vMAJOR.MINOR.PATCH` is recognised, and the parts are compared
     * as integers rather than through `version_compare()`. Both restrictions
     * exist because this value is what every customer's `curl … | sh` installs:
     * `version_compare()` ranks `1.0.0-rc1` above `0.9.9`, so a prerelease
     * directory left in place would become the public download, and it ranks
     * `1.0.0+build.1` *below* `1.0.0`, which semver says should be the same
     * version. Neither shape has a right answer here, so neither is served -
     * `sync-cli-artifacts.sh` refuses to publish one for the same reason.
     */
    private function heldVersion(): ?string
    {
        $dir = $this->artifactsDir . '/cli';
        if (!is_dir($dir)) {
            return null;
        }

        $latest = null;
        $latestParts = [];

        foreach (scandir($dir) ?: [] as $entry) {
            if (preg_match('/^v(\d+)\.(\d+)\.(\d+)$/', $entry, $m) !== 1) {
                continue;
            }
            if (!is_file($dir . '/' . $entry . '/checksums.txt')) {
                continue;
            }

            $parts = [(int) $m[1], (int) $m[2], (int) $m[3]];
            if ($latest === null || $parts > $latestParts) {
                $latest = $entry;
                $latestParts = $parts;
            }
        }

        return $latest;
    }
}
