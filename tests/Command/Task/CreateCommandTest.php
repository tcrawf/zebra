<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command\Task;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Command\Task\CreateCommand;
use Tcrawf\Zebra\Task\TaskStatus;

class CreateCommandTest extends TaskCommandTestCase
{
    private CommandTester $tester;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tester = $this->setupCommandTester(
            new CreateCommand($this->tasks, $this->activityRepository, $this->projectRepository)
        );
    }

    public function testCreatesMinimalTask(): void
    {
        $this->assertSame(0, $this->tester->execute(['summary' => 'ABC-1 Write report']));

        $tasks = $this->tasks->all();
        $this->assertCount(1, $tasks);
        $this->assertSame('ABC-1 Write report', $tasks[0]->summary);
        $this->assertSame(TaskStatus::Open, $tasks[0]->status);
        $this->assertSame(['ABC-1'], $tasks[0]->issueTags);
        $this->assertStringContainsString($tasks[0]->uuid, $this->tester->getDisplay());
    }

    public function testCreatesTaskWithAllOptions(): void
    {
        $this->assertSame(0, $this->tester->execute([
            'summary' => 'Write report',
            '--activity' => 'code',
            '--due' => '2026-07-01T12:00:00+02:00',
            '--issue-tag' => ['XY-1', 'XY-2'],
            '--status' => 'in-progress',
        ]));

        $task = $this->tasks->all()[0];
        $this->assertSame('Coding', $task->activity?->name);
        $this->assertSame('2026-07-01T10:00:00+00:00', $task->dueAt?->toIso8601String());
        $this->assertSame(['XY-1', 'XY-2'], $task->issueTags);
        $this->assertSame(TaskStatus::InProgress, $task->status);
    }

    /**
     * @param array<string, string> $input
     */
    #[DataProvider('invalidInputProvider')]
    public function testInvalidInputCreatesNothing(array $input, string $message): void
    {
        $this->assertSame(1, $this->tester->execute($input + ['summary' => 'Task']));

        $this->assertStringContainsString($message, $this->tester->getDisplay());
        $this->assertSame([], $this->tasks->all());
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function invalidInputProvider(): array
    {
        return [
            'blank summary' => [['summary' => '  '], 'cannot be empty'],
            'unknown activity' => [['--activity' => 'nope'], "Activity 'nope' not found"],
            'bad due date' => [['--due' => 'not a date'], 'Invalid due date format'],
            'unknown status' => [['--status' => 'later'], "Invalid status 'later'"],
            'complete status' => [['--status' => 'complete'], 'Cannot create a task with complete status'],
        ];
    }
}
