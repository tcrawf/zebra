<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command\Task;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Command\Task\CompleteCommand;
use Tcrawf\Zebra\Command\Task\CreateCommand;
use Tcrawf\Zebra\Command\Task\EditCommand;
use Tcrawf\Zebra\Command\Task\ListCommand;
use Tcrawf\Zebra\Editor\ExternalEditor;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;

/**
 * Checks times, text and edited values of tasks for a user in Zurich.
 */
class TaskTimesTest extends TaskCommandTestCase
{
    private string $originalTimezone;
    private string $display = '';
    /** @var list<string> The texts that were shown in the editor */
    private array $shownTexts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Zurich');
        putenv('TZ=Europe/Zurich');
        $_SERVER['TZ'] = 'Europe/Zurich';
    }

    protected function tearDown(): void
    {
        putenv('TZ=UTC');
        $_SERVER['TZ'] = 'UTC';
        date_default_timezone_set($this->originalTimezone);
        parent::tearDown();
    }

    public function testTimesAreShownInLocalTime(): void
    {
        $this->execute(
            new CreateCommand($this->tasks, $this->activityRepository, $this->projectRepository),
            ['summary' => 'Write', '--due' => '2026-12-31 09:00']
        );
        $this->assertStringContainsString('Due: 2026-12-31 09:00:00', $this->display);

        $uuid = $this->tasks->all()[0]->uuid;
        $this->execute($this->editCommand(new ExternalEditor()), ['uuid' => $uuid, '--summary' => 'New']);
        $this->assertStringContainsString('Due: 2026-12-31 09:00:00', $this->display);

        $this->execute(
            new CompleteCommand($this->tasks, $this->autocompletion),
            ['uuid' => $uuid, '--at' => '2026-12-30 10:00', '--note' => '<fg=bogus>done']
        );
        $this->assertStringContainsString('Completed at: 2026-12-30 10:00:00', $this->display);
        $this->assertStringContainsString('Completion note: <fg=bogus>done', $this->display);
    }

    #[DataProvider('dueFilterProvider')]
    public function testDueFilters(string $option, string $value, bool $isListed): void
    {
        $this->saveTask('Report', dueAt: (int) strtotime('2026-12-31 09:00'));

        $this->assertSame(0, $this->execute($this->listCommand(), [$option => $value]));
        $this->assertSame($isListed, str_contains($this->display, 'Report'));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function dueFilterProvider(): array
    {
        return [
            'before, same day' => ['--due-before', '2026-12-31', true],
            'before, previous day' => ['--due-before', '2026-12-30', false],
            'before, earlier time' => ['--due-before', '2026-12-31 08:59', false],
            'after, same day' => ['--due-after', '2026-12-31', true],
            'after, next day' => ['--due-after', '2027-01-01', false],
        ];
    }

    #[DataProvider('invalidFilterProvider')]
    public function testInvalidDueFilterIsExplained(string $option): void
    {
        $this->assertSame(1, $this->execute($this->listCommand(), [$option => 'garbage']));
        $this->assertStringContainsString('Invalid date in --due-before or --due-after', $this->display);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidFilterProvider(): array
    {
        return ['before' => ['--due-before'], 'after' => ['--due-after']];
    }

    public function testMarkupInSummaryIsListedLiterally(): void
    {
        $this->saveTask("Fix <fg=bogus>x and <info>y</info>\e[2J");

        $this->assertSame(0, $this->execute($this->listCommand(), []));
        $this->assertStringContainsString('| Fix <fg=bogus>x and <info>y</info> ', $this->display);
    }

    /**
     * @param array<string, mixed> $edited
     */
    #[DataProvider('wrongTypeProvider')]
    public function testWrongTypeReopensTheEditorWithTheEditedText(array $edited, string $message): void
    {
        $this->saveTask();

        $status = $this->editJson([(string) json_encode($edited), '{"summary": "Fixed"}'], ['yes']);

        $this->assertSame(0, $status, $this->display);
        $this->assertStringContainsString($message, $this->display);
        $this->assertSame(json_encode($edited), $this->shownTexts[1]);
        $this->assertSame('Fixed', $this->tasks->get(self::UUID)?->summary);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function wrongTypeProvider(): array
    {
        return [
            'summary' => [['summary' => 5], '"summary" must be text'],
            'due' => [['summary' => 'X', 'due' => 5], '"due" must be text'],
            'note' => [['summary' => 'X', 'completionNote' => ['x']], '"completionNote" must be text'],
            'tags' => [['summary' => 'X', 'issueTags' => [1]], '"issueTags" must be a list of texts'],
        ];
    }

    public function testInvalidEditFailsWithoutInteraction(): void
    {
        $this->saveTask();

        $this->assertSame(1, $this->editJson(['{"summary": 5}'], null));
        $this->assertCount(1, $this->shownTexts);
        $this->assertStringContainsString('The task was not changed', $this->display);
    }

    public function testInvalidEditFailsWhenTheInputEndsBeforeTheAnswer(): void
    {
        $this->saveTask();

        $this->assertSame(1, $this->editJson(['{"summary": 5}'], []));
        $this->assertCount(1, $this->shownTexts);
        $this->assertStringContainsString('The task was not changed', $this->display);
    }

    public function testUnchangedDueTimeInRepeatedHourIsKept(): void
    {
        $dueAt = (int) strtotime('2026-10-25T00:10:00Z');
        $this->saveTask(dueAt: $dueAt);

        $this->assertSame(0, $this->editJson(['{"summary": "New", "due": "2026-10-25 02:10:00"}'], null));
        $this->assertSame('New', $this->tasks->get(self::UUID)?->summary);
        $this->assertSame($dueAt, $this->tasks->get(self::UUID)->getDueAtTimestamp());
    }

    /**
     * @param list<string> $edits The saved texts, one for each time the editor opens
     * @param list<string>|null $answers Null if the input is not interactive
     */
    private function editJson(array $edits, array|null $answers): int
    {
        $editor = $this->createStub(ExternalEditor::class);
        $editor->method('edit')->willReturnCallback(function (string $text) use (&$edits): string {
            $this->shownTexts[] = $text;

            return array_shift($edits) ?? $text;
        });

        return $this->execute($this->editCommand($editor), ['uuid' => self::UUID], $answers);
    }

    private function editCommand(ExternalEditor $editor): EditCommand
    {
        return new EditCommand(
            $this->tasks,
            $this->activityRepository,
            $this->projectRepository,
            $this->autocompletion,
            new TimezoneFormatter(),
            $editor
        );
    }

    private function listCommand(): ListCommand
    {
        return new ListCommand($this->tasks, new TimezoneFormatter());
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>|null $answers Null if the input is not interactive
     */
    private function execute(Command $command, array $input, array|null $answers = null): int
    {
        $tester = new CommandTester($command);
        if ($answers !== null) {
            $tester->setInputs($answers);
        }
        $status = $tester->execute($input, ['interactive' => $answers !== null]);
        $this->display = $tester->getDisplay();

        return $status;
    }
}
