<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command\Task;

use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Activity\Activity;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Command\Autocompletion\TaskAutocompletion;
use Tcrawf\Zebra\EntityKey\EntityKeyInterface;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Task\TaskFactory;
use Tcrawf\Zebra\Task\TaskFileStorageFactoryInterface;
use Tcrawf\Zebra\Task\TaskRepository;
use Tcrawf\Zebra\Task\TaskStatus;
use Tcrawf\Zebra\Tests\Helper\CommandTestTrait;
use Tcrawf\Zebra\Tests\Helper\InMemoryFileStorage;
use Tcrawf\Zebra\Tests\Helper\TestEntityFactory;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;
use Tcrawf\Zebra\Uuid\Uuid;

/**
 * Runs task commands against a real TaskRepository with in-memory storage.
 */
abstract class TaskCommandTestCase extends TestCase
{
    use CommandTestTrait;

    protected const string UUID = 'abcdef12';

    protected TaskRepository $tasks;
    protected Activity $activity;
    protected ActivityRepositoryInterface&Stub $activityRepository;
    protected ProjectRepositoryInterface&Stub $projectRepository;
    protected TaskAutocompletion $autocompletion;

    protected function setUp(): void
    {
        $storage = new InMemoryFileStorage();
        $factory = $this->createStub(TaskFileStorageFactoryInterface::class);
        $factory->method('create')->willReturn($storage);
        $this->tasks = new TaskRepository($factory);

        $this->activity = TestEntityFactory::createActivity(name: 'Coding', alias: 'code');
        $this->activityRepository = $this->createStub(ActivityRepositoryInterface::class);
        $this->activityRepository->method('getByAlias')->willReturnCallback(
            fn(string $alias): Activity|null => $alias === 'code' ? $this->activity : null
        );
        $this->activityRepository->method('get')->willReturnCallback(
            fn(EntityKeyInterface $key): Activity|null => $key->toString() === '1' ? $this->activity : null
        );
        $this->activityRepository->method('searchByAlias')->willReturn([]);
        $this->projectRepository = $this->createStub(ProjectRepositoryInterface::class);
        $this->projectRepository->method('getByNameLike')->willReturn([]);
        $this->autocompletion = new TaskAutocompletion($this->tasks, new TimezoneFormatter());
    }

    /**
     * @param array<string> $issueTags
     */
    protected function saveTask(
        string $summary = 'ABC-1 Write report',
        TaskStatus $status = TaskStatus::Open,
        string $uuid = self::UUID,
        int|null $dueAt = null,
        int $createdAt = 1767222000,
        Activity|null $activity = null,
        array $issueTags = []
    ): void {
        $this->tasks->save(TaskFactory::create(
            $summary,
            $createdAt,
            $dueAt,
            $status === TaskStatus::Complete ? 1767229200 : null,
            $activity,
            $issueTags,
            $status,
            '',
            Uuid::fromHex($uuid)
        ));
    }
}
