<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Task;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Exception\TrackException;
use Tcrawf\Zebra\Task\TaskFactory;
use Tcrawf\Zebra\Task\TaskStatus;
use Tcrawf\Zebra\Tests\Helper\TestEntityFactory;
use Tcrawf\Zebra\Uuid\Uuid;

class TaskFactoryTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function testCreateDefaultsToNowAndRandomUuid(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-04 08:00:00', 'UTC'));

        $first = TaskFactory::create('First');
        $second = TaskFactory::create('Second');

        $this->assertSame('2026-05-04 08:00:00', $first->createdAt->toDateTimeString());
        $this->assertNotSame($first->uuid, $second->uuid);
    }

    public function testRoundTripWithZebraActivity(): void
    {
        $activity = TestEntityFactory::createActivity(name: 'Coding', alias: 'code');
        $task = TaskFactory::create(
            'ABC-1 task',
            1767222000,
            1767225600,
            1767229200,
            $activity,
            ['ABC-1', 'XY-2'],
            TaskStatus::Complete,
            'note',
            Uuid::fromHex('abcdef12')
        );

        $restored = TaskFactory::fromArray($task->toArray());

        $this->assertSame($task->toArray(), $restored->toArray());
        $this->assertSame('code', $restored->activity?->alias);
        $this->assertSame(1, $restored->activity->entityKey->id);
    }

    public function testRoundTripWithLocalActivity(): void
    {
        $task = TaskFactory::create('Task', activity: TestEntityFactory::createLocalActivity());

        $this->assertSame($task->toArray(), TaskFactory::fromArray($task->toArray())->toArray());
    }

    public function testFromArrayAcceptsActivityObject(): void
    {
        $activity = TestEntityFactory::createActivity();
        $task = TaskFactory::fromArray([
            'uuid' => 'abcdef12',
            'summary' => 'Task',
            'createdAt' => 1767222000,
            'activity' => $activity,
        ]);

        $this->assertSame($activity, $task->activity);
        $this->assertSame(TaskStatus::Open, $task->status);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidDataProvider')]
    public function testFromArrayRejectsInvalidData(array $data, string $message): void
    {
        $this->expectException(TrackException::class);
        $this->expectExceptionMessage($message);

        TaskFactory::fromArray($data);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidDataProvider(): array
    {
        $valid = ['uuid' => 'abcdef12', 'summary' => 'Task', 'createdAt' => 1767222000];

        return [
            'missing uuid' => [['summary' => 'Task'], "'uuid' key is required"],
            'missing summary' => [['uuid' => 'abcdef12'], "'summary' key is required"],
            'activity without key' => [$valid + ['activity' => ['name' => 'X']], "must have 'key' and 'project'"],
            'activity of wrong type' => [$valid + ['activity' => 'X'], "'activity' must be null"],
            'incomplete entity key' => [
                $valid + ['activity' => ['key' => ['id' => 1], 'project' => ['source' => 'zebra', 'id' => 1]]],
                "'entityKey' must have 'source' and 'id'",
            ],
        ];
    }
}
