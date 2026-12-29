<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command\Task;

use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Command\Task\ListCommand;
use Tcrawf\Zebra\Task\TaskStatus;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;

class ListCommandTest extends TaskCommandTestCase
{
    private CommandTester $tester;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tester = $this->setupCommandTester(new ListCommand($this->tasks, new TimezoneFormatter()));
    }

    public function testEmptyList(): void
    {
        $this->assertSame(0, $this->tester->execute([]));
        $this->assertStringContainsString('No tasks found', $this->tester->getDisplay());
    }

    public function testCompletedTasksAreHiddenUnlessRequested(): void
    {
        $this->saveTask('Still open');
        $this->saveTask('Finished', TaskStatus::Complete, 'abcdef34');

        $this->tester->execute([]);
        $this->assertStringContainsString('Still open', $this->tester->getDisplay());
        $this->assertStringNotContainsString('Finished', $this->tester->getDisplay());

        $this->tester->execute(['--status' => 'complete']);
        $this->assertStringNotContainsString('Still open', $this->tester->getDisplay());
        $this->assertStringContainsString('Finished', $this->tester->getDisplay());
    }

    public function testSortsByStatusThenDueDateThenCreation(): void
    {
        $this->saveTask('E-progress', TaskStatus::InProgress, 'aaaaaaa1', dueAt: 1);
        $this->saveTask('D-young', uuid: 'aaaaaaa2', createdAt: 200);
        $this->saveTask('C-old', uuid: 'aaaaaaa3', createdAt: 100);
        $this->saveTask('B-late', uuid: 'aaaaaaa4', dueAt: 1767229200);
        $this->saveTask('A-early', uuid: 'aaaaaaa5', dueAt: 1767225600);

        $this->tester->execute([]);

        preg_match_all('/[A-E]-[a-z]+/', $this->tester->getDisplay(), $matches);
        $this->assertSame(['A-early', 'B-late', 'C-old', 'D-young', 'E-progress'], $matches[0]);
    }

    public function testFiltersByTagAndDueDate(): void
    {
        $this->saveTask('ABC-1 first', uuid: 'aaaaaaa1', dueAt: 1767225600);
        $this->saveTask('XY-2 second', uuid: 'aaaaaaa2');

        $this->tester->execute(['--issue-tag' => ['XY-2']]);
        $this->assertStringNotContainsString('aaaaaaa1', $this->tester->getDisplay());
        $this->assertStringContainsString('aaaaaaa2', $this->tester->getDisplay());

        $this->tester->execute(['--due-before' => '2026-12-31']);
        $this->assertStringContainsString('aaaaaaa1', $this->tester->getDisplay());
        $this->assertStringNotContainsString('aaaaaaa2', $this->tester->getDisplay());
    }

    public function testLongSummaryIsWrappedWithoutLosingWords(): void
    {
        $words = array_map(static fn(int $i): string => "word{$i}", range(1, 30));
        $this->saveTask(implode(' ', $words), activity: $this->activity);

        $this->tester->execute([]);

        preg_match_all('/word\d+/', $this->tester->getDisplay(), $matches);
        $this->assertSame($words, $matches[0]);
        $this->assertStringContainsString('Coding', $this->tester->getDisplay());
    }

    public function testInvalidStatus(): void
    {
        $this->assertSame(1, $this->tester->execute(['--status' => 'later']));
        $this->assertStringContainsString("Invalid status 'later'", $this->tester->getDisplay());
    }
}
