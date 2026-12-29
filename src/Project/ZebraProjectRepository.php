<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Project;

use InvalidArgumentException;
use Tcrawf\Zebra\Activity\Activity;
use Tcrawf\Zebra\Activity\ActivityInterface;
use Tcrawf\Zebra\Cache\CacheFileStorageFactoryInterface;
use Tcrawf\Zebra\Client\ZebraApiException;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\EntityKey\EntityKeyInterface;
use Tcrawf\Zebra\EntityKey\EntitySource;
use TypeError;

/**
 * Repository for storing and retrieving Zebra projects.
 * Uses JSON file storage and fetches from API when needed.
 */
class ZebraProjectRepository implements ZebraProjectRepositoryInterface
{
    private const string DEFAULT_CACHE_FILENAME = 'projects.json';
    private readonly string $cacheFilename;

    /** @var array<string, array<int, ProjectInterface>> Static cache of projects indexed by cache filename, then by project ID */
    private static array $projectCacheByFilename = [];

    /**
     * @param ProjectApiServiceInterface $apiService
     * @param CacheFileStorageFactoryInterface $cacheStorageFactory
     * @param string $cacheFilename The cache filename (defaults to 'projects.json')
     */
    public function __construct(
        private readonly ProjectApiServiceInterface $apiService,
        private readonly CacheFileStorageFactoryInterface $cacheStorageFactory,
        string $cacheFilename = self::DEFAULT_CACHE_FILENAME
    ) {
        $this->cacheFilename = $cacheFilename;
    }

    /**
     * Get all Zebra projects filtered by status.
     * Returns cached data if available, otherwise fetches from API and caches the result.
     * The API service always fetches all projects regardless of status, and the cache stores all.
     * Filtering is applied based on the provided statuses.
     *
     * @param array<ProjectStatus> $statuses Optional array of project statuses to filter by.
     *                                        If empty array is provided, returns all projects (no filtering).
     *                                        If not provided, defaults to [ProjectStatus::Active].
     * @return array<ProjectInterface>
     */
    public function all(array $statuses = [ProjectStatus::Active]): array
    {
        // Load from cache (populates static cache if needed)
        $projects = $this->loadFromCache();
        if (empty($projects)) {
            // Fetch all projects (API always fetches all, regardless of status)
            $projects = $this->store($this->apiService->fetchAll());
        }

        // If empty array provided, return all projects (no filtering)
        if (empty($statuses)) {
            return $projects;
        }

        // Filter projects by status
        $statusValues = array_map(static fn(ProjectStatus $status) => $status->value, $statuses);
        return array_values(array_filter(
            $projects,
            static fn(ProjectInterface $project) => in_array($project->status, $statusValues, true)
        ));
    }

    /**
     * Get a Zebra project by its entity key.
     * Uses static cache populated by loadFromCache().
     *
     * @param EntityKeyInterface $entityKey
     * @return ProjectInterface|null
     */
    public function get(EntityKeyInterface $entityKey): ?ProjectInterface
    {
        if ($entityKey->source !== EntitySource::Zebra) {
            return null;
        }

        if (!is_int($entityKey->id)) {
            return null;
        }

        // Load from cache if not already loaded (populates static cache)
        if (!$this->hasStaticCache()) {
            $this->loadFromCache();
        }

        return $this->getFromStaticCache($entityKey->id);
    }

    /**
     * Get all Zebra projects with a name like the provided one.
     * Prioritizes "starts with" matches, falls back to "contains" if no "starts with" matches exist.
     *
     * @param string $name
     * @return array<ProjectInterface>
     */
    public function getByNameLike(string $name): array
    {
        $projects = $this->all();
        $nameLower = mb_strtolower($name);
        $startsWithMatches = [];
        $containsMatches = [];

        foreach ($projects as $project) {
            $projectNameLower = trim(mb_strtolower($project->name));

            // Prioritize "starts with" matches
            if (str_starts_with($projectNameLower, $nameLower)) {
                $startsWithMatches[] = $project;
            } elseif (str_contains($projectNameLower, $nameLower)) {
                // Fallback to "contains" matches only if not already in starts with
                $containsMatches[] = $project;
            }
        }

        // If we have "starts with" matches, return those (sorted by name)
        if (!empty($startsWithMatches)) {
            usort($startsWithMatches, static fn($a, $b) => strcasecmp($a->name, $b->name));
            return $startsWithMatches;
        }

        // Otherwise, return "contains" matches (sorted by name)
        usort($containsMatches, static fn($a, $b) => strcasecmp($a->name, $b->name));
        return $containsMatches;
    }

