<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Process;

interface ZebraLauncherInterface
{
    /**
     * Run a zebra command in the current terminal.
     *
     * @param string $path PHAR, standalone executable or bin/zebra
     * @param list<string> $arguments
     * @return int Exit code
     */
    public function run(string $path, array $arguments): int;

    /**
     * @param string $path PHAR, standalone executable or bin/zebra
     * @return string|null Null if the file is not a zebra that runs on this system
     */
    public function getVersion(string $path): ?string;
}
