<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Task;

use Carbon\Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Task\Task;
use Tcrawf\Zebra\Task\TaskFactory;
use Tcrawf\Zebra\Task\TaskFileStorageFactoryInterface;
use Tcrawf\Zebra\Task\TaskInterface;
use Tcrawf\Zebra\Task\TaskRepository;
use Tcrawf\Zebra\Task\TaskStatus;
use Tcrawf\Zebra\Tests\Helper\InMemoryFileStorage;
use Tcrawf\Zebra\Uuid\Uuid;

class TaskRepositoryTest extends TestCase
{
    private InMemoryFileStorage $storage;
    private TaskRepository $repository;

    protected function setUp(): void
    {
        $this->useStorage(new InMemoryFileStorage());
    }

    public function testEmptyRepository(): void
    {
        $this->assertSame([], $this->repository->all());
        $this->assertNull($this->repository->get('abcdef12'));
    }

    public function testSaveAndGet(): void
    {
        $task = $this->task('aaaaaaa1', 'First');
        $this->repository->save($task);
        $this->repository->save($this->task('aaaaaaa2', 'Second'));

        $this->assertSame($task->toArray(), $this->repository->get('aaaaaaa1')?->toArray());
        $this->assertSame(['aaaaaaa1', 'aaaaaaa2'], $this->uuids($this->repository->all()));
    }

    public function testUpdateReplacesOnlyTheGivenTask(): void
    {
        $this->repository->save($this->task('aaaaaaa1', 'First'));
        $this->repository->save($this->task('aaaaaaa2', 'Second'));

        $this->repository->update($this->task('aaaaaaa1', 'Changed'));

        $this->assertSame('Changed', $this->repository->get('aaaaaaa1')?->summary);
        $this->assertSame('Second', $this->repository->get('aaaaaaa2')?->summary);
    }

    public function testUpdateOfUnknownTaskFailsWithoutWriting(): void
    {
        try {
            $this->repository->update($this->task('aaaaaaa1', 'Task'));
            $this->fail('Expected an exception');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString("'aaaaaaa1' does not exist", $e->getMessage());
        }

        $this->assertSame(0, $this->storage->writes);
    }

    public function testRemove(): void
    {
        $this->repository->save($this->task('aaaaaaa1', 'First'));
        $this->repository->save($this->task('aaaaaaa2', 'Second'));

        $this->repository->remove('aaaaaaa1');

        $this->assertSame(['aaaaaaa2'], $this->uuids($this->repository->all()));
    }

    public function testRemoveOfUnknownTaskFailsWithoutWriting(): void
    {
        try {
            $this->repository->remove('aaaaaaa1');
            $this->fail('Expected an exception');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString("'aaaaaaa1' does not exist", $e->getMessage());
        }

        $this->assertSame(0, $this->storage->writes);
    }

    public function testUnreadableTaskDoesNotBlockTheOthersAndSurvivesWrites(): void
    {
        $this->useStorage(new InMemoryFileStorage([
            'aaaaaaa1' => ['uuid' => 'aaaaaaa1', 'summary' => 'Future', 'activity' => 'unknown format'],
            'aaaaaaa2' => $this->task('aaaaaaa2', 'Second')->toArray(),
        ]));

        $this->assertSame(['aaaaaaa2'], $this->uuids($this->repository->all()));
        $this->assertNull($this->repository->get('aaaaaaa1'));

        $this->repository->save($this->task('aaaaaaa3', 'Third'));
        $this->assertSame('Future', $this->storage->read()['aaaaaaa1']['summary']);
    }

    public function testFilterByStatus(): void
    {
        $this->repository->save($this->task('aaaaaaa1', 'Open'));
        $this->repository->save($this->task('aaaaaaa2', 'Active', TaskStatus::InProgress));

        $this->assertSame(['aaaaaaa2'], $this->uuids($this->repository->filter(TaskStatus::InProgress)));
        $this->assertCount(2, $this->repository->filter());
    }

    public function testFilterByIssueTagsMatchesAnyTag(): void
    {
        $this->repository->save($this->task('aaaaaaa1', 'ABC-1 and XY-2'));
        $this->repository->save($this->task('aaaaaaa2', 'QQ-3'));
        $this->repository->save($this->task('aaaaaaa3', 'No tag'));

        $this->assertSame(['aaaaaaa1'], $this->uuids($this->repository->filter(null, ['XY-2'])));
        $this->assertSame(
            ['aaaaaaa1', 'aaaaaaa2'],
            $this->uuids($this->repository->filter(null, ['ABC-1', 'QQ-3']))
        );
        $this->assertCount(3, $this->repository->filter(null, []));
    }

    public function testDueDateFiltersAreInclusiveAndSkipTasksWithoutDueDate(): void
    {
        $this->repository->save($this->task('aaaaaaa1', 'Early', due: '2026-05-01 12:00:00'));
        $this->repository->save($this->task('aaaaaaa2', 'Late', due: '2026-05-03 12:00:00'));
        $this->repository->save($this->task('aaaaaaa3', 'Never'));

        $early = Carbon::parse('2026-05-01 12:00:00', 'UTC');

        $this->assertSame(['aaaaaaa1'], $this->uuids($this->repository->filter(dueBefore: $early)));
        $this->assertSame(
            ['aaaaaaa1', 'aaaaaaa2'],
            $this->uuids($this->repository->filter(dueAfter: $early->timestamp))
        );
        $this->assertSame(
            ['aaaaaaa2'],
            $this->uuids($this->repository->filter(dueBefore: '2026-05-04', dueAfter: '2026-05-02'))
        );
    }

    private function useStorage(InMemoryFileStorage $storage): void
    {
        $this->storage = $storage;
        $factory = $this->createStub(TaskFileStorageFactoryInterface::class);
        $factory->method('create')->willReturn($storage);
        $this->repository = new TaskRepository($factory);
    }

    private function task(
        string $uuid,
        string $summary,
        TaskStatus $status = TaskStatus::Open,
        string|null $due = null
    ): Task {
        return TaskFactory::create($summary, 1767222000, $due, status: $status, uuid: Uuid::fromHex($uuid));
    }

    /**
     * @param array<TaskInterface> $tasks
     * @return array<string>
     */
    private function uuids(array $tasks): array
    {
        return array_map(static fn(TaskInterface $task): string => $task->uuid, $tasks);
    }
}