    /**
     * Get a Zebra project by activity entity key.
     * Includes inactive projects, because time was tracked on them before they were closed.
     *
     * @param EntityKeyInterface $activityEntityKey The activity's entity key
     * @return ProjectInterface|null
     */
    public function getByActivityId(EntityKeyInterface $activityEntityKey): ?ProjectInterface
    {
        if ($activityEntityKey->source !== EntitySource::Zebra) {
            return null;
        }

        if (!is_int($activityEntityKey->id)) {
            return null;
        }

        $projects = $this->all([]);
        return array_find(
            $projects,
            static fn($project) => array_any(
                $project->activities,
                static fn($activity) => $activity->entityKey->source === EntitySource::Zebra
                    && $activity->entityKey->id === $activityEntityKey->id
            )
        );
    }

    /**
     * Get a Zebra project by activity alias.
     *
     * @param string $alias
     * @return ProjectInterface|null
     */
    public function getByActivityAlias(string $alias): ?ProjectInterface
    {
        $projects = $this->all();
        return array_find(
            $projects,
            static fn($project) => array_any(
                $project->activities,
                static fn($activity) => $activity->alias === $alias
                    && $activity->entityKey->source === EntitySource::Zebra
            )
        );
    }

    /**
     * Update project data from the API.
     * Always fetches all projects regardless of status.
     * Updates the static cache with the new data.
     */
    public function updateFromApi(): void
    {
        $this->store($this->apiService->fetchAll());
    }

    /**
     * Refresh project data from pre-fetched data.
     * Writes the provided data to cache and updates static cache without fetching from API.
     *
     * @param array<int, array<string, mixed>> $data
     * @throws ZebraApiException If the data is not usable. The cache is left unchanged.
     */
    public function refreshFromData(array $data): void
    {
        $this->store($data);
    }

    /**
     * Get all activity aliases from all Zebra projects.
     *
     * @return array<string> Array of all activity aliases (excluding null values)
     */
    public function getAllAliases(): array
    {
        $projects = $this->all();
        $aliases = [];

        foreach ($projects as $project) {
            foreach ($project->activities as $activity) {
                if ($activity->alias !== null && $activity->entityKey->source === EntitySource::Zebra) {
                    $aliases[] = $activity->alias;
                }
            }
        }

        return $aliases;
    }

    /**
     * Load projects from cached JSON file and populate static cache.
     *
     * @return array<ProjectInterface>
     */
    private function loadFromCache(): array
    {
        // If static cache is already populated for this filename, return it
        if ($this->hasStaticCache()) {
            return array_values($this->getStaticCache());
        }

        // Read from file storage
        $cacheStorage = $this->cacheStorageFactory->create($this->cacheFilename);
        $data = $cacheStorage->read();

        // If file storage is empty, set static cache to empty array and return
        if (empty($data)) {
            $this->setStaticCache([]);
            return [];
        }

        try {
            $projects = $this->createProjectsFromData($data);
        } catch (ZebraApiException $e) {
            // A damaged cache can simply be fetched again
            $this->setStaticCache([]);
            return [];
        }

        $this->populateStaticCache($projects);

        return $projects;
    }

