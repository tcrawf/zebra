<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Tcrawf\Zebra\Command\Application;
use Tcrawf\Zebra\Tests\Helper\HomeEnvironmentTrait;

/**
 * Checks before a command runs: migration of old data and the daily backup.
 */
class ApplicationDataTest extends TestCase
{
    use HomeEnvironmentTrait;

    private const array OLD_FRAME = [
        'uuid' => 'abcdef12',
        'start' => 1767222000,
        'stop' => 1767225600,
        'activity' => ['key' => ['source' => 'zebra', 'id' => '123'], 'name' => 'Coding'],
        'role' => ['id' => 5, 'name' => 'Developer'],
    ];
    private const array OLD_TIMESHEET = [
        'uuid' => 'abcdef12',
        'activity' => ['key' => ['source' => 'zebra', 'id' => '123'], 'name' => 'Coding'],
        'role' => ['id' => 5, 'name' => 'Developer'],
    ];

    private string $dataDir;
    private ApplicationTester $tester;

    protected function setUp(): void
    {
        $home = getenv('HOME') . '/application_' . bin2hex(random_bytes(6));
        $this->setupHomeEnvironment($home);
        $this->dataDir = $home . '/.zebra';
        mkdir($this->dataDir, 0700, true);

        $application = new Application();
        $application->setAutoExit(false);
        $this->tester = new ApplicationTester($application);
    }

    protected function tearDown(): void
    {
        $this->restoreHomeEnvironment();
    }

    /**
     * @param array<string, mixed> $old
     */
    #[DataProvider('oldData')]
    public function testKeepsCopyOfOldDataBeforeMigration(string $type, array $old): void
    {
        $content = (string) json_encode(['abcdef12' => $old]);
        file_put_contents("$this->dataDir/$type.json", $content);

        $this->tester->setInputs(['yes']);
        $this->assertSame(0, $this->tester->run(['command' => 'status']), $this->tester->getDisplay());

        $migrated = json_decode((string) file_get_contents("$this->dataDir/$type.json"), true);
        $this->assertSame(5, $migrated['abcdef12']['roleId']);
        $backups = glob("$this->dataDir/backups/$type-*-UTC.json");
        $this->assertCount(1, $backups);
        $this->assertSame($content, file_get_contents($backups[0]));
    }

    public function testAsksNothingIfTheInputIsTheNullDevice(): void
    {
        $content = (string) json_encode(['abcdef12' => self::OLD_FRAME]);
        file_put_contents("$this->dataDir/frames.json", $content);

        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/zebra', 'status'],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]],
            $pipes
        );
        $display = stream_get_contents($pipes[1]);

        $this->assertSame(1, proc_close($process), $display);
        $this->assertStringContainsString('zebra migrate-frames', $display);
        $this->assertSame($content, file_get_contents("$this->dataDir/frames.json"));
    }

    /**
     * @param array<string, mixed> $old
     */
    #[DataProvider('oldData')]
    public function testDoesNotMigrateWithoutCopy(string $type, array $old): void
    {
        $content = (string) json_encode(['abcdef12' => $old]);
        file_put_contents("$this->dataDir/$type.json", $content);
        // A file in the place of the directory: no backup can be created
        file_put_contents($this->dataDir . '/backups', '');

        $this->tester->setInputs(['yes']);
        $this->assertSame(1, $this->tester->run(['command' => 'status']));

        $this->assertStringContainsString('Migration failed', $this->tester->getDisplay());
        $this->assertSame($content, file_get_contents("$this->dataDir/$type.json"));
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function oldData(): array
    {
        return ['frames' => ['frames', self::OLD_FRAME], 'timesheets' => ['timesheets', self::OLD_TIMESHEET]];
    }

    public function testFailedDailyBackupWarnsButDoesNotStopTheCommand(): void
    {
        file_put_contents($this->dataDir . '/tasks.json', '{"abcdef12"');

        $this->assertSame(0, $this->tester->run(['command' => 'status']));

        $this->assertSame(1, substr_count($this->tester->getDisplay(), 'The daily backup is incomplete'));
        $this->assertFileDoesNotExist($this->dataDir . '/.last_backup_date');
    }

    public function testCompletionDoesNotTouchTheData(): void
    {
        file_put_contents($this->dataDir . '/frames.json', (string) json_encode(['abcdef12' => self::OLD_FRAME]));

        $this->tester->run(['command' => 'completion', 'shell' => 'bash']);
        $this->tester->run([
            'command' => '_complete',
            '--shell' => 'bash',
            '--current' => '1',
            '--api-version' => '1',
            '--input' => ['zebra', 'stat'],
        ]);

        $this->assertStringContainsString('status', $this->tester->getDisplay());
        $this->assertSame(['.', '..', 'frames.json'], scandir($this->dataDir));
    }
}
