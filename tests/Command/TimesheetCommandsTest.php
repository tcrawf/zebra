<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Tcrawf\Zebra\Activity\Activity;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Command\Autocompletion\ActivityOrProjectAutocompletion;
use Tcrawf\Zebra\Command\Autocompletion\TimesheetAutocompletion;
use Tcrawf\Zebra\Command\TimesheetCreateCommand;
use Tcrawf\Zebra\Command\TimesheetDeleteCommand;
use Tcrawf\Zebra\Command\TimesheetListCommand;
use Tcrawf\Zebra\Command\TimesheetMergeCommand;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Role\Role;
use Tcrawf\Zebra\Tests\Helper\TestEditorHelper;
use Tcrawf\Zebra\Tests\Helper\TimesheetSyncTestCase;
use Tcrawf\Zebra\User\UserRepositoryInterface;

/**
 * Checks the commands that change or show stored timesheets.
 */
class TimesheetCommandsTest extends TimesheetSyncTestCase
{
    private const array UNKNOWN_ACTIVITY = ['activity' => ['key' => ['source' => 'zebra', 'id' => 999]]];

    public function testTimesheetWithUnknownActivityIsListed(): void
    {
        $this->storeTimesheet(self::UNKNOWN_ACTIVITY);
        $this->storeTimesheet(['uuid' => 'abcdef02']);
        $output = $this->listTimesheets();

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertStringContainsString(self::UUID, $output);
        $this->assertStringContainsString('999', $output);
        $this->assertStringContainsString('abcdef02', $output);
    }

    public function testTimesheetWithUnknownActivityIsDeleted(): void
    {
        $this->storeTimesheet(self::UNKNOWN_ACTIVITY);
        $this->execute(new TimesheetDeleteCommand(
            $this->timesheets,
            $this->zebraTimesheets,
            $this->createStub(TimesheetAutocompletion::class)
        ), ['timesheet' => 'abcd', '--force' => true]);

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertSame([], $this->timesheets->all());
    }

    public function testTimesheetWithUnknownActivityIsEditedAndKeepsItsActivity(): void
    {
        $this->storeTimesheet(self::UNKNOWN_ACTIVITY);
        $this->edit(['timesheet' => 'abcd', '--time' => '1,5']);

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertSame(1.5, $this->getTimesheet()->time);
        $this->assertSame('999', $this->getTimesheet()->activityKey->toString());
    }

    public function testListShowsTextUnchangedAndRemovesControlSequences(): void
    {
        $this->storeTimesheet(['description' => "AB-1 <info>x</info> \e[2J\\end"]);

        $this->assertStringContainsString('AB-1 <info>x</info> \\end', $this->listTimesheets());
    }

