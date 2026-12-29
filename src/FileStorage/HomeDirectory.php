<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\FileStorage;

/**
 * Cross-platform home directory detection.
 */
final class HomeDirectory
{
    /**
     * @throws \RuntimeException If the home directory is unknown
     */
    public static function get(): string
    {
        // HOME is used on Unix/Linux/Mac, USERPROFILE on Windows
        foreach (['HOME', 'USERPROFILE'] as $variable) {
            $home = getenv($variable);
            if ($home !== false && $home !== '') {
                return $home;
            }
        }

        // Try HOMEDRIVE + HOMEPATH (Windows)
        $homeDrive = getenv('HOMEDRIVE');
        $homePath = getenv('HOMEPATH');
        if ($homeDrive !== false && $homePath !== false) {
            return $homeDrive . $homePath;
        }

        // Cron jobs and minimal environments often have no HOME, but the system knows the directory of the user.
        // Tests must never get the real directory of the developer.
        $isTest = getenv('PHPUNIT_RUNNING') !== false;
        if (!$isTest && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $home = posix_getpwuid(posix_geteuid())['dir'] ?? '';
            if ($home !== '') {
                return $home;
            }
        }

        throw new \RuntimeException(
            'Your home directory is unknown, so zebra cannot find its data. ' .
            'Set the HOME environment variable and try again.'
        );
    }
}
