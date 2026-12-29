<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Helper;

use Carbon\Carbon;
use Tcrawf\Zebra\Activity\ActivityRepository;
use Tcrawf\Zebra\Activity\LocalActivityRepository;
use Tcrawf\Zebra\Activity\ZebraActivityRepository;
use Tcrawf\Zebra\Cache\CacheFileStorageFactoryInterface;
use Tcrawf\Zebra\Client\ZebraApiException;
use Tcrawf\Zebra\Frame\FrameFileStorageFactoryInterface;
use Tcrawf\Zebra\Frame\FrameRepository;
use Tcrawf\Zebra\Project\LocalProjectRepository;
use Tcrawf\Zebra\Project\ProjectApiServiceInterface;
use Tcrawf\Zebra\Project\ProjectRepository;
use Tcrawf\Zebra\Project\ZebraProjectRepository;
use Tcrawf\Zebra\User\UserRepositoryInterface;

/**
 * Real project, activity and frame repositories without network and with a temporary home directory.
 * The current time is 10 March 2026, 12:00 in Zurich.
 */
trait RealRepositoriesTrait
{
    use HomeEnvironmentTrait;
    use VfsStreamTrait;

    private InMemoryFileStorage $projectCache;
    private InMemoryFileStorage $frameStorage;
    private InMemoryFileStorage $currentFrameStorage;
    private ZebraProjectRepository $zebraProjects;
    private ProjectRepository $projects;
    private ActivityRepository $activities;
    private FrameRepository $frames;
    private string $originalTimezone;

    /**
     * @param array<array-key, mixed> $cachedProjects
     * @param array<array-key, mixed>|null $apiProjects Null if the API cannot be reached
     */
    private function setUpRepositories(array $cachedProjects, ?array $apiProjects = null): void
    {
        $this->originalTimezone = date_default_timezone_get();
        $this->setTimezone('Europe/Zurich');
        Carbon::setTestNow(Carbon::parse('2026-03-10 12:00', 'Europe/Zurich'));
        $this->setupVfsStream();
        $this->setupHomeEnvironment($this->getTestHomeDir());
        $this->resetLocalProjects();

        $this->projectCache = new InMemoryFileStorage($cachedProjects);
        $cacheFactory = $this->createStub(CacheFileStorageFactoryInterface::class);
        $cacheFactory->method('create')->willReturn($this->projectCache);
        $api = $this->createStub(ProjectApiServiceInterface::class);
        $apiProjects === null
            ? $api->method('fetchAll')->willThrowException(new ZebraApiException('Failed to fetch projects'))
            : $api->method('fetchAll')->willReturn($apiProjects);
        // The repository keeps a static cache per file name
        $this->zebraProjects = new ZebraProjectRepository($api, $cacheFactory, uniqid('projects_', true));

        $localProjects = new LocalProjectRepository();
        $this->projects = new ProjectRepository($localProjects, $this->zebraProjects);
        $localActivities = new LocalActivityRepository($localProjects);
        $this->activities = new ActivityRepository(
            $localActivities,
            new ZebraActivityRepository($this->zebraProjects)
        );

        $this->frameStorage = new InMemoryFileStorage([]);
        $this->currentFrameStorage = new InMemoryFileStorage([]);
        $frameFactory = $this->createStub(FrameFileStorageFactoryInterface::class);
        $frameFactory->method('create')->willReturnCallback(
            fn(string $filename) => $filename === 'frames.json' ? $this->frameStorage : $this->currentFrameStorage
        );
        // The user does not have any of the roles used in the frames
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('getCurrentUserRoleById')->willReturn(null);
        $this->frames = new FrameRepository($frameFactory, $this->activities, $users);
        $localActivities->setFrameRepository($this->frames);
    }

    private function tearDownRepositories(): void
    {
        Carbon::setTestNow();
        $this->resetLocalProjects();
        $this->restoreHomeEnvironment();
        $this->setTimezone($this->originalTimezone);
        putenv('TZ=UTC');
        $_SERVER['TZ'] = 'UTC';
    }

    /**
     * Raw data of a frame. Times without a date are on 10 March 2026.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function rawFrame(
        string $uuid,
        string $start,
        ?string $stop,
        int|string $activityId,
        string $description = '',
        array $changes = []
    ): array {
        return $changes + [
            'uuid' => $uuid,
            'start' => $this->timestamp($start),
            'stop' => $stop === null ? null : $this->timestamp($stop),
            'activity' => ['key' => ['source' => is_int($activityId) ? 'zebra' : 'local', 'id' => $activityId]],
            'isIndividual' => false,
            'roleId' => 5,
            'desc' => $description,
            'updatedAt' => $this->timestamp('12:00'),
        ];
    }

    /**
     * @param array<string, mixed> ...$frames
     */
    private function storeFrames(array ...$frames): void
    {
        $this->frameStorage->write(array_column($frames, null, 'uuid'));
    }

    private function timestamp(string $time): int
    {
        return Carbon::parse(strlen($time) === 5 ? '2026-03-10 ' . $time : $time, 'Europe/Zurich')->getTimestamp();
    }

    private function setTimezone(string $timezone): void
    {
        date_default_timezone_set($timezone);
        putenv('TZ=' . $timezone);
        $_SERVER['TZ'] = $timezone;
    }

    private function resetLocalProjects(): void
    {
        (new \ReflectionProperty(LocalProjectRepository::class, 'projectCache'))->setValue(null, null);
    }
}
