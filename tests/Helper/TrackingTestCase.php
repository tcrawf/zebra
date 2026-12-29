<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Helper;

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Activity\Activity;
use Tcrawf\Zebra\Activity\ActivityRepository;
use Tcrawf\Zebra\Activity\LocalActivityRepository;
use Tcrawf\Zebra\Activity\ZebraActivityRepository;
use Tcrawf\Zebra\Cache\CacheFileStorageFactoryInterface;
use Tcrawf\Zebra\Config\ConfigFileStorageInterface;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\Frame\FrameFactory;
use Tcrawf\Zebra\Frame\FrameFileStorageFactoryInterface;
use Tcrawf\Zebra\Frame\FrameInterface;
use Tcrawf\Zebra\Frame\FrameRepository;
use Tcrawf\Zebra\Project\LocalProjectRepositoryInterface;
use Tcrawf\Zebra\Project\ProjectApiServiceInterface;
use Tcrawf\Zebra\Project\ProjectRepository;
use Tcrawf\Zebra\Project\ZebraProjectRepository;
use Tcrawf\Zebra\Role\Role;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;
use Tcrawf\Zebra\Track\Track;
use Tcrawf\Zebra\User\UserApiServiceInterface;
use Tcrawf\Zebra\User\UserRepository;
use Tcrawf\Zebra\Uuid\Uuid;

/**
 * Tracks time with real repositories that keep their data in memory.
 *
 * It is 2026-03-10 12:00 in Zurich. The user has the roles 10 (Developer, default) and 11 (Manager), and there are
 * the projects "Website" (activities 2001 "Coding", alias code, and 2002 "Meeting", alias meet) and
 * "Intranet" (activity 3001 "Support", alias int).
 */
abstract class TrackingTestCase extends TestCase
{
    protected const string DAY = '2026-03-10';

    protected FrameRepository $frames;
    protected ProjectRepository $projects;
    protected ActivityRepository $activities;
    protected UserRepository $users;
    protected ConfigFileStorageInterface $config;
    protected Track $track;
    protected InMemoryFileStorage $frameStorage;
    protected InMemoryFileStorage $currentFrameStorage;
    private ZebraProjectRepository $zebraProjects;
    private string $originalTimezone;

    protected function setUp(): void
    {
        $this->originalTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Zurich');
        putenv('TZ=Europe/Zurich');
        $_SERVER['TZ'] = 'Europe/Zurich';
        $this->setNow('12:00');

        $cache = [];
        $cacheFactory = $this->createStub(CacheFileStorageFactoryInterface::class);
        $cacheFactory->method('create')->willReturnCallback(
            static function (string $filename) use (&$cache): InMemoryFileStorage {
                return $cache[$filename] ??= new InMemoryFileStorage();
            }
        );

        $this->config = $this->createStub(ConfigFileStorageInterface::class);
        $this->config->method('get')->willReturnCallback(static fn(string $key): int|null => match ($key) {
            'user.id' => 1,
            'user.defaultRole.id' => 10,
            default => null,
        });
        $this->users = new UserRepository(
            $this->createStub(UserApiServiceInterface::class),
            $cacheFactory,
            $this->config
        );
        $this->setRoles([10 => 'Developer', 11 => 'Manager']);

        $localProjects = $this->createStub(LocalProjectRepositoryInterface::class);
        $this->zebraProjects = new ZebraProjectRepository(
            $this->createStub(ProjectApiServiceInterface::class),
            $cacheFactory,
            // The repository caches projects by filename in a static property
            uniqid('projects_', true)
        );
        $this->setInactiveProjects();
        $this->projects = new ProjectRepository($localProjects, $this->zebraProjects);
        $this->activities = new ActivityRepository(
            new LocalActivityRepository($localProjects),
            new ZebraActivityRepository($this->zebraProjects)
        );

        $this->frameStorage = new InMemoryFileStorage();
        $this->currentFrameStorage = new InMemoryFileStorage();
        $frameStorageFactory = $this->createStub(FrameFileStorageFactoryInterface::class);
        $frameStorageFactory->method('create')->willReturnCallback(
            fn(string $filename): InMemoryFileStorage => $filename === 'current_frame.json'
                ? $this->currentFrameStorage
                : $this->frameStorage
        );
        $this->frames = new FrameRepository($frameStorageFactory, $this->activities, $this->users);
        $this->track = new Track(
            $this->frames,
            $this->config,
            $this->projects,
            $this->users,
            new TimezoneFormatter()
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        putenv('TZ=UTC');
        $_SERVER['TZ'] = 'UTC';
        date_default_timezone_set($this->originalTimezone);
    }

    protected function setNow(string $time): void
    {
        Carbon::setTestNow($this->time($time));
    }

    /**
     * @param array<int, string> $roles Names by ID
     */
    protected function setRoles(array $roles): void
    {
        $data = [];
        foreach ($roles as $id => $name) {
            $data[] = ['id' => $id, 'name' => $name];
        }
        $this->users->refreshFromData(1, ['user' => ['id' => 1, 'username' => 'test'], 'roles' => $data]);
    }

    protected function setInactiveProjects(int ...$ids): void
    {
        $this->setProjects([
            $this->projectData(100, 'Website', $ids, [
                ['id' => 2001, 'name' => 'Coding', 'alias' => 'code'],
                ['id' => 2002, 'name' => 'Meeting', 'alias' => 'meet'],
            ]),
            $this->projectData(200, 'Intranet', $ids, [
                ['id' => 3001, 'name' => 'Support', 'alias' => 'int'],
            ]),
        ]);
    }

    /**
     * @param list<array<string, mixed>> $projects
     */
    protected function setProjects(array $projects): void
    {
        $this->zebraProjects->refreshFromData($projects);
    }

    /**
     * Save a completed frame. Times are local times of the day, or have a date.
     */
    protected function addFrame(
        string $start,
        string $stop,
        string $description = '',
        int $activityId = 2001,
        int $roleId = 10
    ): FrameInterface {
        $frame = $this->createFrame($start, $stop, $description, $activityId, $roleId);
        $this->frames->save($frame);

        return $frame;
    }

    protected function startFrame(string $start, string $description = '', int $activityId = 2001): FrameInterface
    {
        $frame = $this->createFrame($start, null, $description, $activityId, 10);
        $this->frames->saveCurrent($frame);

        return $frame;
    }

    protected function time(string $time): Carbon
    {
        return Carbon::parse(strlen($time) <= 8 ? self::DAY . ' ' . $time : $time, 'Europe/Zurich');
    }

    protected function activity(int $id): Activity
    {
        $activity = $this->activities->get(EntityKey::zebra($id));
        $this->assertInstanceOf(Activity::class, $activity);

        return $activity;
    }

    private function createFrame(
        string $start,
        string|null $stop,
        string $description,
        int $activityId,
        int $roleId
    ): FrameInterface {
        return FrameFactory::create(
            $this->time($start),
            $stop === null ? null : $this->time($stop),
            new Activity(EntityKey::zebra($activityId), 'Activity', '', EntityKey::zebra(100)),
            false,
            new Role($roleId),
            $description,
            null,
            Uuid::random()
        );
    }

    /**
     * @param array<int> $inactiveIds
     * @param list<array<string, mixed>> $activities
     * @return array<string, mixed>
     */
    private function projectData(int $id, string $name, array $inactiveIds, array $activities): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'status' => in_array($id, $inactiveIds, true) ? 0 : 1,
            'activities' => $activities,
        ];
    }
}
