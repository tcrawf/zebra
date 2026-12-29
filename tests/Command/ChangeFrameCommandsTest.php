<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Command\Autocompletion\FrameAutocompletion;
use Tcrawf\Zebra\Command\EditCommand;
use Tcrawf\Zebra\Command\RemoveCommand;
use Tcrawf\Zebra\Editor\ExternalEditor;
use Tcrawf\Zebra\Frame\FrameInterface;
use Tcrawf\Zebra\Role\Role;
use Tcrawf\Zebra\Tests\Helper\InMemoryFileStorage;
use Tcrawf\Zebra\Tests\Helper\TrackingTestCase;
use Tcrawf\Zebra\Timesheet\LocalTimesheetRepository;
use Tcrawf\Zebra\Timesheet\TimesheetFactory;
use Tcrawf\Zebra\Timesheet\TimesheetFileStorageFactoryInterface;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;

/**
 * Runs edit and remove with real repositories.
 */
class ChangeFrameCommandsTest extends TrackingTestCase
{
    private LocalTimesheetRepository $timesheets;
    private string $display = '';
    /** @var list<string> The texts that were shown in the editor */
    private array $shownTexts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $storageFactory = $this->createStub(TimesheetFileStorageFactoryInterface::class);
        $storageFactory->method('create')->willReturn(new InMemoryFileStorage());
        $this->timesheets = new LocalTimesheetRepository($storageFactory, $this->activities, $this->users);
    }

    public function testRunningFrameCanBeEditedByUuid(): void
    {
        $running = $this->startFrame('09:00');

        $this->assertSame(0, $this->edit(['frame' => $running->uuid, '--description' => 'new']));
        $this->assertSame('new', $this->track->getCurrent()?->description);
    }

    public function testRunningFrameCanBeRemovedByUuid(): void
    {
        $completed = $this->addFrame('07:00', '08:00');
        $running = $this->startFrame('09:00');

        $this->assertSame(0, $this->remove(['frame' => $running->uuid, '--force' => true]));
        $this->assertFalse($this->track->isStarted());
        $this->assertNotNull($this->frames->get($completed->uuid));
    }

    public function testFormerRoleSurvivesUnrelatedEdits(): void
    {
        $frame = $this->addFrame('09:00', '10:00', roleId: 11);
        $this->setRoles([10 => 'Developer']);

        $this->assertSame(0, $this->edit(['--description' => 'by flag']));
        $this->assertSame(11, $this->load($frame)->roleId);

        $this->assertSame(0, $this->editJson(static fn(array $data): array => ['description' => 'json'] + $data));
        $this->assertSame(11, $this->load($frame)->roleId);
        $this->assertSame('json', $this->load($frame)->description);

        $this->assertSame(0, $this->edit(['--role' => '10']));
        $this->assertSame(10, $this->load($frame)->roleId);

        $this->assertSame(0, $this->edit(['--individual' => true]));
        $this->assertNull($this->load($frame)->roleId);
    }

    public function testDeletedActivitySurvivesUnrelatedEditorChange(): void
    {
        $frame = $this->addFrame('09:00', '10:00', activityId: 9999);

        $this->assertSame(0, $this->editJson(static fn(array $data): array => ['description' => 'json'] + $data));
        $this->assertSame('9999', $this->load($frame)->activityKey->toString());
        $this->assertSame('json', $this->load($frame)->description);
    }

    public function testChangedTimeMustNotOverlap(): void
    {
        $other = $this->addFrame('10:00', '11:00');
        $frame = $this->addFrame('09:00', '10:00');

        $this->assertSame(1, $this->edit(['frame' => $frame->uuid, '--stop' => '2026-03-10 10:30']));
        $this->assertStringContainsString($other->uuid, $this->display);
        $this->assertStringContainsString('--force', $this->display);

        $this->assertSame(0, $this->edit([
            'frame' => $frame->uuid,
            '--stop' => '2026-03-10 10:30',
            '--force' => true,
        ]));
        $this->assertSame($this->time('10:30')->getTimestamp(), $this->load($frame)->getStopTimestamp());

        // The times do not change, so the existing overlap does not matter
        $this->assertSame(0, $this->edit(['frame' => $frame->uuid, '--description' => 'new']));
    }

    public function testOverlapInEditorIsAsked(): void
    {
        $this->addFrame('09:00', '10:00');
        $frame = $this->addFrame('10:00', '11:00');
        $change = static fn(array $data): array => ['start' => '2026-03-10 09:30:00'] + $data;

        $this->assertSame(1, $this->editJson($change));
        $this->assertStringContainsString('--force', $this->display);

        // Declined: the editor opens again with the edited text
        $this->assertSame(0, $this->editJson($change, ['no'], [null]));
        $this->assertStringContainsString('09:30:00', $this->shownTexts[1]);
        $this->assertSame($this->time('10:00')->getTimestamp(), $this->load($frame)->getStartTimestamp());

        $this->assertSame(0, $this->editJson($change, ['yes']));
        $this->assertSame($this->time('09:30')->getTimestamp(), $this->load($frame)->getStartTimestamp());
    }

    public function testEditorFailsWhenTheInputEndsBeforeTheAnswer(): void
    {
        $this->addFrame('09:00', '10:00');
        $frame = $this->addFrame('10:00', '11:00');

        $this->assertSame(1, $this->editJson(
            static fn(array $data): array => ['start' => '2026-03-10 09:30:00'] + $data,
            []
        ));
        $this->assertStringContainsString('--force', $this->display);

        $this->assertSame(1, $this->editJson(static fn(array $data): array => ['role_id' => '10'] + $data, []));
        $this->assertCount(1, $this->shownTexts);
        $this->assertSame($frame->toArray(), $this->load($frame)->toArray());
    }

    public function testFrameThatWasStoppedWhileEditingDoesNotRunAgain(): void
    {
        $frame = $this->startFrame('09:00', 'before');

        $status = $this->editJson(function (array $data): array {
            $this->track->stop();

            return ['description' => 'after'] + $data;
        }, frame: $frame);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('stopped or cancelled in the meantime', $this->display);
        $this->assertFalse($this->track->isStarted());
        $this->assertSame('before', $this->load($frame)->description);
    }

    public function testStoppingInTheEditorDoesNotLoseAnotherRunningFrame(): void
    {
        $frame = $this->startFrame('09:00');
        $next = null;

        $status = $this->editJson(function (array $data) use (&$next): array {
            $this->track->cancel();
            $next = $this->startFrame('11:00');

            return ['stop' => '2026-03-10 10:00:00'] + $data;
        }, frame: $frame);

        $this->assertSame(1, $status);
        $this->assertSame($next?->uuid, $this->track->getCurrent()?->uuid);
        $this->assertSame([], $this->frames->all());
    }

    public function testFrameWithoutDurationIsRefused(): void
    {
        $this->addFrame('09:00', '10:00');

        $this->assertSame(1, $this->edit(['--stop' => '2026-03-10 09:00']));
        $this->assertStringContainsString('Stop time must be after start time', $this->display);
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('wrongTypeProvider')]
    public function testWrongTypeReopensTheEditorWithTheEditedText(array $change, string $message): void
    {
        $frame = $this->addFrame('09:00', '10:00', 'before');

        $status = $this->editJson(
            static fn(array $data): array => $change + $data,
            ['yes'],
            [static fn(array $data): array => ['role_id' => 10, 'isIndividual' => false, 'description' => 'after',
                'start' => '2026-03-10 09:00:00'] + $data]
        );

        $this->assertSame(0, $status, $this->display);
        $this->assertStringContainsString($message, $this->display);
        $this->assertSame($change, array_intersect_key((array) json_decode($this->shownTexts[1], true), $change));
        $this->assertSame('after', $this->load($frame)->description);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function wrongTypeProvider(): array
    {
        return [
            'role as text' => [['role_id' => '10'], '"role_id" must be a number'],
            'time as number' => [['start' => 5], '"start" must be text'],
            'text as list' => [['description' => ['x']], '"description" must be text'],
            'flag as text' => [['isIndividual' => 'false'], '"isIndividual" must be true or false'],
        ];
    }

    public function testInvalidEditFailsWithoutInteraction(): void
    {
        $this->addFrame('09:00', '10:00');

        $this->assertSame(1, $this->editJson(static fn(array $data): array => ['role_id' => '10'] + $data));
        $this->assertCount(1, $this->shownTexts);
    }

    public function testUnchangedTimeInRepeatedHourIsKept(): void
    {
        $this->setNow('2026-10-26 12:00');
        // 02:10 - 02:50 summer time, which happens again one hour later in winter time
        $frame = $this->addFrame('2026-10-25T00:10:00Z', '2026-10-25T00:50:00Z');

        $this->assertSame(0, $this->editJson(static fn(array $data): array => ['description' => 'new'] + $data));

        $this->assertSame('new', $this->load($frame)->description);
        $this->assertSame($frame->getStartTimestamp(), $this->load($frame)->getStartTimestamp());
        $this->assertSame($frame->getStopTimestamp(), $this->load($frame)->getStopTimestamp());
    }

    public function testChangesOfBilledFrameAreReported(): void
    {
        $frame = $this->addFrame('09:00', '10:00');
        $timesheet = TimesheetFactory::create(
            $this->activity(2001),
            'Work',
            null,
            1.0,
            $this->time('00:00'),
            new Role(10),
            false,
            [$frame->uuid]
        );
        $this->timesheets->save($timesheet);

        $this->assertSame(0, $this->edit(['--stop' => '2026-03-10 11:00']));
        $this->assertStringContainsString("the timesheet {$timesheet->uuid} (2026-03-10, 1.00 hours)", $this->display);
        $this->assertStringContainsString('zebra timesheet:from-frames --date 2026-03-10', $this->display);
        $this->assertStringContainsString("zebra timesheet:edit {$timesheet->uuid}", $this->display);

        $this->assertSame(0, $this->remove(['frame' => '-1', '--force' => true]));
        $this->assertStringContainsString("the timesheet {$timesheet->uuid}", $this->display);
        $this->assertSame([], $this->frames->all());
    }

    public function testRemoveAsksWithLocalTime(): void
    {
        $this->addFrame('09:00', '10:00');

        $this->assertSame(0, $this->remove(['frame' => '-1'], ['no']));
        $this->assertStringContainsString('Start: 2026-03-10 09:00:00', $this->display);
        $this->assertStringNotContainsString('timesheet', $this->display);
        $this->assertCount(1, $this->frames->all());
    }

    public function testRemoveWithoutInteractionNeedsForce(): void
    {
        $this->addFrame('09:00', '10:00');

        $this->assertSame(1, $this->remove(['frame' => '-1']));
        $this->assertStringContainsString('--force', $this->display);
        $this->assertCount(1, $this->frames->all());
    }

    public function testRemoveFailsWhenTheInputEndsBeforeTheAnswer(): void
    {
        $this->addFrame('09:00', '10:00');

        $this->assertSame(1, $this->remove(['frame' => '-1'], []));
        $this->assertStringContainsString('--force', $this->display);
        $this->assertCount(1, $this->frames->all());
    }

    private function load(FrameInterface $frame): FrameInterface
    {
        $loaded = $this->frames->get($frame->uuid);
        $this->assertNotNull($loaded);

        return $loaded;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>|null $answers Null if the input is not interactive
     */
    private function remove(array $input, array|null $answers = null): int
    {
        return $this->execute(new RemoveCommand(
            $this->frames,
            $this->createStub(FrameAutocompletion::class),
            $this->timesheets
        ), $input, $answers);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function edit(array $input): int
    {
        return $this->execute($this->createEditCommand(new ExternalEditor()), $input, null);
    }

    /**
     * Edit a frame in the editor, by default the last one.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     * @param list<string>|null $answers Null if the input is not interactive
     * @param list<callable|null> $nextChanges Changes when the editor opens again, null to change nothing
     */
    private function editJson(
        callable $change,
        array|null $answers = null,
        array $nextChanges = [],
        FrameInterface|null $frame = null
    ): int {
        $this->shownTexts = [];
        $changes = [$change, ...$nextChanges];
        $editor = $this->createStub(ExternalEditor::class);
        $editor->method('edit')->willReturnCallback(function (string $text) use (&$changes): string {
            $this->shownTexts[] = $text;
            $change = array_shift($changes);

            return $change === null ? $text : (string) json_encode($change((array) json_decode($text, true)));
        });

        return $this->execute($this->createEditCommand($editor), ['frame' => $frame->uuid ?? '-1'], $answers);
    }

    private function createEditCommand(ExternalEditor $editor): EditCommand
    {
        return new EditCommand(
            $this->frames,
            new TimezoneFormatter(),
            $this->activities,
            $this->users,
            $this->createStub(FrameAutocompletion::class),
            $this->projects,
            $this->timesheets,
            $editor
        );
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>|null $answers
     */
    private function execute(Command $command, array $input, array|null $answers): int
    {
        $tester = new CommandTester($command);
        if ($answers !== null) {
            $tester->setInputs($answers);
        }
        $status = $tester->execute($input, ['interactive' => $answers !== null]);
        $this->display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());

        return $status;
    }
}
