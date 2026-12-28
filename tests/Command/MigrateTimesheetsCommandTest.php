<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Command\MigrateTimesheetsCommand;
use Tcrawf\Zebra\Config\ConfigFileStorageInterface;
use Tcrawf\Zebra\Tests\Helper\CommandTestTrait;
use Tcrawf\Zebra\Tests\Helper\FileStorageTestCase;

class MigrateTimesheetsCommandTest extends FileStorageTestCase
{
    use CommandTestTrait;

    private const array OLD = [
        'abcdef12' => [
            'uuid' => 'abcdef12',
            'activity' => ['key' => ['source' => 'zebra', 'id' => '123'], 'name' => 'Coding'],
            'role' => ['id' => 7],
            'time' => 1.5,
        ],
    ];

    public function testNothingToMigrate(): void
    {
        $tester = $this->tester(migrated: false);

        $this->assertSame(0, $tester->execute([]));
        $this->assertStringContainsString('No migration needed', $tester->getDisplay());
    }

    public function testMigratesStoredTimesheets(): void
    {
        $this->store(self::OLD);
        $tester = $this->tester(migrated: true);
        $tester->setInputs(['yes']);

        $this->assertSame(0, $tester->execute([]));

        $this->assertStringContainsString('migrated 1 timesheet(s)', $tester->getDisplay());
        $this->assertSame([
            'uuid' => 'abcdef12',
            'activity' => ['key' => ['source' => 'zebra', 'id' => '123']],
            'time' => 1.5,
            'roleId' => 7,
        ], $this->stored()['abcdef12']);
    }

    public function testDeclinedMigrationChangesNothing(): void
    {
        $this->store(self::OLD);
        $tester = $this->tester(migrated: false);
        $tester->setInputs(['no']);

        $this->assertSame(0, $tester->execute([]));

        $this->assertStringContainsString('cancelled', $tester->getDisplay());
        $this->assertSame(self::OLD, $this->stored());
    }

    public function testFailedMigrationChangesNothing(): void
    {
        $data = self::OLD;
        unset($data['abcdef12']['activity']['key']);
        $this->store($data);
        $tester = $this->tester(migrated: false);

        $this->assertSame(1, $tester->execute([], ['interactive' => false]));

        $this->assertStringContainsString('Migration failed', $tester->getDisplay());
        $this->assertSame($data, $this->stored());
    }

    private function tester(bool $migrated): CommandTester
    {
        $config = $this->createMock(ConfigFileStorageInterface::class);
        $config->expects($migrated ? $this->once() : $this->never())
            ->method('set')
            ->with('timesheets.migrated', true);

        return $this->setupCommandTester(new MigrateTimesheetsCommand($config));
    }

    /**
     * @param array<string, mixed> $timesheets
     */
    private function store(array $timesheets): void
    {
        mkdir($this->getTestHomeDir() . '/.zebra');
        file_put_contents($this->path(), json_encode($timesheets));
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        return json_decode((string) file_get_contents($this->path()), true);
    }

    private function path(): string
    {
        return $this->getTestHomeDir() . '/.zebra/timesheets.json';
    }
}