    #[DataProvider('refusedMergeProvider')]
    public function testMergeIsRefused(array $data, string $message): void
    {
        $this->storeTimesheet();
        $this->storeTimesheet($data + ['uuid' => 'abcdef02']);
        $before = $this->storage->read();
        $output = $this->merge();

        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringContainsString($message, $output);
        $this->assertSame($before, $this->storage->read());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refusedMergeProvider(): array
    {
        return [
            'other date' => [['date' => '2026-03-11'], 'Only timesheets of the same day can be merged'],
            'individual' => [['individualAction' => true, 'roleId' => null], 'different role'],
            'other role' => [['roleId' => 2], 'different role'],
        ];
    }

    public function testIndividualAndRolelessTimesheetsAreNotMerged(): void
    {
        $this->storeTimesheet(['roleId' => null]);
        $this->storeTimesheet(['uuid' => 'abcdef02', 'roleId' => null, 'individualAction' => true]);

        $this->assertStringContainsString('individual actions cannot be merged', $this->merge());
        $this->assertCount(2, $this->timesheets->all());
    }

    public function testMergeIntoSyncedTimesheetIsPushed(): void
    {
        $this->createSyncedTimesheet();
        $this->storeTimesheet(['uuid' => 'abcdef02', 'time' => 2.0]);
        $this->merge();
        $this->assertSame(Command::SUCCESS, $this->status);

        $this->push(['--date' => self::DAY, '--force' => true]);
        $this->assertSame(['PUT 555'], $this->api->getWrites());
        $this->assertSame(3.0, $this->api->entries[555]['time']);
    }

    public function testCreateAsksBeforePartialMatchIsUsed(): void
    {
        $output = $this->create('dev', [], ['no']);
        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringContainsString("No activity has the exact alias 'dev'", $output);
        $this->assertSame([], $this->timesheets->all());

        $this->create('dev', [], ['yes']);
        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertCount(1, $this->timesheets->all());
    }

    public function testCreateNamesPartialMatchWithoutQuestions(): void
    {
        $output = $this->create('dev');

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertStringContainsString('(alias: development, ID: 123). It is used.', $output);
    }

    public function testCreateFailsWithSeveralMatchesWithoutQuestions(): void
    {
        $output = $this->create('e');

        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringContainsString('development (ID: 123), meetings (ID: 124)', $output);
        $this->assertSame([], $this->timesheets->all());
    }

    #[DataProvider('invalidCreateProvider')]
    public function testCreateRefusesImpossibleValues(array $input, string $message): void
    {
        $output = $this->create('development', $input);

        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringContainsString($message, $output);
        $this->assertSame([], $this->timesheets->all());
    }

    /**
     * @return list<array{array<string, string>, string}>
     */
    public static function invalidCreateProvider(): array
    {
        return [
            [['time' => '1h30'], 'must be a number of hours'],
            [['time' => '150'], 'more than 24 hours'],
            [['--date' => '2025-02-30'], 'does not exist'],
        ];
    }

    public function testCreateAcceptsDecimalComma(): void
    {
        $this->create('development', ['time' => '1,5']);

        $this->assertSame([1.5], array_column($this->storage->read(), 'time'));
    }

    #[DataProvider('invalidTypeProvider')]
    public function testEditorContentOfWrongTypeIsRejectedAndNotLost(string $content, string $message): void
    {
        $this->storeTimesheet();
        $before = $this->getTimesheet()->toArray();
        $editor = TestEditorHelper::createTestEditorScript('sequence', [$content, null]);
        $output = $this->edit(['timesheet' => self::UUID, '--editor' => $editor], ['']);
        unlink($editor);
        unlink($editor . '.state');

        $this->assertStringContainsString($message, $output);
        $this->assertStringContainsString('No changes made', $output, 'The editor must open again');
        $this->assertSame($before, $this->getTimesheet()->toArray());
    }

    /**
     * @return list<array{string, string}>
     */
    public static function invalidTypeProvider(): array
    {
        return [
            ['"text"', 'must be a JSON object'],
            ['{"date": "2026-03-10", "time": 1, "description": ["a"]}', 'description must be a text'],
            ['{"date": "2026-03-10", "time": 1, "description": 5}', 'description must be a text'],
            ['{"date": "2026-03-10", "time": 1, "clientDescription": {}}', 'clientDescription must be a text'],
            ['{"date": "2026-03-10", "time": 1, "doNotSync": "false"}', 'doNotSync must be true or false'],
            ['{"date": "2026-03-10", "time": 1, "isIndividual": "no"}', 'isIndividual must be true or false'],
            ['{"date": "2026-03-10", "time": 1, "role_id": [1]}', 'role_id must be a number'],
            ['{"date": "2026-03-10", "time": 1, "activity": {"key": {"id": []}}}', 'needs an alias or an ID'],
            ['{"date": "2026-03-10", "time": 1, "activity": "meetings"}', 'needs an alias or an ID'],
            ['{"date": 20260310, "time": 1}', 'date must be a text'],
            ['{"date": "2025-02-30", "time": 1}', 'does not exist'],
            ['{"date": "2026-03-10", "time": 25}', 'more than 24'],
            ['{"date": "2026-03-10", "time": "1h"}', 'must be a number of hours'],
        ];
    }

    public function testWrongEditorContentFailsWithoutInteraction(): void
    {
        $this->storeTimesheet();
        $editor = TestEditorHelper::createTestEditorScript('custom', '{"date": "2026-03-10", "time": 99}');
        foreach ([null, []] as $answers) {
            $output = $this->edit(['timesheet' => self::UUID, '--editor' => $editor], $answers);
            $this->assertSame(Command::FAILURE, $this->status);
            $this->assertStringContainsString('The timesheet was not changed', $output);
        }
        unlink($editor);
    }

    public function testDeleteAndMergeFailIfTheInputEndsBeforeTheAnswer(): void
    {
        $this->storeTimesheet();
        $this->storeTimesheet(['uuid' => 'abcdef02']);
        $autocompletion = $this->createStub(TimesheetAutocompletion::class);

        $delete = new TimesheetDeleteCommand($this->timesheets, $this->zebraTimesheets, $autocompletion);
        $this->execute($delete, ['timesheet' => self::UUID], []);
        $this->assertSame(Command::FAILURE, $this->status);

        $merge = new TimesheetMergeCommand($this->timesheets, $autocompletion);
        $this->execute($merge, ['timesheets' => [self::UUID, 'abcdef02']], []);
        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertCount(2, $this->timesheets->all());
    }

    public function testEditorClearsClientDescriptionWithNull(): void
    {
        $this->storeTimesheet(['clientDescription' => 'For the client']);
        $editor = TestEditorHelper::createTestEditorScript(
            'custom',
            '{"date": "2026-03-10", "time": "1,5", "clientDescription": null}'
        );
        $this->edit(['timesheet' => self::UUID, '--editor' => $editor]);
        unlink($editor);

        $this->assertNull($this->getTimesheet()->clientDescription);
        $this->assertSame(1.5, $this->getTimesheet()->time);
    }

    private function listTimesheets(): string
    {
        return $this->execute(
            new TimesheetListCommand($this->timesheets, $this->createStub(FrameRepositoryInterface::class)),
            ['--date' => self::DAY]
        );
    }

    private function merge(): string
    {
        return $this->execute(
            new TimesheetMergeCommand($this->timesheets, $this->createStub(TimesheetAutocompletion::class)),
            ['timesheets' => [self::UUID, 'abcdef02'], '--force' => true]
        );
    }

    /**
     * @param array<string, string> $input
     * @param list<string>|null $answers
     */
    private function create(string $activity, array $input = [], ?array $answers = null): string
    {
        $activities = $this->createStub(ActivityRepositoryInterface::class);
        $known = array_values(array_map(
            static fn(Activity $activity): Activity => new Activity(
                $activity->entityKey,
                $activity->name,
                '',
                $activity->projectEntityKey,
                strtolower($activity->name)
            ),
            $this->knownActivities
        ));
        $activities->method('getByAlias')->willReturnCallback(
            static fn(string $alias): ?Activity => array_find($known, static fn($item) => $item->alias === $alias)
        );
        $activities->method('searchByAlias')->willReturnCallback(static fn(string $text): array => array_values(
            array_filter($known, static fn(Activity $item): bool => str_contains((string) $item->alias, $text))
        ));
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('getCurrentUserDefaultRole')->willReturn(new Role(1, null, 'Developer'));

        return $this->execute(
            new TimesheetCreateCommand(
                $this->timesheets,
                $activities,
                $users,
                $this->createStub(ActivityOrProjectAutocompletion::class)
            ),
            $input + ['activity' => $activity, 'description' => 'Text', 'time' => '1', '--date' => self::DAY],
            $answers
        );
    }
}
