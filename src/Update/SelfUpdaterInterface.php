<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Update;

interface SelfUpdaterInterface
{
    /**
     * Get the latest stable release.
     *
     * @throws \RuntimeException If the release cannot be looked up
     */
    public function getLatestRelease(): Release;

    /**
     * Download the PHAR of a release, verify it and replace the given PHAR with it.
     * The existing PHAR stays untouched if any step fails.
     *
     * @param Release $release
     * @param string $pharPath Path of the PHAR to replace
     * @throws \RuntimeException If the update fails
     */
    public function update(Release $release, string $pharPath): void;
}
