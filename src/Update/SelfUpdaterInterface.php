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
     * Download the matching file of a release, verify it and replace the installed file with it.
     * The installed file stays untouched if any step fails.
     *
     * @param Release $release
     * @param string $installedPath Path of the PHAR or standalone executable to replace
     * @throws \RuntimeException If the update fails
     */
    public function update(Release $release, string $installedPath): void;
}
