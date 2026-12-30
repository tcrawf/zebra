<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Runs bin/zebra in its own process, because bootstrap.php is loaded only once per process.
 */
class BootstrapTest extends TestCase
{
    public function testTimezoneCanStartWithColon(): void
    {
        [$exitCode, , $errorOutput] = $this->runZebra(['list', '--version'], ['TZ' => ':Europe/Zurich']);

        $this->assertSame(0, $exitCode, $errorOutput);
        $this->assertSame('', $errorOutput);
    }

    public function testInvalidTimezoneIsRejected(): void
    {
        [$exitCode, , $errorOutput] = $this->runZebra(['list'], ['TZ' => 'Europe/Nowhere']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString("Invalid timezone 'Europe/Nowhere'", $errorOutput);
    }

    public function testCompletionPrintsNoWarnings(): void
    {
        // Empty values also hide the settings of a local .env file
        $environment = ['ZEBRA_TOKEN' => '', 'ZEBRA_BASE_URI' => ''];

        [, , $errorOutput] = $this->runZebra(['list'], $environment);
        $this->assertStringContainsString('ZEBRA_TOKEN', $errorOutput);

        $arguments = ['_complete', '--no-interaction', '-sbash', '-c1', '-a1', '-izebra', '-istat'];
        [$exitCode, $output, $errorOutput] = $this->runZebra($arguments, $environment);
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('status', $output);
        $this->assertSame('', $errorOutput);
    }

    public function testMemoryIsNotLimited(): void
    {
        $script = tempnam(sys_get_temp_dir(), 'zebra_test_');
        $this->assertIsString($script);
        file_put_contents(
            $script,
            '<?php register_shutdown_function(fn() => fwrite(STDERR, ini_get("memory_limit")));'
        );

        try {
            [$exitCode, , $errorOutput] = $this->runZebra(
                ['list', '--version'],
                [],
                ['-d', 'memory_limit=128M', '-d', 'auto_prepend_file=' . $script]
            );
        } finally {
            unlink($script);
        }

        $this->assertSame(0, $exitCode, $errorOutput);
        $this->assertSame('-1', $errorOutput);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @param list<string> $phpOptions
     * @return array{int, string, string} Exit code, output and error output
     */
    private function runZebra(array $arguments, array $environment, array $phpOptions = []): array
    {
        $process = proc_open(
            [PHP_BINARY, ...$phpOptions, dirname(__DIR__) . '/bin/zebra', ...$arguments],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            null,
            $environment + [
                'HOME' => (string) getenv('HOME'),
                'PATH' => (string) getenv('PATH'),
                'TZ' => 'UTC',
                'ZEBRA_TOKEN' => 'x',
                'ZEBRA_BASE_URI' => 'http://127.0.0.1:1',
                'ZEBRA_SILENT_XDEBUG_WARNING' => '1',
            ]
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errorOutput = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $output, $errorOutput];
    }
}