    /**
     * Replace the cached projects with data from the API.
     * Everything is checked before the cache file is written, so that unusable data never replaces usable data.
     *
     * @param array<int, array<string, mixed>> $data
     * @return array<ProjectInterface>
     * @throws ZebraApiException If the data is not usable
     */
    private function store(array $data): array
    {
        $projects = $this->createProjectsFromData($data);

        $cacheStorage = $this->cacheStorageFactory->create($this->cacheFilename);
        if ($data === [] && $cacheStorage->read() !== []) {
            throw new ZebraApiException('Zebra returned no projects at all. The saved projects were kept.');
        }

        $cacheStorage->write($data);
        $this->populateStaticCache($projects);

        return $projects;
    }

    /**
     * @param array<ProjectInterface> $projects
     */
    private function populateStaticCache(array $projects): void
    {
        $cacheById = [];
        foreach ($projects as $project) {
            if (is_int($project->entityKey->id)) {
                $cacheById[$project->entityKey->id] = $project;
            }
        }
        $this->setStaticCache($cacheById);
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<ProjectInterface>
     * @throws ZebraApiException If an entry is not a valid project
     */
    private function createProjectsFromData(array $data): array
    {
        $projects = [];
        foreach ($data as $key => $projectData) {
            try {
                $projects[$key] = $this->createProjectFromArray($projectData);
            } catch (InvalidArgumentException | TypeError $e) {
                throw new ZebraApiException(
                    sprintf('The data of project %s from Zebra is not usable: %s', $key, $e->getMessage()),
                    0,
                    $e
                );
            }
        }

        return $projects;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string> $keys
     */
    private function requireKeys(array $data, array $keys): void
    {
        foreach ($keys as $key) {
            if (!isset($data[$key])) {
                throw new InvalidArgumentException(sprintf('"%s" is missing', $key));
            }
        }
    }

    /**
     * Create a Project entity from array data.
     *
     * @param array<string, mixed> $data
     * @return ProjectInterface
     */
    private function createProjectFromArray(array $data): ProjectInterface
    {
        $this->requireKeys($data, ['id', 'name', 'status']);

        // Create EntityKey with Zebra source for project
        $projectEntityKey = EntityKey::zebra($data['id']);

        $activities = [];
        if (isset($data['activities']) && is_array($data['activities'])) {
            foreach ($data['activities'] as $activityData) {
                $activities[] = $this->createActivityFromArray($activityData, $projectEntityKey);
            }
        }
        return new Project(
            $projectEntityKey,
            $data['name'],
            $data['description'] ?? '',
            $data['status'],
            $activities
        );
    }

    /**
     * Create an Activity entity from array data.
     *
     * @param array<string, mixed> $activityData
     * @param EntityKey $projectEntityKey
     * @return ActivityInterface
     */
    private function createActivityFromArray(array $activityData, EntityKey $projectEntityKey): ActivityInterface
    {
        $this->requireKeys($activityData, ['id', 'name']);

        // Create EntityKey with Zebra source for activity
        $activityEntityKey = EntityKey::zebra($activityData['id']);

        return new Activity(
            $activityEntityKey,
            $activityData['name'],
            $activityData['description'] ?? '',
            $projectEntityKey,
            $activityData['alias'] ?? null,
            $activityData['role_needed'] ?? false
        );
    }

    /**
     * Check if static cache exists for this cache filename.
     *
     * @return bool
     */
    private function hasStaticCache(): bool
    {
        return isset(self::$projectCacheByFilename[$this->cacheFilename]);
    }

    /**
     * Get the static cache for this cache filename.
     *
     * @return array<int, ProjectInterface>
     */
    private function getStaticCache(): array
    {
        return self::$projectCacheByFilename[$this->cacheFilename] ?? [];
    }

    /**
     * Set the static cache for this cache filename.
     *
     * @param array<int, ProjectInterface> $cache
     */
    private function setStaticCache(array $cache): void
    {
        self::$projectCacheByFilename[$this->cacheFilename] = $cache;
    }

    /**
     * Get a project from static cache by ID.
     *
     * @param int $id
     * @return ProjectInterface|null
     */
    private function getFromStaticCache(int $id): ?ProjectInterface
    {
        return $this->getStaticCache()[$id] ?? null;
    }
}
