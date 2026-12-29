<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Backup\Backup;
use Tcrawf\Zebra\Backup\BackupException;
use Tcrawf\Zebra\Backup\BackupStorage;
use Tcrawf\Zebra\Backup\BackupType;
use Tcrawf\Zebra\Command\RestoreCommand;
use Tcrawf\Zebra\Config\ConfigFileStorage;

class RestoreCommandTest extends TestCase
{
    private RestoreCommand $command;
    private CommandTester $commandTester;
    private string $tempDir;
    private string $originalHome;

    protected function setUp(): void
    {
        $this->command = new RestoreCommand(new ConfigFileStorage());

        $application = new Application();
        $application->add($this->command);
        $this->commandTester = new CommandTester($this->command);

        // Create temporary directory for testing
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zebra_restore_test_' . uniqid();
        mkdir($this->tempDir, 0755, true);

        // Store original environment variable
        $this->originalHome = getenv('HOME') ?: '';
    }

    protected function tearDown(): void
    {
        // Restore original environment variable
        if ($this->originalHome !== '') {
            putenv('HOME=' . $this->originalHome);
        } else {
            putenv('HOME');
        }

        // Clean up temp directory
        if (is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
    }

    public function testRestoreCommandExists(): void
    {
        $this->assertInstanceOf(RestoreCommand::class, $this->command);
    }

    public function testRestoreCommandName(): void
    {
        $this->assertEquals('restore', $this->command->getName());
    }

    public function testRestoreCommandDescription(): void
    {
        $this->assertNotEmpty($this->command->getDescription());
    }

    public function testRestoreFailsWhenNoTypeOption(): void
    {
        // Set HOME to temp directory
        putenv('HOME=' . $this->tempDir);

        $zebraDir = $this->tempDir . DIRECTORY_SEPARATOR . '.zebra';
        mkdir($zebraDir, 0755, true);

        // No --type option
        $this->commandTester->execute([]);

        $this->assertEquals(1, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('--type option is required', $output);
    }

    public function testRestoreFailsWhenNoBackupsDirectory(): void
    {
        // Set HOME to temp directory
        putenv('HOME=' . $this->tempDir);

        $zebraDir = $this->tempDir . DIRECTORY_SEPARATOR . '.zebra';
        mkdir($zebraDir, 0755, true);

        // No backups directory
        $this->commandTester->execute(['--type' => 'frames']);

        $this->assertEquals(1, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('No backups directory found', $output);
    }

    public function testRestoreFailsWhenNoBackupFiles(): void
    {
        // Set HOME to temp directory
        putenv('HOME=' . $this->tempDir);

        $zebraDir = $this->tempDir . DIRECTORY_SEPARATOR . '.zebra';
        $backupsDir = $zebraDir . DIRECTORY_SEPARATOR . 'backups';
        mkdir($zebraDir, 0755, true);
        mkdir($backupsDir, 0755, true);

        // Empty backups directory
        $this->commandTester->execute(['--type' => 'frames'], ['interactive' => false]);

        $this->assertEquals(1, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('No frames backup files found', $output);
    }

    public function testRestoreWithBackupFilenameArgument(): void
    {
        // Set HOME to temp directory
        putenv('HOME=' . $this->tempDir);

        $zebraDir = $this->tempDir . DIRECTORY_SEPARATOR . '.zebra';
        $framesPath = $zebraDir . DIRECTORY_SEPARATOR . 'frames.json';
        $backupsDir = $zebraDir . DIRECTORY_SEPARATOR . 'backups';
        $backupFilename = 'frames-2024-01-15_14-30-45-UTC.json';
        $backupPath = $backupsDir . DIRECTORY_SEPARATOR . $backupFilename;

        // Create .zebra directory, backups directory, and backup file
        mkdir($zebraDir, 0755, true);
        mkdir($backupsDir, 0755, true);
        $backupData = ['frame1' => ['uuid' => '123', 'start' => '2024-01-01T00:00:00Z']];
        file_put_contents($backupPath, json_encode($backupData, JSON_PRETTY_PRINT));

        // Execute restore command with backup filename and type
        $this->commandTester->execute(['backup' => $backupFilename, '--type' => 'frames']);

        // Verify restore succeeded
        $this->assertEquals(0, $this->commandTester->getStatusCode());
        $this->assertFileExists($framesPath);

        // Verify frames.json content matches backup
        $restoredContent = file_get_contents($framesPath);
        $this->assertNotFalse($restoredContent);
        $restoredData = json_decode($restoredContent, true);
        $this->assertEquals($backupData, $restoredData);

        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Frames restored from backup', $output);
    }

    public function testRestoreCreatesBackupOfCurrentFrames(): void
    {
        // Set HOME to temp directory
        putenv('HOME=' . $this->tempDir);

        $zebraDir = $this->tempDir . DIRECTORY_SEPARATOR . '.zebra';
        $framesPath = $zebraDir . DIRECTORY_SEPARATOR . 'frames.json';
        $backupsDir = $zebraDir . DIRECTORY_SEPARATOR . 'backups';
        $backupFilename = 'frames-2024-01-15_14-30-45-UTC.json';
        $backupPath = $backupsDir . DIRECTORY_SEPARATOR . $backupFilename;

        // Create .zebra directory, backups directory, current frames.json, and backup file
        mkdir($zebraDir, 0755, true);
        mkdir($backupsDir, 0755, true);
        $currentData = ['current' => 'data'];
        file_put_contents($framesPath, json_encode($currentData, JSON_PRETTY_PRINT));
        $backupData = ['frame1' => ['uuid' => '123']];
        file_put_contents($backupPath, json_encode($backupData, JSON_PRETTY_PRINT));

        // Count backups before restore
        $backupsBefore = count(glob($backupsDir . DIRECTORY_SEPARATOR . 'frames-*.json'));

        // Execute restore command
        $this->commandTester->execute(['backup' => $backupFilename, '--type' => 'frames']);

        // Verify restore succeeded
        $this->assertEquals(0, $this->commandTester->getStatusCode());

        // Verify a backup of current frames.json was created
        $backupsAfter = count(glob($backupsDir . DIRECTORY_SEPARATOR . 'frames-*.json'));
        $this->assertEquals($backupsBefore + 1, $backupsAfter);

        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Current frames.json backed up', $output);
    }

    public function testRestoreFailsWithInvalidBackupFilename(): void
    {
        // Set HOME to temp directory
        putenv('HOME=' . $this->tempDir);

        $zebraDir = $this->tempDir . DIRECTORY_SEPARATOR . '.zebra';
        $backupsDir = $zebraDir . DIRECTORY_SEPARATOR . 'backups';
        mkdir($zebraDir, 0755, true);
        mkdir($backupsDir, 0755, true);

        // Try to restore non-existent backup
        $this->commandTester->execute(['backup' => 'nonexistent-backup.json', '--type' => 'frames']);

        $this->assertEquals(1, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Backup file not found', $output);
    }

    public function testRestoreFailsWithInvalidJson(): void
    {
        // Set HOME to temp directory
        putenv('HOME=' . $this->tempDir);

        $zebraDir = $this->tempDir . DIRECTORY_SEPARATOR . '.zebra';
        $backupsDir = $zebraDir . DIRECTORY_SEPARATOR . 'backups';
        $backupFilename = 'frames-2024-01-15_14-30-45-UTC.json';
        $backupPath = $backupsDir . DIRECTORY_SEPARATOR . $backupFilename;

        // Create .zebra directory, backups directory, and invalid JSON backup file
        mkdir($zebraDir, 0755, true);
        mkdir($backupsDir, 0755, true);
        file_put_contents($backupPath, 'invalid json content');

        // Execute restore command
        $this->commandTester->execute(['backup' => $backupFilename, '--type' => 'frames']);

        $this->assertEquals(1, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Invalid JSON', $output);
    }

    public function testRestoreWorksWhenNoCurrentFramesFile(): void
    {
        // Set HOME to temp directory
        putenv('HOME=' . $this->tempDir);

        $zebraDir = $this->tempDir . DIRECTORY_SEPARATOR . '.zebra';
        $framesPath = $zebraDir . DIRECTORY_SEPARATOR . 'frames.json';
        $backupsDir = $zebraDir . DIRECTORY_SEPARATOR . 'backups';
        $backupFilename = 'frames-2024-01-15_14-30-45-UTC.json';
        $backupPath = $backupsDir . DIRECTORY_SEPARATOR . $backupFilename;

        // Create .zebra directory, backups directory, and backup file
        // But no current frames.json
        mkdir($zebraDir, 0755, true);
        mkdir($backupsDir, 0755, true);
        $backupData = ['frame1' => ['uuid' => '123']];
        file_put_contents($backupPath, json_encode($backupData, JSON_PRETTY_PRINT));

        // Execute restore command
        $this->commandTester->execute(['backup' => $backupFilename, '--type' => 'frames']);

        // Verify restore succeeded and frames.json was created
        $this->assertEquals(0, $this->commandTester->getStatusCode());
        $this->assertFileExists($framesPath);

        // Verify frames.json content matches backup
        $restoredContent = file_get_contents($framesPath);
        $this->assertNotFalse($restoredContent);
        $restoredData = json_decode($restoredContent, true);
        $this->assertEquals($backupData, $restoredData);
    }

    public function testRestoreTimesheetsWithBackupFilenameArgument(): void
    {
        // Set HOME to temp directory
        putenv('HOME=' . $this->tempDir);

        $zebraDir = $this->tempDir . DIRECTORY_SEPARATOR . '.zebra';
        $timesheetsPath = $zebraDir . DIRECTORY_SEPARATOR . 'timesheets.json';
        $backupsDir = $zebraDir . DIRECTORY_SEPARATOR . 'backups';
        $backupFilename = 'timesheets-2024-01-15_14-30-45-UTC.json';
        $backupPath = $backupsDir . DIRECTORY_SEPARATOR . $backupFilename;

        // Create .zebra directory, backups directory, and backup file
        mkdir($zebraDir, 0755, true);
        mkdir($backupsDir, 0755, true);
        $backupData = ['timesheet1' => ['uuid' => '456', 'date' => '2024-01-01']];
        file_put_contents($backupPath, json_encode($backupData, JSON_PRETTY_PRINT));

        // Execute restore command with backup filename and type
        $this->commandTester->execute(['backup' => $backupFilename, '--type' => 'timesheets']);

        // Verify restore succeeded
        $this->assertEquals(0, $this->commandTester->getStatusCode());
        $this->assertFileExists($timesheetsPath);

        // Verify timesheets.json content matches backup
        $restoredContent = file_get_contents($timesheetsPath);
        $this->assertNotFalse($restoredContent);
        $restoredData = json_decode($restoredContent, true);
        $this->assertEquals($backupData, $restoredData);

        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Timesheets restored from backup', $output);
    }

    public function testRestoreFailsWithInvalidType(): void
    {
        // Set HOME to temp directory
        putenv('HOME=' . $this->tempDir);

        $zebraDir = $this->tempDir . DIRECTORY_SEPARATOR . '.zebra';
        mkdir($zebraDir, 0755, true);

        // Try to restore with invalid type
        $this->commandTester->execute(['--type' => 'invalid']);

        $this->assertEquals(1, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Invalid type', $output);
    }

    public function testRestoreFailsWhenBackupFilenameDoesNotMatchType(): void
    {
        // Set HOME to temp directory
        putenv('HOME=' . $this->tempDir);

        $zebraDir = $this->tempDir . DIRECTORY_SEPARATOR . '.zebra';
        $backupsDir = $zebraDir . DIRECTORY_SEPARATOR . 'backups';
        $backupFilename = 'timesheets-2024-01-15_14-30-45-UTC.json';
        $backupPath = $backupsDir . DIRECTORY_SEPARATOR . $backupFilename;

        // Create .zebra directory, backups directory, and backup file
        mkdir($zebraDir, 0755, true);
        mkdir($backupsDir, 0755, true);
        file_put_contents($backupPath, json_encode(['test' => 'data']));

        // Try to restore timesheet backup with frames type
        $this->commandTester->execute(['backup' => $backupFilename, '--type' => 'frames']);

        $this->assertEquals(1, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        // Normalize whitespace for comparison (output may be wrapped across lines by Symfony Console)
        $normalizedOutput = preg_replace('/\s+/', ' ', $output);
        $this->assertStringContainsString('Backup filename', $normalizedOutput);
        $this->assertStringContainsString('match type', $normalizedOutput);
        $this->assertStringContainsString('frames', $normalizedOutput);
    }

    #[DataProvider('damagedBackups')]
    public function testRejectsBackupWithWrongStructure(string $content): void
    {
        $this->writeData('frames.json', '{"abcdef12":{"uuid":"abcdef12"}}');
        $this->writeData('backups/frames-old.json', $content);

        $this->commandTester->execute(['backup' => 'frames-old.json', '--type' => 'frames']);

        $this->assertSame(1, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('Wrong structure', $this->commandTester->getDisplay());
        $this->assertSame(['abcdef12' => ['uuid' => 'abcdef12']], $this->readData('frames.json'));
    }

    /**
     * @return array<array{string}>
     */
    public static function damagedBackups(): array
    {
        return [['"oops"'], ['3'], ['null'], ['{"a":"b"}'], ['[{"uuid":"abcdef12"}]']];
    }

    public function testRejectsPath(): void
    {
        $this->writeData('backups/frames-x/file.json', '{}');
        $this->writeData('evil.json', '{}');

        $this->commandTester->execute(['backup' => 'frames-x/../../evil.json', '--type' => 'frames']);

        $this->assertSame(1, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('is not a backup filename', $this->commandTester->getDisplay());
        $this->assertFileDoesNotExist($this->tempDir . '/.zebra/frames.json');
    }

    public function testListsBackupsWithOtherNames(): void
    {
        $this->writeData('backups/frames-manual-old.json', '{"abcdef12":{"uuid":"abcdef12"}}');
        $this->writeData('backups/frames-2024-13-45_99-99-99-UTC.json', '{}');
        $this->writeData('backups/frames-2024-01-15_14-30-45-UTC.json', '{}');

        $this->commandTester->setInputs(['1']);
        $this->commandTester->execute(['--type' => 'frames']);

        $this->assertSame(0, $this->commandTester->getStatusCode(), $this->commandTester->getDisplay());
        $this->assertArrayHasKey('abcdef12', $this->readData('frames.json'));
    }

    public function testRestoresNothingWithoutSafetyCopy(): void
    {
        $this->writeData('frames.json', '{"abcdef12":{"uuid":"abcdef12"}}');
        $this->writeData('backups/frames-old.json', '{}');
        $backups = new class extends BackupStorage {
            public function create(BackupType $type, bool $allowDamaged = false): ?Backup
            {
                throw new BackupException('The disk is full');
            }
        };
        $tester = new CommandTester(new RestoreCommand(new ConfigFileStorage(), $backups));

        $tester->execute(['backup' => 'frames-old.json', '--type' => 'frames']);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Nothing was restored', $tester->getDisplay());
        $this->assertArrayHasKey('abcdef12', $this->readData('frames.json'));
    }

    public function testKeepsCopyOfDamagedFile(): void
    {
        $this->writeData('frames.json', '{"abcdef12": {"uu');
        $this->writeData('backups/frames-old.json', '{"abcdef34":{"uuid":"abcdef34"}}');

        $this->commandTester->execute(['backup' => 'frames-old.json', '--type' => 'frames']);

        $this->assertSame(0, $this->commandTester->getStatusCode());
        $this->assertArrayHasKey('abcdef34', $this->readData('frames.json'));
        $copies = glob($this->tempDir . '/.zebra/backups/frames-*-UTC.json');
        $this->assertCount(1, $copies);
        $this->assertSame('{"abcdef12": {"uu', file_get_contents($copies[0]));
    }

    public function testTimesheetsKeepTheirLinkToZebra(): void
    {
        $timesheet = static fn(string $uuid, ?int $zebraId, string $description): array => [
            'uuid' => $uuid,
            'zebraId' => $zebraId,
            'date' => '2024-01-15',
            'time' => 1.5,
            'description' => $description,
        ];
        $this->writeData('timesheets.json', (string) json_encode([
            'abcdef01' => $timesheet('abcdef01', 1001, 'Pushed after the backup'),
            'abcdef02' => $timesheet('abcdef02', 1002, 'Created after the backup <info>'),
            'abcdef03' => $timesheet('abcdef03', null, 'Never pushed'),
        ]));
        $this->writeData('backups/timesheets-old.json', (string) json_encode([
            'abcdef01' => $timesheet('abcdef01', null, 'Old text'),
            'abcdef04' => $timesheet('abcdef04', null, 'Deleted after the backup'),
        ]));

        $this->commandTester->execute(['backup' => 'timesheets-old.json', '--type' => 'timesheets']);

        $this->assertSame(0, $this->commandTester->getStatusCode());
        $restored = $this->readData('timesheets.json');
        $this->assertSame(['abcdef01', 'abcdef04'], array_keys($restored));
        $this->assertSame(1001, $restored['abcdef01']['zebraId']);
        $this->assertSame('Old text', $restored['abcdef01']['description']);
        $this->assertNull($restored['abcdef04']['zebraId']);

        $display = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Zebra ID 1002, Created after the backup <info>', $display);
        $this->assertStringContainsString('Deleted after the backup', $display);
        $this->assertStringNotContainsString('Never pushed', $display);
    }

    public function testTimesheetsKeepTheirSyncFlag(): void
    {
        $this->writeData('timesheets.json', (string) json_encode([
            'abcdef01' => ['uuid' => 'abcdef01', 'zebraId' => null, 'doNotSync' => true],
            'abcdef02' => ['uuid' => 'abcdef02', 'zebraId' => null, 'doNotSync' => false],
        ]));
        $this->writeData('backups/timesheets-old.json', (string) json_encode([
            'abcdef01' => ['uuid' => 'abcdef01', 'zebraId' => null, 'doNotSync' => false],
            'abcdef02' => ['uuid' => 'abcdef02', 'zebraId' => null, 'doNotSync' => true],
            'abcdef03' => ['uuid' => 'abcdef03', 'zebraId' => null, 'doNotSync' => true],
        ]));

        $this->commandTester->execute(['backup' => 'timesheets-old.json', '--type' => 'timesheets']);

        $this->assertSame(
            ['abcdef01' => true, 'abcdef02' => false, 'abcdef03' => true],
            array_column($this->readData('timesheets.json'), 'doNotSync', 'uuid')
        );
    }

    public function testWarnsThatFramesOfPulledTimesheetsAreNotLinked(): void
    {
        $this->writeData('backups/timesheets-old.json', '{}');
        foreach ([['abcdef99'], []] as $frameUuids) {
            $this->writeData('timesheets.json', (string) json_encode([
                'abcdef01' => ['uuid' => 'abcdef01', 'zebraId' => 1001, 'frameUuids' => $frameUuids],
            ]));

            $this->commandTester->execute(['backup' => 'timesheets-old.json', '--type' => 'timesheets']);

            $display = $this->commandTester->getDisplay();
            $this->assertStringContainsString('Zebra ID 1001', $display);
            $this->assertSame($frameUuids !== [], str_contains($display, 'timesheet:from-frames'));
        }
    }

    public function testWarnsAboutDuplicatesWhenCurrentTimesheetsAreDamaged(): void
    {
        $this->writeData('timesheets.json', '{"abcdef01"');
        $this->writeData('backups/timesheets-old.json', '{"abcdef04":{"uuid":"abcdef04","zebraId":null}}');

        $this->commandTester->execute(['backup' => 'timesheets-old.json', '--type' => 'timesheets']);

        $this->assertSame(0, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('timesheets.json was damaged', $this->commandTester->getDisplay());
        $this->assertArrayHasKey('abcdef04', $this->readData('timesheets.json'));
    }

    public function testRestoresTasksAndConfig(): void
    {
        $this->writeData('backups/tasks-2024-01-15_14-30-45-UTC.json', '{"abcdef12":{"summary":"Test"}}');
        $this->writeData('backups/config-2024-01-15_14-30-45-UTC.json', '{"user":{"id":7}}');

        foreach (['tasks', 'config'] as $type) {
            $this->commandTester->execute(['backup' => "$type-2024-01-15_14-30-45-UTC.json", '--type' => $type]);
            $this->assertSame(0, $this->commandTester->getStatusCode());
        }

        $this->assertSame('Test', $this->readData('tasks.json')['abcdef12']['summary']);
        $this->assertSame(7, $this->readData('../.config/zebra/config.json')['user']['id']);
    }

    public function testRestoresCurrentFrameOnlyWhenNoFrameIsRunning(): void
    {
        $this->writeData('current_frame.json', '{"uuid":"abcdef12"}');
        $this->writeData('backups/current-frame-old.json', '{"uuid":"abcdef34"}');
        $arguments = ['backup' => 'current-frame-old.json', '--type' => 'current-frame'];

        $this->commandTester->execute($arguments);
        $this->assertSame(1, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('A frame is running', $this->commandTester->getDisplay());

        $this->writeData('current_frame.json', '[]');
        $this->writeData('frames.json', '{"abcdef34":{"uuid":"abcdef34"}}');
        $this->commandTester->execute($arguments);
        $this->assertSame(1, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('already stopped', $this->commandTester->getDisplay());

        $this->writeData('frames.json', '{}');
        $this->commandTester->execute($arguments);
        $this->assertSame(0, $this->commandTester->getStatusCode());
        $this->assertSame('abcdef34', $this->readData('current_frame.json')['uuid']);
    }

    private function writeData(string $path, string $content): void
    {
        putenv('HOME=' . $this->tempDir);
        $path = $this->tempDir . '/.zebra/' . $path;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        file_put_contents($path, $content);
    }

    /**
     * @return array<string, mixed>
     */
    private function readData(string $path): array
    {
        return json_decode((string) file_get_contents($this->tempDir . '/.zebra/' . $path), true);
    }

    /**
     * Recursively remove a directory and its contents.
     *
     * @param string $dir
     * @return void
     */
    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
