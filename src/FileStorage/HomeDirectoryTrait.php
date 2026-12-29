<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\FileStorage;

/**
 * Trait providing cross-platform home directory detection.
 */
trait HomeDirectoryTrait
{
    /**
     * Get the user's home directory in a cross-platform way.
     *
     * @return string
     * @throws \RuntimeException If the home directory is unknown
     */
    protected function getHomeDirectory(): string
    {
        return HomeDirectory::get();
    }
}
