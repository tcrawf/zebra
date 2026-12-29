<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Process;

use Tcrawf\Zebra\Config\EnvironmentSource;

/**
 * Starts zebra in a new process, e.g. to use a new version or changed settings.
 */
final class ZebraLauncher implements ZebraLauncherInterface
{
    public function run(string $path, array $arguments): int
    {
        $process = @proc_open(
            [...$this->getCommand($path), ...$arguments],
            [STDIN, STDOUT, STDERR],
            $pipes,
            null,
            EnvironmentSource::getForNewProcess()
        );

        return is_resource($process) ? proc_close($process) : 1;
    }

    public function getVersion(string $path): ?string
    {
        $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        // "list" keeps the migration check and the daily backup from running
        $process = @proc_open(
            [...$this->getCommand($path), 'list', '--version', '--no-ansi', '--no-interaction'],
            [['file', $nullDevice, 'r'], ['pipe', 'w'], ['file', $nullDevice, 'w']],
            $pipes,
            null,
            EnvironmentSource::getForNewProcess()
        );
        if (!is_resource($process)) {
            return null;
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($process);

        return $exitCode === 0 && preg_match('/^zebra (\S+)\s*$/m', $output, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * @return non-empty-list<string>
     */
    private function getCommand(string $path): array
    {
        // PHP_BINARY is empty in a standalone executable. A PHAR then finds PHP itself with its first line.
        $isScript = @file_get_contents($path, length: 2) === '#!';

        // @phpstan-ignore notIdentical.alwaysTrue
        return $isScript && PHP_BINARY !== '' ? [PHP_BINARY, $path] : [$path];
    }
}
