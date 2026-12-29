<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Update;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

/**
 * Updates an installed zebra (PHAR or standalone executable) from the GitHub releases of the project.
 */
final class SelfUpdater implements SelfUpdaterInterface
{
    private const string REPOSITORY = 'tcrawf/zebra';
    private const string LATEST_RELEASE_URL = 'https://api.github.com/repos/' . self::REPOSITORY . '/releases/latest';
    private const string RELEASES_URL = 'https://github.com/' . self::REPOSITORY . '/releases/';

    private readonly ClientInterface $client;
    private readonly Distribution $distribution;

    /**
     * The client must not be the one from HttpClientFactory: that one sends the Zebra API token with every request.
     */
    public function __construct(?ClientInterface $client = null, ?Distribution $distribution = null)
    {
        $this->client = $client ?? new Client();
        $this->distribution = $distribution ?? Distribution::detect();
    }

    public function getLatestRelease(): Release
    {
        try {
            $body = (string) $this->client->request('GET', self::LATEST_RELEASE_URL, [
                RequestOptions::HEADERS => ['Accept' => 'application/vnd.github+json'],
                RequestOptions::TIMEOUT => 15,
            ] + $this->getRequestOptions())->getBody();
        } catch (GuzzleException $e) {
            throw new \RuntimeException('Could not look up the latest release: ' . $this->describe($e), 0, $e);
        }

        $data = json_decode($body, true);
        $tag = is_array($data) ? ($data['tag_name'] ?? null) : null;
        if (!is_string($tag) || preg_match('/^v?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?)$/D', $tag, $matches) !== 1) {
            throw new \RuntimeException('Could not look up the latest release: unexpected answer from GitHub.');
        }

        $downloadUrl = null;
        $sha256 = null;
        foreach (is_array($data['assets'] ?? null) ? $data['assets'] : [] as $asset) {
            if (!is_array($asset) || ($asset['name'] ?? null) !== $this->distribution->assetName) {
                continue;
            }
            $downloadUrl = is_string($asset['browser_download_url'] ?? null) ? $asset['browser_download_url'] : null;
            $digest = is_string($asset['digest'] ?? null) ? $asset['digest'] : '';
            $sha256 = preg_match('/^sha256:([0-9a-f]{64})$/D', $digest, $digestMatches) === 1
                ? $digestMatches[1]
                : null;
            break;
        }

        return new Release($matches[1], self::RELEASES_URL . 'tag/' . $tag, $downloadUrl, $sha256);
    }

    public function update(Release $release, string $installedPath): void
    {
        if ($release->downloadUrl === null) {
            throw new \RuntimeException(
                sprintf('Release %s has no %s to download.', $release->version, $this->distribution->assetName)
            );
        }
        if (!str_starts_with($release->downloadUrl, self::RELEASES_URL . 'download/')) {
            throw new \RuntimeException('The download URL does not belong to the zebra project.');
        }
        if ($release->sha256 === null) {
            throw new \RuntimeException(
                sprintf('Release %s has no checksum, the download cannot be verified.', $release->version)
            );
        }

        // Replace the file itself, not a symlink that points to it
        $targetPath = realpath($installedPath);
        if ($targetPath === false) {
            throw new \RuntimeException(sprintf('File not found: %s', $installedPath));
        }

        // The new file must be in the same directory, otherwise it cannot be moved into place atomically
        $directory = dirname($targetPath);
        if (!is_writable($directory)) {
            throw new \RuntimeException(sprintf('Directory is not writable: %s', $directory));
        }
        $newPath = $directory . DIRECTORY_SEPARATOR . '.zebra-update-' . bin2hex(random_bytes(8));
        if (PHP_OS_FAMILY === 'Windows' && $this->distribution->isStandalone) {
            // Windows only starts files with a known extension
            $newPath .= '.exe';
        }

        try {
            $this->download($release->downloadUrl, $newPath);

            $actualSha256 = hash_file('sha256', $newPath);
            if ($actualSha256 === false || !hash_equals($release->sha256, $actualSha256)) {
                throw new \RuntimeException('The checksum of the download does not match, it was discarded.');
            }

            // A standalone executable needs its permissions before it can be started
            $permissions = fileperms($targetPath);
            if (!chmod($newPath, $permissions === false ? 0755 : $permissions & 0777)) {
                throw new \RuntimeException('Could not set the permissions of the new version.');
            }

            $this->assertRuns($newPath, $release->version);
            $this->replace($targetPath, $newPath);
        } finally {
            if (is_file($newPath)) {
                unlink($newPath);
            }
        }
    }

    private function download(string $url, string $path): void
    {
        try {
            $this->client->request('GET', $url, [
                RequestOptions::SINK => $path,
                RequestOptions::TIMEOUT => 300,
            ] + $this->getRequestOptions());
        } catch (GuzzleException $e) {
            throw new \RuntimeException('Could not download the new version: ' . $this->describe($e), 0, $e);
        }
    }

    private function replace(string $targetPath, string $newPath): void
    {
        $oldPath = null;
        if (PHP_OS_FAMILY === 'Windows' && $this->distribution->isStandalone) {
            // Windows does not overwrite or delete a running program, but it can be renamed.
            // The renamed file is still in use here, so the next update deletes it.
            $oldPath = $targetPath . '.old';
            if (is_file($oldPath)) {
                @unlink($oldPath);
            }
            if (!@rename($targetPath, $oldPath)) {
                throw new \RuntimeException(sprintf('Could not replace %s', $targetPath));
            }
        }

        if (@rename($newPath, $targetPath)) {
            return;
        }
        if ($oldPath !== null && !@rename($oldPath, $targetPath)) {
            throw new \RuntimeException(
                sprintf('Could not replace %s, the previous version is now %s', $targetPath, $oldPath)
            );
        }

        throw new \RuntimeException(sprintf('Could not replace %s', $targetPath));
    }

    /**
     * Start the download once, e.g. to notice that a PHAR needs a newer PHP version.
     */
    private function assertRuns(string $path, string $expectedVersion): void
    {
        // "list" keeps the migration check and the daily backup from running
        $command = sprintf(
            '%s list --version --no-ansi --no-interaction 2>&1',
            $this->distribution->isStandalone
                ? escapeshellarg($path)
                : escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path)
        );
        $lines = [];
        $exitCode = 1;
        exec($command, $lines, $exitCode);
        $output = implode("\n", $lines);

        if ($exitCode !== 0 || preg_match('/^zebra ' . preg_quote($expectedVersion, '/') . '\s*$/m', $output) !== 1) {
            throw new \RuntimeException(
                sprintf("The new version does not run on this system, it was discarded.\n%s", trim($output))
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getRequestOptions(): array
    {
        return [
            RequestOptions::CONNECT_TIMEOUT => 10,
            RequestOptions::ALLOW_REDIRECTS => ['max' => 5, 'protocols' => ['https']],
        ];
    }

    private function describe(GuzzleException $exception): string
    {
        if ($exception instanceof BadResponseException) {
            $status = $exception->getResponse()->getStatusCode();

            return match ($status) {
                403, 429 => sprintf('GitHub refused the request (HTTP %d), try again later.', $status),
                404 => 'not found on GitHub (HTTP 404).',
                default => sprintf('GitHub answered with HTTP %d.', $status),
            };
        }

        return $exception->getMessage();
    }
}
