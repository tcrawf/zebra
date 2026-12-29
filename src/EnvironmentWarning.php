<?php

declare(strict_types=1);

namespace Tcrawf\Zebra;

/**
 * Warnings about the environment, written to the error output before a command runs.
 */
final class EnvironmentWarning
{
    public static function write(string $message): void
    {
        // The shell completion merges the error output into its suggestions
        $isCompletion = ($_SERVER['argv'][1] ?? null) === '_complete';
        if ($isCompletion || getenv('PHPUNIT_RUNNING') !== false) {
            return;
        }

        fwrite(STDERR, 'Warning: ' . $message);
    }
}
