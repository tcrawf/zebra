<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Tcrawf\Zebra\Client\ZebraApiException;
use Tcrawf\Zebra\Editor\ExternalEditor;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\Tests\Helper\TestEntityFactory;
use Tcrawf\Zebra\Tests\Helper\TimesheetSyncTestCase;

/**
 * Checks what timesheet:push and timesheet:pull do if a timesheet was changed on one side or on both.
 */
class TimesheetSynchronisationTest extends TimesheetSyncTestCase
{
    public function testPushCreatesEntryAndRemembersTheTimeOfZebra(): void
    {
        $this->storeTimesheet();
        $this->push(['--force' => true]);

        $this->assertSame(Command::SUCCESS, $this->status);
        $timesheet = $this->getTimesheet();
        $this->assertSame(555, $timesheet->zebraId);
        $zebraTime = Carbon::parse($this->api->time, 'Europe/Zurich')->timestamp;
        $this->assertSame($zebraTime, $timesheet->zebraUpdatedAt?->timestamp);
        $this->assertSame($zebraTime, $timesheet->updatedAt->timestamp);
    }

    public function testUnchangedTimesheetsAreNotSentAgain(): void
    {
        $this->createSyncedTimesheet();
        $this->createSyncedTimesheet([], 'abcdef02', 556);
        $output = $this->push([], []);

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertStringContainsString('2 timesheet(s) already up to date', $output);
        $this->assertSame(['GET'], $this->api->requests, 'One request must serve the whole day');
    }

