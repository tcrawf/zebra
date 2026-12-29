<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Update;

final class FileReplacer
{
    /**
     * Move a new version into the place of the installed one.
     *
     * @param string $targetPath Does not have to exist
     * @param string $newPath Must be in the same directory
     * @param bool $isStandalone Whether the files are standalone executables
     * @throws \RuntimeException If the file cannot be replaced. The previous version stays in place, if possible.
     */
    public static function replace(string $targetPath, string $newPath, bool $isStandalone): void
    {
        $oldPath = null;
        if (PHP_OS_FAMILY === 'Windows' && $isStandalone && is_file($targetPath)) {
            // Windows does not overwrite or delete a running program, but it can be renamed.
            // The renamed file can still be in use here, so the next update deletes it.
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

        throw new \RuntimeException(sprintf('Could not write %s', $targetPath));
    }
}
