<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Activity\Activity;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Command\AggregateCommand;
use Tcrawf\Zebra\Command\Autocompletion\ProjectAutocompletion;
use Tcrawf\Zebra\Command\TimesheetFromFramesCommand;
use Tcrawf\Zebra\Command\TimesheetListCommand;
use Tcrawf\Zebra\Frame\Frame;
use Tcrawf\Zebra\Frame\FrameFileStorageFactoryInterface;
use Tcrawf\Zebra\Frame\FrameRepository;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Report\ReportService;
use Tcrawf\Zebra\Tests\Helper\InMemoryFileStorage;
use Tcrawf\Zebra\Tests\Helper\TestEntityFactory;
use Tcrawf\Zebra\Timesheet\LocalTimesheetRepository;
use Tcrawf\Zebra\Timesheet\TimesheetFactory;
use Tcrawf\Zebra\Timesheet\TimesheetFileStorageFactoryInterface;
use Tcrawf\Zebra\Timesheet\TimesheetInterface;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;
use Tcrawf\Zebra\User\UserRepositoryInterface;
use Tcrawf\Zebra\Uuid\Uuid;

/**
 * Checks the way from frames to billed hours with real repositories and a real report service.
 */
class FrameBillingTest extends TestCase
{
    private const string DAY = '2026-03-10';

    private FrameRepository $frames;
    private LocalTimesheetRepository $timesheets;
    private ReportService $reportService;
    private ProjectRepositoryInterface $projects;
    private Activity $activity;
    private string $originalTimezone;

    protected function setUp(): void
    {
        $this->originalTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Zurich');
        putenv('TZ=Europe/Zurich');
        $_SERVER['TZ'] = 'Europe/Zurich';
        Carbon::setTestNow(Carbon::parse('2026-03-12 12:00', 'Europe/Zurich'));

        $this->activity = TestEntityFactory::createActivity();
        $project = TestEntityFactory::createProject($this->activity->projectEntityKey, 'Project');

        $activities = $this->createStub(ActivityRepositoryInterface::class);
        $activities->method('get')->willReturn($this->activity);
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('getCurrentUserRoleById')->willReturn(TestEntityFactory::createRole());
        $this->projects = $this->createStub(ProjectRepositoryInterface::class);
        $this->projects->method('get')->willReturn($project);

        $storages = [];
        $getStorage = static function (string $filename) use (&$storages): InMemoryFileStorage {
            return $storages[$filename] ??= new InMemoryFileStorage();
        };
        $frameStorage = $this->createStub(FrameFileStorageFactoryInterface::class);
        $frameStorage->method('create')->willReturnCallback($getStorage);
        $timesheetStorage = $this->createStub(TimesheetFileStorageFactoryInterface::class);
        $timesheetStorage->method('create')->willReturnCallback($getStorage);

        $this->frames = new FrameRepository($frameStorage, $activities, $users);
        $this->timesheets = new LocalTimesheetRepository($timesheetStorage, $activities, $users);
        $this->reportService = new ReportService($this->projects, new TimezoneFormatter());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        putenv('TZ=UTC');
        $_SERVER['TZ'] = 'UTC';
        date_default_timezone_set($this->originalTimezone);
    }

    public function testAddedFrameIncreasesTheTime(): void
    {
        $this->addFrame('09:00', '10:00', 'AB-1 first');
        $this->createTimesheets();
        $this->addFrame('13:00', '15:00', 'AB-1 second');
        $this->createTimesheets();

        $timesheet = $this->getOnlyTimesheet();
        $this->assertSame(3.0, $timesheet->time);
        $this->assertSame('AB-1 first AB-1 second', $timesheet->description);
        $this->assertCount(2, $timesheet->frameUuids);
    }

    public function testAddedFrameMakesSyncedTimesheetNewerThanZebra(): void
    {
        $this->addFrame('09:00', '10:00', 'AB-1 first');
        $this->createTimesheets();
        $this->changeTimesheet(1.0, 555);

        $this->addFrame('13:00', '15:00', 'AB-1 second');
        Carbon::setTestNow(Carbon::now()->addHour());
        $this->createTimesheets();

        $timesheet = $this->getOnlyTimesheet();
        $this->assertSame(555, $timesheet->zebraId);
        $this->assertSame(Carbon::now()->timestamp, $timesheet->updatedAt->timestamp);
    }

    public function testManuallyChangedTimeIsKeptWithWarning(): void
    {
        $this->addFrame('09:00', '10:00', 'AB-1 first');
        $this->createTimesheets();
        $this->changeTimesheet(1.5);
        $this->addFrame('13:00', '15:00', 'AB-1 second');
        $output = $this->createTimesheets();

        $timesheet = $this->getOnlyTimesheet();
        $this->assertSame(1.5, $timesheet->time);
        $this->assertCount(2, $timesheet->frameUuids);
        $this->assertStringContainsString("timesheet:edit {$timesheet->uuid} --time 3.00", $output);
    }

    public function testExtendedFrameIsReported(): void
    {
        $frame = $this->addFrame('09:00', '10:00', 'AB-1 first');
        $this->createTimesheets();
        $this->frames->update($this->createFrame('09:00', '12:00', 'AB-1 first', $frame->uuid));
        $output = $this->createTimesheets();

        $this->assertSame(1.0, $this->getOnlyTimesheet()->time);
        $this->assertStringContainsString('add up to 3.00 hours', $output);
    }

