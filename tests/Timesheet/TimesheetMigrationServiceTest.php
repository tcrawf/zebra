<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Timesheet;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tcrawf\Zebra\Tests\Helper\InMemoryFileStorage;
use Tcrawf\Zebra\Timesheet\TimesheetFileStorageFactoryInterface;
use Tcrawf\Zebra\Timesheet\TimesheetMigrationService;

class TimesheetMigrationServiceTest extends TestCase
{
    private const array KEY = ['source' => 'zebra', 'id' => '123'];

    public function testNothingToMigrateInEmptyStorage(): void
    {
        $this->assertFalse($this->service(new InMemoryFileStorage())->needsMigration());
    }

    /**
     * @param array<string, mixed> $old
     */
    #[DataProvider('oldFormatProvider')]
    public function testOldFormatIsNormalized(array $old, int|null $expectedRoleId): void
    {
        $storage = new InMemoryFileStorage(['abcdef12' => $old]);
        $service = $this->service($storage);

        $this->assertTrue($service->needsMigration());
        $this->assertSame(1, $service->migrateTimesheets());

        $migrated = $storage->read()['abcdef12'];
        $this->assertSame(['key' => self::KEY], $migrated['activity']);
        $this->assertArrayHasKey('roleId', $migrated);
        $this->assertSame($expectedRoleId, $migrated['roleId']);
        $this->assertArrayNotHasKey('role', $migrated);
        $this->assertArrayNotHasKey('projectId', $migrated);

        // Everything that matters for billing stays untouched
        $this->assertSame('Work', $migrated['description']);
        $this->assertSame(1.25, $migrated['time']);
        $this->assertSame('2026-01-05', $migrated['date']);
        $this->assertSame(['aaaaaaa1'], $migrated['frameUuids']);
        $this->assertSame(42, $migrated['zebraId']);

        $this->assertFalse($service->needsMigration(), 'Migration must be idempotent');
    }

    /**
     * @return array<string, array{array<string, mixed>, int|null}>
     */
    public static function oldFormatProvider(): array
    {
        $base = [
            'uuid' => 'abcdef12',
            'description' => 'Work',
            'time' => 1.25,
            'date' => '2026-01-05',
            'frameUuids' => ['aaaaaaa1'],
            'zebraId' => 42,
        ];
        $key = ['key' => self::KEY];

        return [
            'denormalized activity' => [$base + ['activity' => $key + ['name' => 'Coding'], 'roleId' => 7], 7],
            'role object' => [$base + ['activity' => $key, 'role' => ['id' => '7', 'name' => 'Dev']], 7],
            'role object and role id' => [$base + ['activity' => $key, 'role' => ['id' => 5], 'roleId' => 9], 9],
            'role without id' => [$base + ['activity' => $key, 'role' => 'Dev'], null],
            'project id, no role' => [$base + ['activity' => $key, 'projectId' => 100], null],
        ];
    }

    public function testNewFormatIsLeftAlone(): void
    {
        $new = ['uuid' => 'abcdef12', 'activity' => ['key' => self::KEY], 'roleId' => 7];
        $storage = new InMemoryFileStorage(['abcdef12' => $new]);
        $service = $this->service($storage);

        $this->assertFalse($service->needsMigration());
        $this->assertSame($new, $service->migrateTimesheet($new));
        $this->assertSame(0, $service->migrateTimesheets());
        $this->assertSame(['abcdef12' => $new], $storage->read());
    }

    public function testActivityWithoutKeyAbortsBeforeAnythingIsWritten(): void
    {
        $data = ['abcdef12' => ['uuid' => 'abcdef12', 'activity' => ['name' => 'Ancient']]];
        $storage = new InMemoryFileStorage($data);

        try {
            $this->service($storage)->migrateTimesheets();
            $this->fail('Expected an exception');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('activity key not found', $e->getMessage());
        }

        $this->assertSame(0, $storage->writes);
        $this->assertSame($data, $storage->read());
    }

    private function service(InMemoryFileStorage $storage): TimesheetMigrationService
    {
        $factory = $this->createStub(TimesheetFileStorageFactoryInterface::class);
        $factory->method('create')->willReturn($storage);

        return new TimesheetMigrationService($factory);
    }
}