    #[DataProvider('clockProvider')]
    public function testEditedTimesheetIsPushedWhateverTheLocalClockSays(string $localTime): void
    {
        $this->createSyncedTimesheet();
        Carbon::setTestNow($localTime);
        $this->changeLocally(['--time' => '2,5']);

        $this->pull(['--date' => self::DAY]);
        $this->assertSame(2.5, $this->getTimesheet()->time, 'Pull must keep the change');

        $output = $this->push(['uuid' => self::UUID, '--force' => true]);
        $this->assertSame(Command::SUCCESS, $this->status, $output);
        $this->assertSame(['PUT 555'], $this->api->getWrites());
        $this->assertSame(2.5, $this->api->entries[555]['time']);

        $this->push(['uuid' => self::UUID, '--force' => true]);
        $this->assertSame(['PUT 555'], $this->api->getWrites(), 'The second push has nothing to send');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function clockProvider(): array
    {
        return [
            'correct' => ['2026-03-10 15:00:00 Europe/Zurich'],
            'slow' => ['2026-03-01 08:00:00 Europe/Zurich'],
            'fast' => ['2026-04-01 08:00:00 Europe/Zurich'],
        ];
    }

    public function testPullTakesChangeOfZebraAlthoughTheLocalClockIsFast(): void
    {
        $this->createSyncedTimesheet();
        $this->changeEntry(['time' => 3.0]);
        $output = $this->pull(['--date' => self::DAY]);

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertStringContainsString('Pulled 1 timesheet(s)', $output);
        $this->assertSame(3.0, $this->getTimesheet()->time);
    }

    public function testPullKeepsLocalChangesAndSaysSo(): void
    {
        $this->createSyncedTimesheet();
        $this->changeLocally(['--description' => 'Local']);
        $output = $this->pull(['--date' => self::DAY]);

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertStringContainsString('has local changes that were not pushed yet', $output);
        $this->assertSame('Local', $this->getTimesheet()->description);
    }

    public function testPullReportsConflictAndKeepsTheLocalVersion(): void
    {
        $this->createConflict();
        $output = $this->pull(['--date' => self::DAY]);

        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringContainsString('was changed both locally and in Zebra', $output);
        $this->assertStringContainsString('timesheet:pull abcdef01 --force', $output);
        $this->assertStringContainsString('timesheet:push abcdef01 --force --overwrite', $output);
        $this->assertSame('Local', $this->getTimesheet()->description);
    }

    public function testForcedPullTakesTheVersionOfZebra(): void
    {
        $this->createConflict();
        $output = $this->pull(['--date' => self::DAY, '--force' => true]);

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertStringContainsString('Replaced the local version of timesheet abcdef01: 1.00 hours', $output);
        $this->assertSame('Remote', $this->getTimesheet()->description);

        $this->push(['--date' => self::DAY, '--force' => true]);
        $this->assertSame([], $this->api->getWrites());
    }

    public function testForcedPushDoesNotOverwriteChangesInZebra(): void
    {
        $this->createConflict();
        $output = $this->push(['--date' => self::DAY, '--force' => true]);

        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringContainsString('timesheet:pull --force', $output);
        $this->assertStringContainsString('timesheet:push --overwrite', $output);
        $this->assertSame([], $this->api->getWrites());
        $this->assertSame('Remote', $this->api->entries[555]['description']);
    }

    public function testPushOverwritesChangesInZebraWhenAsked(): void
    {
        $this->createConflict();
        $this->push(['--date' => self::DAY, '--force' => true, '--overwrite' => true]);

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertSame('Local', $this->api->entries[555]['description']);
    }

    public function testPushAsksForEachConflictAndDoesNotOverwriteByDefault(): void
    {
        $this->createConflict();
        $output = $this->push(['--date' => self::DAY], ['Confirm all', '']);
        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringContainsString('2026-03-10 Conflict 555', $output);
        $this->assertSame([], $this->api->getWrites());

        $this->push(['--date' => self::DAY], ['Confirm all', 'yes']);
        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertSame('Local', $this->api->entries[555]['description']);
    }

    public function testChangeInZebraOnlyIsNotOverwrittenByAnUnchangedTimesheet(): void
    {
        $this->createSyncedTimesheet();
        $this->changeEntry(['description' => 'Remote']);
        $this->push(['--date' => self::DAY, '--force' => true]);

        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertSame([], $this->api->getWrites());
    }

    public function testEntryThatWasMovedInZebraIsStillFound(): void
    {
        $this->createSyncedTimesheet();
        $this->createSyncedTimesheet([], 'abcdef02', 556);
        $this->changeEntry(['date' => '2026-03-11']);
        $output = $this->push(['--date' => self::DAY, '--force' => true]);

        $this->assertStringContainsString('Conflict: the entry with ID 555', $output);
        $this->assertSame([], $this->api->getWrites());
    }

    public function testOldTimesheetWithoutSyncTimeAndSameContentsIsUpToDate(): void
    {
        $this->api->setEntry(555);
        $this->storeTimesheet(['zebraId' => 555]);
        $this->push(['--date' => self::DAY, '--force' => true]);

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertSame([], $this->api->getWrites());
        $this->assertNotNull($this->getTimesheet()->zebraUpdatedAt);
    }

    public function testOldTimesheetThatIsNewerThanZebraIsPushed(): void
    {
        $this->api->setEntry(555);
        $this->storeTimesheet(['zebraId' => 555, 'time' => 2.0]);
        $this->push(['--date' => self::DAY, '--force' => true]);

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertSame(2.0, $this->api->entries[555]['time']);
    }

    public function testOldTimesheetThatIsOlderThanZebraIsAConflict(): void
    {
        $this->api->setEntry(555, ['time' => 3.0]);
        $this->storeTimesheet(['zebraId' => 555, 'time' => 2.0, 'updatedAt' => 1_000_000]);

        $this->push(['--date' => self::DAY, '--force' => true]);
        $this->assertSame(Command::FAILURE, $this->status);
        $output = $this->pull(['--date' => self::DAY]);
        $this->assertSame(Command::FAILURE, $this->status);

        $this->assertStringContainsString('it is unknown which side was changed', $output);
        $this->assertSame([], $this->api->getWrites());
        $this->assertSame(2.0, $this->getTimesheet()->time);
    }

    public function testClearedFieldsAreClearedInZebra(): void
    {
        $this->createSyncedTimesheet(['client_description' => 'For the client']);
        $this->changeLocally(['--client-description' => '', '--individual' => true]);
        $output = $this->push(['uuid' => self::UUID, '--force' => true]);

        $this->assertSame('', $this->api->sentData[0]['client_description']);
        $this->assertSame('', $this->api->sentData[0]['role_id']);
        $this->assertNull($this->api->entries[555]['client_description']);
        $this->assertNull($this->api->entries[555]['role_id']);
        $this->assertStringContainsString('is an individual action, but Zebra does not show', $output);
        $this->assertTrue($this->getTimesheet()->individualAction);
    }

    public function testEmptyFieldsAreNotSentIfThereIsNothingToClear(): void
    {
        $this->createSyncedTimesheet();
        $this->changeLocally(['--time' => '2']);
        $this->push(['uuid' => self::UUID, '--force' => true]);

        $this->assertArrayNotHasKey('client_description', $this->api->sentData[0]);
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $change
     */
    #[DataProvider('ignoredFieldProvider')]
    public function testValueThatZebraDoesNotAcceptIsReported(
        string $apiField,
        string $label,
        array $entry,
        array $change
    ): void {
        $this->createSyncedTimesheet($entry);
        $this->changeLocally($change);
        $local = $this->getTimesheet()->toArray();
        $this->api->ignoredFields = [$apiField];
        $output = $this->push(['uuid' => self::UUID, '--force' => true]);

        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringContainsString("Different: {$label} (in Zebra:", $output);
        $this->assertStringNotContainsString('Pushed', $output);
        $stored = $this->getTimesheet()->toArray();
        unset($local['updatedAt'], $stored['updatedAt'], $local['zebraUpdatedAt'], $stored['zebraUpdatedAt']);
        $this->assertSame($local, $stored, 'The local value must stay');

        // It still counts as changed, so that the next push tries again
        $this->api->ignoredFields = [];
        $this->push(['uuid' => self::UUID, '--force' => true]);
        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertSame(['PUT 555', 'PUT 555'], $this->api->getWrites());
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>, array<string, mixed>}>
     */
    public static function ignoredFieldProvider(): array
    {
        return [
            'time' => ['time', 'time', [], ['--time' => '2']],
            'date' => ['date', 'date', [], ['--date' => '2026-03-09']],
            'description' => ['description', 'description', [], ['--description' => 'New']],
            'cleared client description' => [
                'client_description',
                'client description',
                ['client_description' => 'For the client'],
                ['--client-description' => ''],
            ],
        ];
    }

    public function testRoleIsSentAlthoughTheUserLostIt(): void
    {
        $this->createSyncedTimesheet(['role_id' => 2]);
        $this->changeLocally(['--time' => '2']);
        unset($this->roles[2]);
        $output = $this->push(['uuid' => self::UUID, '--force' => true]);

        $this->assertSame(Command::SUCCESS, $this->status, $output);
        $this->assertSame(2, $this->api->sentData[0]['role_id']);
        $this->assertSame(2, $this->getTimesheet()->roleId);
    }

    public function testIndividualFlagIsKeptIfZebraDoesNotReturnIt(): void
    {
        $this->storeTimesheet(['individualAction' => true, 'roleId' => null]);
        $this->api->hiddenFields = ['individual_action'];
        $output = $this->push(['uuid' => self::UUID, '--force' => true]);
        $this->assertSame(Command::SUCCESS, $this->status, $output);
        $this->assertTrue($this->getTimesheet()->individualAction);

        $this->changeEntry(['time' => 2.0]);
        $this->pull(['uuid' => self::UUID]);
        $this->assertSame(2.0, $this->getTimesheet()->time);
        $this->assertTrue($this->getTimesheet()->individualAction);
    }

    public function testErrorOfTheServerIsNotTakenForADeletedEntry(): void
    {
        $this->createSyncedTimesheet();
        $this->api->errors['GET 555'] = new ZebraApiException('404 is part of this message', 500);
        $output = $this->pull(['uuid' => self::UUID, '--force' => true]);

        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringNotContainsString('deleted', $output);
        $this->assertNotNull($this->timesheets->get(self::UUID));
    }

    public function testLocalTimesheetOfDeletedEntryIsOnlyDeletedWithConsent(): void
    {
        $this->createSyncedTimesheet();
        $this->api->entries = [];

        $output = $this->pull(['uuid' => self::UUID]);
        $this->assertStringContainsString('Use --force to delete it as well', $output);
        $this->assertNotNull($this->timesheets->get(self::UUID));

        $this->pull(['uuid' => self::UUID], ['no']);
        $this->assertNotNull($this->timesheets->get(self::UUID));

        $output = $this->pull(['uuid' => self::UUID, '--force' => true]);
        $this->assertStringContainsString('Local timesheet deleted', $output);
        $this->assertNull($this->timesheets->get(self::UUID));
    }

    public function testPushOfDeletedEntryFails(): void
    {
        $this->createSyncedTimesheet();
        $this->changeLocally(['--time' => '2']);
        $this->api->entries = [];
        $output = $this->push(['uuid' => self::UUID, '--force' => true]);

        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringContainsString('does not exist in Zebra anymore', $output);
        $this->assertSame([], $this->api->getWrites());
    }

    public function testPullOfOneTimesheetDoesNotTouchOthers(): void
    {
        $this->createSyncedTimesheet();
        $this->createSyncedTimesheet([], 'abcdef02', 556);
        $this->changeEntry(['time' => 3.0]);
        $this->changeEntry(['time' => 4.0], 556);
        $this->api->setEntry(557);
        $this->pull(['uuid' => self::UUID]);

        $this->assertSame(3.0, $this->getTimesheet()->time);
        $this->assertSame(1.0, $this->getTimesheet('abcdef02')->time);
        $this->assertCount(2, $this->timesheets->all());
    }

    public function testUnreadableEntriesAreSkippedAndListed(): void
    {
        $this->api->setEntry(555, ['occupation_id' => 999]);
        $this->api->setEntry(556, ['time' => 1.1]);
        $this->api->setEntry(557);
        $output = $this->pull(['--date' => self::DAY]);

        $this->assertStringContainsString('Skipped 2 entries of Zebra', $output);
        $this->assertStringContainsString('ID 555: Activity not found', $output);
        $this->assertStringContainsString('ID 556: ', $output);
        $this->assertStringContainsString('Pulled 1 timesheet(s)', $output);
        $this->assertNotNull($this->timesheets->getByZebraId(557));
    }

    public function testUnreadableLocalEntryDoesNotStopThePushOfOthers(): void
    {
        $this->createSyncedTimesheet();
        $this->createSyncedTimesheet([], 'abcdef02', 556);
        $this->changeEntry(['time' => 1.1]);
        $this->changeLocally(['--time' => '2'], 'abcdef02');
        $output = $this->push(['--date' => self::DAY, '--force' => true]);

        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringContainsString('The entry with ID 555 cannot be read', $output);
        $this->assertSame(['PUT 556'], $this->api->getWrites());
    }

    public function testMissingEntriesAreListedAfterPullAndNotDeleted(): void
    {
        $this->createSyncedTimesheet();
        $this->createSyncedTimesheet([], 'abcdef02', 556);
        unset($this->api->entries[555]);
        $output = $this->pull(['--date' => self::DAY]);

        $this->assertStringContainsString('Zebra has no entry on this day', $output);
        $this->assertStringContainsString('abcdef01 (Zebra ID: 555)', $output);
        $this->assertStringNotContainsString('abcdef02 (Zebra ID', $output);
        $this->assertCount(2, $this->timesheets->all());
    }

    public function testUpdateThatCannotBeLoadedAfterwardsIsReported(): void
    {
        $this->createSyncedTimesheet(['client_description' => 'Client']);
        $this->changeLocally(['--time' => '2']);
        $this->createSyncedTimesheet(['client_description' => 'Client'], 'abcdef02', 556);
        $before = $this->getTimesheet()->toArray();
        $this->api->errors['GET 555'] = new ZebraApiException('Timeout', 0);
        $output = $this->push(['--date' => self::DAY, '--force' => true]);

        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertSame(['PUT 555'], $this->api->getWrites());
        $this->assertStringContainsString('was updated in Zebra, but it could not be loaded afterwards', $output);
        $this->assertSame($before, $this->getTimesheet()->toArray());
    }

    public function testUnknownActivityIsNotPushed(): void
    {
        $this->storeTimesheet(['activity' => ['key' => ['source' => 'zebra', 'id' => 999]]]);
        $output = $this->push(['uuid' => self::UUID, '--force' => true]);

        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringContainsString('activity (ID 999) does not exist in the project data', $output);
        $this->assertSame([], $this->api->getWrites());
    }

    public function testEditDoesNotReplaceLocalChanges(): void
    {
        $this->createConflict();
        $output = $this->edit(['timesheet' => self::UUID, '--sync-remote' => true, '--time' => '4']);

        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringContainsString('was changed both locally and in Zebra', $output);
        $this->assertSame('Local', $this->getTimesheet()->description);
        $this->assertSame(1.0, $this->getTimesheet()->time);
    }

    public function testEditTakesTheNewVersionOfZebraFirst(): void
    {
        $this->createSyncedTimesheet();
        $this->changeEntry(['description' => 'Remote']);
        $this->edit(['timesheet' => self::UUID, '--sync-remote' => true, '--time' => '4']);
        $this->assertSame('Remote', $this->getTimesheet()->description);

        $this->push(['uuid' => self::UUID, '--force' => true]);
        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertSame(4.0, $this->api->entries[555]['time']);
        $this->assertSame('Remote', $this->api->entries[555]['description']);
    }

    public function testTextOfZebraCannotControlTheOutput(): void
    {
        $this->knownActivities[125] = TestEntityFactory::createActivity(
            EntityKey::zebra(125),
            "<error>Name</error>\e[2J",
            null,
            EntityKey::zebra(9)
        );
        $this->api->setEntry(555, ['occupation_id' => 125]);
        $output = $this->pull(['--date' => self::DAY], ['Confirm each', 'yes']);

        $this->assertSame(Command::SUCCESS, $this->status, $output);
        $this->assertSame(2, substr_count($output, '<error>Name</error>'));
        $this->assertStringNotContainsString("\e", $output);
    }

    public function testPulledEntryIsLinkedToTheTimesheetWhosePushFailed(): void
    {
        $this->storeTimesheet(['frameUuids' => ['aaaaaaa1']]);
        $this->api->setEntry(555);
        $this->pull(['--date' => self::DAY]);

        $this->assertCount(1, $this->timesheets->all());
        $this->assertSame(555, $this->getTimesheet()->zebraId);
        $this->assertSame(['aaaaaaa1'], $this->getTimesheet()->frameUuids);
        $this->push(['--date' => self::DAY, '--force' => true]);
        $this->assertSame([], $this->api->getWrites(), 'The entry must not be created a second time');
    }

    public function testPulledEntryIsNotLinkedToADifferentTimesheet(): void
    {
        $this->storeTimesheet(['time' => 2.0]);
        $this->storeTimesheet(['uuid' => 'abcdef02', 'doNotSync' => true]);
        $this->api->setEntry(555);
        $this->pull(['--date' => self::DAY]);

        $this->assertCount(3, $this->timesheets->all());
        $this->assertNull($this->getTimesheet()->zebraId);
        $this->assertNull($this->getTimesheet('abcdef02')->zebraId);
    }

    public function testChangeOfIndividualEntryCanBePulledAndEdited(): void
    {
        $this->knownActivities[123] = TestEntityFactory::createActivity(
            EntityKey::zebra(123),
            'Development',
            null,
            EntityKey::zebra(9),
            null,
            true
        );
        $this->storeTimesheet(['individualAction' => true, 'roleId' => null]);
        $this->push(['uuid' => self::UUID, '--force' => true]);
        $this->assertSame(Command::SUCCESS, $this->status);

        $this->edit(['timesheet' => self::UUID, '--sync-remote' => true, '--time' => '2']);
        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertSame(2.0, $this->getTimesheet()->time);
        $this->push(['uuid' => self::UUID, '--force' => true]);

        $this->changeEntry(['time' => 3.0]);
        $output = $this->pull(['--date' => self::DAY]);
        $this->assertSame(Command::SUCCESS, $this->status, $output);
        $this->assertSame(3.0, $this->getTimesheet()->time);
        $this->assertTrue($this->getTimesheet()->individualAction);
    }

    public function testPullReportsThatAnEntryIsNotIndividualAnymore(): void
    {
        $this->createSyncedTimesheet(['individual_action' => true, 'role_id' => null]);
        $this->changeEntry(['individual_action' => false]);
        $output = $this->pull(['--date' => self::DAY]);

        $this->assertStringContainsString('abcdef01 was an individual action, but Zebra does not show', $output);
    }

    public function testNothingIsPushedIfTheInputEndsBeforeTheAnswer(): void
    {
        $this->storeTimesheet();

        $output = $this->push(['--date' => self::DAY], []);
        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringContainsString('Nothing was pushed', $output);

        $output = $this->push(['uuid' => self::UUID], []);
        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertStringContainsString('The question got no answer', $output);
        $this->assertSame([], $this->api->getWrites());
    }

    public function testPushWhileTheEditorIsOpenDoesNotLeadToASecondEntry(): void
    {
        $this->storeTimesheet();
        $editor = $this->createStub(ExternalEditor::class);
        $editor->method('edit')->willReturnCallback(function (string $text): string {
            $this->push(['uuid' => self::UUID, '--force' => true]);
            return str_replace('"time": 1', '"time": 2', $text);
        });
        $this->edit(['timesheet' => self::UUID], null, $editor);
        $this->assertSame(Command::SUCCESS, $this->status);
        $this->push(['uuid' => self::UUID, '--force' => true]);

        $this->assertSame(['POST', 'PUT 555'], $this->api->getWrites());
        $this->assertSame(2.0, $this->api->entries[555]['time']);
    }

    private function createConflict(): void
    {
        $this->createSyncedTimesheet();
        $this->changeLocally(['--description' => 'Local']);
        $this->changeEntry(['description' => 'Remote']);
    }
}
