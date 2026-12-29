<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Helper;

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Activity\Activity;
use Tcrawf\Zebra\Activity\ActivityInterface;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Command\Autocompletion\TimesheetAutocompletion;
use Tcrawf\Zebra\Command\TimesheetEditCommand;
use Tcrawf\Zebra\Command\TimesheetPullCommand;
use Tcrawf\Zebra\Command\TimesheetPushCommand;
use Tcrawf\Zebra\Editor\ExternalEditor;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\EntityKey\EntityKeyInterface;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Role\Role;
use Tcrawf\Zebra\Timesheet\LocalTimesheetRepository;
use Tcrawf\Zebra\Timesheet\TimesheetFactory;
use Tcrawf\Zebra\Timesheet\TimesheetFileStorageFactoryInterface;
use Tcrawf\Zebra\Timesheet\TimesheetInterface;
use Tcrawf\Zebra\Timesheet\TimesheetSyncService;
use Tcrawf\Zebra\Timesheet\ZebraTimesheetRepository;
use Tcrawf\Zebra\User\UserRepositoryInterface;

/**
 * Runs the timesheet commands with real repositories against a server in memory.
 */
abstract class TimesheetSyncTestCase extends TestCase
{
    protected const string DAY = '2026-03-10';
    protected const string UUID = 'abcdef01';

    protected FakeTimesheetApi $api;
    protected InMemoryFileStorage $storage;
    protected LocalTimesheetRepository $timesheets;
    protected ZebraTimesheetRepository $zebraTimesheets;
    protected ActivityRepositoryInterface $activities;
    protected UserRepositoryInterface $users;
    protected int $status = 0;

    /** @var array<int, Activity> */
    protected array $knownActivities = [];

    /** @var array<int, Role> */
    protected array $roles = [];

    protected function setUp(): void
    {
        Carbon::setTestNow('2026-03-10 15:00:00 Europe/Zurich');

        $this->knownActivities = [
            123 => TestEntityFactory::createActivity(EntityKey::zebra(123), 'Development', null, EntityKey::zebra(9)),
            124 => TestEntityFactory::createActivity(EntityKey::zebra(124), 'Meetings', null, EntityKey::zebra(9)),
        ];
        $this->roles = [1 => new Role(1, null, 'Developer'), 2 => new Role(2, null, 'Designer')];

        $this->activities = $this->createStub(ActivityRepositoryInterface::class);
        $this->activities->method('get')->willReturnCallback(
            fn(EntityKeyInterface $key): ?ActivityInterface => $this->knownActivities[$key->toString()] ?? null
        );
        $this->users = $this->createStub(UserRepositoryInterface::class);
        $this->users->method('getCurrentUserRoles')->willReturnCallback(fn(): array => array_values($this->roles));
        $this->users->method('getCurrentUserRoleById')->willReturnCallback(
            fn(int $id): ?Role => $this->roles[$id] ?? null
        );

        $this->storage = new InMemoryFileStorage();
        $storageFactory = $this->createStub(TimesheetFileStorageFactoryInterface::class);
        $storageFactory->method('create')->willReturn($this->storage);

        $this->api = new FakeTimesheetApi();
        $this->timesheets = new LocalTimesheetRepository($storageFactory, $this->activities, $this->users);
        $this->zebraTimesheets = new ZebraTimesheetRepository($this->api, $this->activities, $this->users);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    /**
     * Store a timesheet as a file with the given values, like an earlier run would have done.
     *
     * @param array<string, mixed> $data
     */
    protected function storeTimesheet(array $data = []): void
    {
        $data += [
            'uuid' => self::UUID,
            'activity' => ['key' => ['source' => 'zebra', 'id' => 123]],
            'description' => 'Text',
            'clientDescription' => null,
            'time' => 1.0,
            'date' => self::DAY,
            'roleId' => 1,
            'individualAction' => false,
            'frameUuids' => [],
            'zebraId' => null,
            'updatedAt' => Carbon::now()->timestamp,
            'doNotSync' => false,
        ];
        $this->storage->write([$data['uuid'] => $data] + $this->storage->read());
    }

    /**
     * Create an entry in Zebra and the timesheet that was synchronised with it.
     *
     * @param array<string, mixed> $entry
     */
    protected function createSyncedTimesheet(array $entry = [], string $uuid = self::UUID, int $zebraId = 555): void
    {
        $this->api->setEntry($zebraId, $entry);
        $remote = $this->zebraTimesheets->getByZebraId($zebraId);
        $this->assertNotNull($remote);
        $data = ['uuid' => $uuid] + TimesheetFactory::fromZebra($remote)->toArray();
        $this->storage->write([$uuid => $data] + $this->storage->read());
        $this->api->requests = [];
    }

    /**
     * Change an entry on the server after the last synchronisation.
     *
     * @param array<string, mixed> $data
     */
    protected function changeEntry(array $data, int $zebraId = 555): void
    {
        $this->api->time = Carbon::parse($this->api->time)->addMinute()->format('Y-m-d H:i:s');
        unset($this->api->entries[$zebraId]['id'], $this->api->entries[$zebraId]['lu_date']);
        $this->api->setEntry($zebraId, $data);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function changeLocally(array $options, string $uuid = self::UUID): void
    {
        $this->edit(['timesheet' => $uuid, '--no-sync-remote' => true] + $options);
        $this->assertSame(Command::SUCCESS, $this->status);
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>|null $answers Null for a run that is not interactive
     */
    protected function edit(
        array $input,
        ?array $answers = null,
        ExternalEditor $editor = new ExternalEditor()
    ): string {
        return $this->execute(new TimesheetEditCommand(
            $this->timesheets,
            $this->zebraTimesheets,
            $this->activities,
            $this->users,
            $this->createStub(TimesheetAutocompletion::class),
            $this->createStub(ProjectRepositoryInterface::class),
            $editor
        ), $input, $answers);
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>|null $answers Null for a run that is not interactive
     */
    protected function push(array $input = [], ?array $answers = null): string
    {
        return $this->execute(new TimesheetPushCommand(
            $this->timesheets,
            $this->zebraTimesheets,
            new TimesheetSyncService($this->timesheets, $this->zebraTimesheets),
            $this->createStub(TimesheetAutocompletion::class)
        ), $input, $answers);
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>|null $answers Null for a run that is not interactive
     */
    protected function pull(array $input = [], ?array $answers = null): string
    {
        return $this->execute(new TimesheetPullCommand(
            $this->timesheets,
            $this->zebraTimesheets,
            new TimesheetSyncService($this->timesheets, $this->zebraTimesheets),
            $this->createStub(TimesheetAutocompletion::class)
        ), $input, $answers);
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>|null $answers Null for a run that is not interactive
     */
    protected function execute(Command $command, array $input, ?array $answers = null): string
    {
        $tester = new CommandTester($command);
        $tester->setInputs($answers ?? []);
        $this->status = $tester->execute($input, ['interactive' => $answers !== null]);

        // Remove the line breaks of long messages
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    protected function getTimesheet(string $uuid = self::UUID): TimesheetInterface
    {
        return $this->timesheets->get($uuid) ?? throw new \LogicException("Timesheet {$uuid} is missing");
    }
}