    public function testRemovedFramePreventsSilentUnderbilling(): void
    {
        $removed = $this->addFrame('09:00', '10:00', 'AB-1 first');
        $this->addFrame('10:00', '11:00', 'AB-1 second');
        $this->createTimesheets();
        $this->frames->remove($removed->uuid);
        $this->addFrame('13:00', '15:00', 'AB-1 third');
        $output = $this->createTimesheets();

        $this->assertSame(2.0, $this->getOnlyTimesheet()->time);
        $this->assertStringContainsString('was not changed (2.00 hours)', $output);
    }

    public function testRepeatedRunChangesNothing(): void
    {
        $this->addFrame('09:00', '10:00', 'AB-1 first');
        $this->createTimesheets();
        $before = $this->getOnlyTimesheet()->toArray();
        $output = $this->createTimesheets();

        $this->assertSame($before, $this->getOnlyTimesheet()->toArray());
        $this->assertStringNotContainsString('WARNING', $output);
    }

    public function testFrameOfAnotherTimesheetIsNotBilledTwice(): void
    {
        $this->addFrame('09:00', '10:00', 'AB-1 first');
        $this->createTimesheets();
        $second = $this->addFrame('13:00', '15:00', 'AB-1 second');
        $this->timesheets->save(TimesheetFactory::create(
            $this->activity,
            'Separate',
            null,
            2.0,
            Carbon::parse(self::DAY, 'Europe/Zurich'),
            TestEntityFactory::createRole(),
            false,
            [$second->uuid]
        ));
        $this->createTimesheets();

        $total = array_sum(array_map(static fn($timesheet) => $timesheet->time, $this->timesheets->all()));
        $this->assertSame(3.0, $total);
    }

    public function testFrameOverMidnightIsSplitBetweenTheDays(): void
    {
        $this->addFrame('22:00', '2026-03-11 01:00', 'AB-1 late');

        $this->createTimesheets(self::DAY);
        $this->createTimesheets('2026-03-11');

        $hours = [];
        foreach ($this->timesheets->all() as $timesheet) {
            $hours[$timesheet->date->format('Y-m-d')] = $timesheet->time;
        }
        ksort($hours);
        $this->assertSame([self::DAY => 2.0, '2026-03-11' => 1.0], $hours);

        $list = $this->execute(new TimesheetListCommand($this->timesheets, $this->frames), [
            '--date' => '2026-03-11',
        ]);
        $this->assertStringContainsString('| 1.00       | 1.00', $list);
    }

    public function testFrameThatEndsAtMidnightIsNotBilledOnTheNextDay(): void
    {
        $this->addFrame('22:00', '2026-03-11 00:00', 'AB-1 late');
        $this->createTimesheets('2026-03-11');

        $this->assertSame([], $this->timesheets->all());
    }

    public function testAggregateSplitsFrameOverMidnight(): void
    {
        $this->addFrame('22:00', '2026-03-11 01:00', 'AB-1 late');

        $output = $this->execute($this->createAggregateCommand(), [
            '--from' => self::DAY,
            '--to' => '2026-03-11',
            '--no-pager' => true,
        ]);

        $this->assertMatchesRegularExpression('/10 March 2026 \(2h/', $output);
        $this->assertMatchesRegularExpression('/11 March 2026 \(1h/', $output);
        $this->assertStringNotContainsString('3h', $output);
    }

    public function testAggregateStartsWithTheRequestedTime(): void
    {
        $this->addFrame('08:00', '10:00', 'AB-1 morning');

        $output = $this->execute($this->createAggregateCommand(), [
            '--from' => self::DAY . ' 09:00',
            '--to' => self::DAY,
            '--no-pager' => true,
        ]);

        $this->assertMatchesRegularExpression('/10 March 2026 \(1h/', $output);
    }

    private function createAggregateCommand(): AggregateCommand
    {
        return new AggregateCommand(
            $this->frames,
            $this->reportService,
            new TimezoneFormatter(),
            $this->projects,
            $this->createStub(ProjectAutocompletion::class)
        );
    }

    private function createTimesheets(string $date = self::DAY): string
    {
        return $this->execute(
            new TimesheetFromFramesCommand($this->frames, $this->reportService, $this->timesheets),
            ['--date' => $date]
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function execute(Command $command, array $input): string
    {
        $tester = new CommandTester($command);
        $status = $tester->execute($input);
        $this->assertSame(Command::SUCCESS, $status, $tester->getDisplay());

        return (string) preg_replace('/ *\n */', ' ', $tester->getDisplay());
    }

    private function addFrame(string $start, string $stop, string $description): Frame
    {
        $frame = $this->createFrame($start, $stop, $description);
        $this->frames->save($frame);

        return $frame;
    }

    private function createFrame(string $start, string $stop, string $description, string|null $uuid = null): Frame
    {
        $parse = static fn(string $time): Carbon => Carbon::parse(
            strlen($time) === 5 ? self::DAY . ' ' . $time : $time,
            'Europe/Zurich'
        )->utc();

        return TestEntityFactory::createFrame(
            $uuid === null ? null : Uuid::fromHex($uuid),
            $parse($start),
            $parse($stop),
            $this->activity,
            false,
            null,
            $description
        );
    }

    private function changeTimesheet(float $time, int|null $zebraId = null): void
    {
        $data = $this->getOnlyTimesheet()->toArray();
        $timesheet = $this->getOnlyTimesheet();
        $this->timesheets->update(TimesheetFactory::create(
            $this->activity,
            $timesheet->description,
            null,
            $time,
            $timesheet->date,
            $timesheet->role,
            false,
            $timesheet->frameUuids,
            $zebraId,
            $timesheet->updatedAt,
            Uuid::fromHex($data['uuid'])
        ));
    }

    private function getOnlyTimesheet(): TimesheetInterface
    {
        $timesheets = array_values($this->timesheets->all());
        $this->assertCount(1, $timesheets);

        return $timesheets[0];
    }
}
