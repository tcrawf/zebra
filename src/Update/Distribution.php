<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Update;

/**
 * The form in which zebra is installed: as PHAR, or as standalone executable that contains the PHP runtime.
 */
final readonly class Distribution
{
    /** PHP_SAPI of the runtime in the standalone executables (phpmicro) */
    private const string STANDALONE_SAPI = 'micro';

    /**
     * @param string $assetName File name in the GitHub release
     * @param bool $isStandalone Whether the file runs without an installed PHP
     */
    private function __construct(public string $assetName, public bool $isStandalone)
    {
    }

    /**
     * The names must match the files that the release workflow publishes.
     */
    public static function detect(
        string $sapi = PHP_SAPI,
        string $osFamily = PHP_OS_FAMILY,
        ?string $machine = null
    ): self {
        if ($sapi !== self::STANDALONE_SAPI) {
            return new self('zebra.phar', false);
        }

        $os = $osFamily === 'Darwin' ? 'macos' : strtolower($osFamily);
        $machine = strtolower($machine ?? php_uname('m'));
        $architecture = match ($machine) {
            'amd64', 'x64' => 'x86_64',
            'arm64' => 'aarch64',
            default => $machine,
        };

        return new self(
            sprintf('zebra-%s-%s%s', $os, $architecture, $osFamily === 'Windows' ? '.exe' : ''),
            true
        );
    }
}
