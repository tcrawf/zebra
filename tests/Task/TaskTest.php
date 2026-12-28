<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Task;

use Carbon\Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Task\Task;
use Tcrawf\Zebra\Task\TaskStatus;
use Tcrawf\Zebra\Tests\Helper\TestEntityFactory;
use Tcrawf\Zebra\Uuid\Uuid;

class TaskTest extends TestCase
{
    private const string UUID = 'abcdef12';

    public function testDefaults(): void
    {
        $task = new Task(Uuid::fromHex(self::UUID), 'Write report', 1767222000);

        $this->assertSame(self::UUID, $task->uuid);
        $this->assertSame('Write report', $task->summary);
        $this->assertSame(TaskStatus::Open, $task->status);
        $this->assertSame(1767222000, $task->getCreatedAtTimestamp());
        $this->assertNull($task->dueAt);
        $this->assertNull($task->getDueAtTimestamp());
        $this->assertNull($task->completedAt);
        $this->assertNull($task->getCompletedAtTimestamp());
        $this->assertNull($task->activity);
        $this->assertSame([], $task->issueTags);
        $this->assertSame('', $task->completionNote);
    }

    public function testTimesAreNormalizedToUtc(): void
    {
        $due = Carbon::parse('2026-07-01 12:00:00', 'Europe/Zurich');
        $task = new Task(Uuid::random(), 'Task', 1767222000, $due);

        $this->assertSame('2026-07-01T10:00:00+00:00', $task->dueAt?->toIso8601String());
        $this->assertSame('UTC', $task->createdAt->getTimezone()->getName());
    }

    public function testTimesCannotBeMutatedThroughGetters(): void
    {
        $task = new Task(Uuid::random(), 'Task', 1767222000, 1767225600);

        $task->createdAt->addYear();
        $task->dueAt?->addYear();

        $this->assertSame(1767222000, $task->getCreatedAtTimestamp());
        $this->assertSame(1767225600, $task->getDueAtTimestamp());
    }

    public function testBlankSummaryIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Task summary cannot be empty');

        new Task(Uuid::random(), "  \t", 1767222000);
    }

    public function testCompleteStatusRequiresCompletionTime(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must have a completedAt');

        new Task(Uuid::random(), 'Task', 1767222000, status: TaskStatus::Complete);
    }

    public function testOpenTaskCannotHaveCompletionTime(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot have a completedAt');

        new Task(Uuid::random(), 'Task', 1767222000, completedAt: 1767225600);
    }

    public function testIssueTagsAreExtractedOnceFromSummary(): void
    {
        $task = new Task(Uuid::random(), 'ABC-123 and XY-9, again ABC-123', 1767222000);

        $this->assertSame(['ABC-123', 'XY-9'], $task->issueTags);
    }

    public function testExplicitIssueTagsReplaceExtraction(): void
    {
        $task = new Task(Uuid::random(), 'ABC-123 work', 1767222000, issueTags: ['XY-9']);

        $this->assertSame(['XY-9'], $task->issueTags);
    }

    public function testToArrayWithoutActivity(): void
    {
        $task = new Task(
            Uuid::fromHex(self::UUID),
            'Task',
            1767222000,
            completedAt: 1767225600,
            status: TaskStatus::Complete,
            completionNote: 'done'
        );

        $this->assertSame([
            'uuid' => self::UUID,
            'summary' => 'Task',
            'issueTags' => [],
            'activity' => null,
            'createdAt' => 1767222000,
            'dueAt' => null,
            'completedAt' => 1767225600,
            'status' => 'complete',
            'completionNote' => 'done',
        ], $task->toArray());
    }

    public function testStringRepresentation(): void
    {
        $task = new Task(
            Uuid::fromHex(self::UUID),
            'ABC-1 task',
            1767222000,
            activity: TestEntityFactory::createActivity(name: 'Coding')
        );

        $string = (string) $task;
        $this->assertStringContainsString('uuid=' . self::UUID, $string);
        $this->assertStringContainsString('activity=Coding', $string);
        $this->assertStringContainsString('issueTags=ABC-1', $string);
        $this->assertStringContainsString('dueAt=null', $string);
    }
}
