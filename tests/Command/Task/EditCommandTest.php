<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command\Task;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Command\Task\EditCommand;
use Tcrawf\Zebra\Task\TaskStatus;
use Tcrawf\Zebra\Tests\Helper\TestEditorHelper;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;

class EditCommandTest extends TaskCommandTestCase
{
    private CommandTester $tester;
    private string|null $editor = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tester = $this->setupCommandTester(new EditCommand(
            $this->tasks,
            $this->activityRepository,
            $this->projectRepository,
            $this->autocompletion,
            new TimezoneFormatter()
        ));
    }

    protected function tearDown(): void
    {
        if ($this->editor !== null) {
            @unlink($this->editor);
            @unlink($this->editor . '.state');
        }
        parent::tearDown();
    }

    public function testFlagsChangeOnlyTheGivenFields(): void
    {
        $this->saveTask(dueAt: 1767225600, activity: $this->activity);

        $this->assertSame(0, $this->tester->execute(['uuid' => self::UUID, '--status' => 'in-progress']));

        $task = $this->tasks->get(self::UUID);
        $this->assertSame(TaskStatus::InProgress, $task?->status);
        $this->assertSame('ABC-1 Write report', $task->summary);
        $this->assertSame(1767222000, $task->getCreatedAtTimestamp());
        $this->assertSame(1767225600, $task->getDueAtTimestamp());
        $this->assertSame('Coding', $task->activity?->name);
    }

    public function testAllFlags(): void
    {
        $this->saveTask();

        $this->assertSame(0, $this->tester->execute([
            'uuid' => self::UUID,
            '--summary' => 'QQ-7 New text',
            '--activity' => 'code',
            '--due' => '2026-07-01T12:00:00+02:00',
            '--issue-tag' => ['XY-9'],
        ]));

        $task = $this->tasks->get(self::UUID);
        $this->assertSame('QQ-7 New text', $task?->summary);
        $this->assertSame('Coding', $task->activity?->name);
        $this->assertSame('2026-07-01T10:00:00+00:00', $task->dueAt?->toIso8601String());
        $this->assertSame(['XY-9', 'QQ-7'], $task->issueTags);
    }

    public function testEmptyValuesRemoveActivityAndDueDate(): void
    {
        $this->saveTask(dueAt: 1767225600, activity: $this->activity);

        $this->tester->execute(['uuid' => self::UUID, '--activity' => '', '--due' => '']);

        $this->assertNull($this->tasks->get(self::UUID)?->activity);
        $this->assertNull($this->tasks->get(self::UUID)->dueAt);
    }

    /**
     * @param array<string, string> $input
     */
    #[DataProvider('invalidInputProvider')]
    public function testInvalidFlagsChangeNothing(array $input, string $message): void
    {
        $this->saveTask();
        $before = $this->tasks->get(self::UUID)?->toArray();

        $this->assertSame(1, $this->tester->execute($input + ['uuid' => self::UUID]));

        $this->assertStringContainsString($message, $this->tester->getDisplay());
        $this->assertSame($before, $this->tasks->get(self::UUID)?->toArray());
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function invalidInputProvider(): array
    {
        return [
            'unknown task' => [['uuid' => 'ffffffff', '--summary' => 'X'], "'ffffffff' not found"],
            'blank summary' => [['--summary' => ' '], 'cannot be empty'],
            'unknown activity' => [['--activity' => 'nope'], "Activity 'nope' not found"],
            'bad due date' => [['--due' => 'not a date'], 'Invalid due date format'],
            'unknown status' => [['--status' => 'later'], "Invalid status 'later'"],
            'complete status' => [['--status' => 'complete'], 'Cannot set status to complete'],
        ];
    }

    public function testCompletedTaskCannotBeEdited(): void
    {
        $this->saveTask(status: TaskStatus::Complete);

        $this->assertSame(1, $this->tester->execute(['uuid' => self::UUID, '--summary' => 'X']));
        $this->assertStringContainsString('Cannot edit a complete task', $this->tester->getDisplay());
    }

    public function testEditorWithoutChanges(): void
    {
        $this->saveTask();

        $this->assertSame(0, $this->editWith(['no-change', null]));
        $this->assertStringContainsString('No changes made', $this->tester->getDisplay());
    }

    public function testEditorUpdatesTask(): void
    {
        $this->saveTask(activity: $this->activity);

        $this->assertSame(0, $this->editWith(['custom', (string) json_encode([
            'summary' => 'QQ-7 New text',
            'status' => 'in-progress',
            'activity' => null,
            'due' => '2026-07-01T12:00:00+02:00',
            'issueTags' => ['XY-9'],
            'completionNote' => 'half done',
        ])]));

        $task = $this->tasks->get(self::UUID);
        $this->assertSame('QQ-7 New text', $task?->summary);
        $this->assertSame(TaskStatus::InProgress, $task->status);
        $this->assertNull($task->activity);
        $this->assertSame('2026-07-01T10:00:00+00:00', $task->dueAt?->toIso8601String());
        $this->assertSame(['XY-9', 'QQ-7'], $task->issueTags);
        $this->assertSame('half done', $task->completionNote);
        $this->assertSame(1767222000, $task->getCreatedAtTimestamp());
    }

    #[DataProvider('editorActivityProvider')]
    public function testEditorResolvesActivityByAliasOrId(string $identifier): void
    {
        $this->saveTask();

        $this->assertSame(0, $this->editWith(['custom', (string) json_encode([
            'summary' => 'Task',
            'activity' => ['key' => ['source' => 'zebra', 'id' => $identifier]],
        ])]));

        $this->assertSame('Coding', $this->tasks->get(self::UUID)?->activity?->name);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function editorActivityProvider(): array
    {
        return ['alias' => ['code'], 'id' => ['1']];
    }

    #[DataProvider('invalidEditorContentProvider')]
    public function testInvalidEditorContentCanBeAbandoned(string $content, string $message): void
    {
        $this->saveTask();
        $before = $this->tasks->get(self::UUID)?->toArray();
        $this->tester->setInputs(['no']);

        $this->assertSame(1, $this->editWith(['custom', $content]));

        $this->assertStringContainsString($message, $this->tester->getDisplay());
        $this->assertSame($before, $this->tasks->get(self::UUID)?->toArray());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidEditorContentProvider(): array
    {
        return [
            'broken JSON' => ['{"summary": ', 'Invalid JSON'],
            'missing summary' => ['{"status": "open"}', 'must contain summary'],
            'blank summary' => ['{"summary": " "}', 'cannot be empty'],
            'bad due date' => ['{"summary": "X", "due": "not a date"}', 'Invalid due date format'],
            'complete status' => ['{"summary": "X", "status": "complete"}', 'Cannot set status to complete'],
            'unknown status' => ['{"summary": "X", "status": "later"}', "Invalid status 'later'"],
        ];
    }

    public function testInvalidJsonCanBeCorrectedInSecondAttempt(): void
    {
        $this->saveTask();
        $this->tester->setInputs(['yes']);

        $this->assertSame(0, $this->editWith(['sequence', ['{"summary": ', '{"summary": "Fixed"}']]));
        $this->assertSame('Fixed', $this->tasks->get(self::UUID)?->summary);
    }

    /**
     * @param array{string, string|array<string>|null} $script Arguments for the test editor script
     */
    private function editWith(array $script): int
    {
        $this->editor = TestEditorHelper::createTestEditorScript(...$script);

        return $this->tester->execute(['uuid' => self::UUID, '--editor' => $this->editor]);
    }
}
