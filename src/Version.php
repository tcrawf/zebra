<?php

declare(strict_types=1);

namespace Tcrawf\Zebra;

/**
 * Application version information.
 */
final class Version
{
    public const string VERSION = '2.1.0-rc.1';

    /**
     * Get the current application version.
     *
     * @return string
     */
    public static function getVersion(): string
    {
        return self::VERSION;
    }
}
