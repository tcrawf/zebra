<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Timesheet;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Tcrawf\Zebra\Activity\Activity;
use Tcrawf\Zebra\Activity\ActivityInterface;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\EntityKey\EntitySource;
use Tcrawf\Zebra\Exception\TrackException;
use Tcrawf\Zebra\Role\Role;
use Tcrawf\Zebra\Role\RoleInterface;
use Tcrawf\Zebra\User\UserRepositoryInterface;
use Tcrawf\Zebra\Uuid\Uuid;
use Tcrawf\Zebra\Uuid\UuidInterface;

/**
 * Factory for creating Timesheet entities with date conversion logic.
 * Separates date handling concerns from the Timesheet entity.
 */
class TimesheetFactory
{
    public static function create(
        ActivityInterface $activity,
        string $description,
        string|null $clientDescription,
        float $time,
        CarbonInterface|int|string $date,
        RoleInterface|null $role,
        bool $individualAction,
        array $frameUuids,
        int|null $zebraId = null,
        CarbonInterface|int|string|null $updatedAt = null,
        UuidInterface|null $uuid = null,
        bool $doNotSync = false,
        CarbonInterface|int|null $zebraUpdatedAt = null
    ): Timesheet {
        // Generate UUID if not provided
        $timesheetUuid = $uuid ?? Uuid::random();

        return new Timesheet(
            $timesheetUuid,
            $activity,
            $description,
            $clientDescription,
            $time,
            $date,
            $role,
            $individualAction,
            $frameUuids,
            $zebraId,
            $updatedAt,
            $doNotSync,
            zebraUpdatedAt: $zebraUpdatedAt
        );
    }

    /**
     * Create the changed version of a local timesheet. It counts as changed locally until it is pushed or pulled.
     */
    public static function change(
        TimesheetInterface $timesheet,
        ActivityInterface $activity,
        string $description,
        string|null $clientDescription,
        float $time,
        CarbonInterface $date,
        RoleInterface|null $role,
        bool $individualAction,
        array $frameUuids,
        bool $doNotSync
    ): Timesheet {
        // Older versions stored the time of the last synchronisation only in updatedAt
        $lastSync = $timesheet->zebraUpdatedAt ?? ($timesheet->zebraId !== null ? $timesheet->updatedAt : null);

        return self::create(
            $activity,
            $description,
            $clientDescription,
            $time,
            $date,
            $role,
            $individualAction,
            $frameUuids,
            $timesheet->zebraId,
            self::getTimeOfChange($lastSync),
            Uuid::fromHex($timesheet->uuid),
            $doNotSync,
            $lastSync
        );
    }

    /**
     * Create the version of a timesheet that refers to other frames. This is not a change that has to be pushed.
     *
     * @param TimesheetInterface $timesheet
     * @param array<string> $frameUuids
     */
    public static function withFrames(TimesheetInterface $timesheet, array $frameUuids): Timesheet
    {
        return self::create(
            $timesheet->activity,
            $timesheet->description,
            $timesheet->clientDescription,
            $timesheet->time,
            $timesheet->date,
            $timesheet->role,
            $timesheet->individualAction,
            $frameUuids,
            $timesheet->zebraId,
            $timesheet->updatedAt,
            Uuid::fromHex($timesheet->uuid),
            $timesheet->doNotSync,
            $timesheet->zebraUpdatedAt
        );
    }

    /**
     * Create the local version of an entry in Zebra.
     *
     * @param TimesheetInterface $remote The entry as Zebra returned it
     * @param TimesheetInterface|null $local The local timesheet that is linked to the entry. It keeps what Zebra does
     *                                       not know: UUID, frames, sync setting, and fields missing in the response.
     * @param UuidInterface|null $newUuid UUID to use if there is no local timesheet. The random one of the remote
     *                                    timesheet could belong to another local timesheet.
     */
    public static function fromZebra(
        TimesheetInterface $remote,
        ?TimesheetInterface $local = null,
        ?UuidInterface $newUuid = null
    ): Timesheet {
        $isLocalUsed = static fn(string $field): bool =>
            $local !== null && in_array($field, $remote->missingFields, true);
        // A local flag must not contradict the role in Zebra, and a local role not the flag in Zebra
        $individualAction = $isLocalUsed('individualAction')
            ? $local->individualAction && $remote->role === null
            : $remote->individualAction;
        // The flag cannot be sent to Zebra. An entry that needs a role but has none can only be individual, if the
        // local timesheet says so. Otherwise changes of such an entry could never be pulled.
        if ($local?->individualAction === true && $remote->role === null && $remote->activity->roleRequired) {
            $individualAction = true;
        }
        $localRole = $individualAction ? null : $local?->role;

        return self::create(
            $remote->activity,
            $remote->description,
            $isLocalUsed('clientDescription') ? $local->clientDescription : $remote->clientDescription,
            $remote->time,
            $remote->date,
            $isLocalUsed('role') ? $localRole : $remote->role,
            $individualAction,
            $local->frameUuids ?? [],
            $remote->zebraId,
            $remote->updatedAt,
            $local === null && $newUuid !== null ? $newUuid : Uuid::fromHex($local->uuid ?? $remote->uuid),
            $local->doNotSync ?? false,
            $remote->zebraUpdatedAt
        );
    }

    /**
     * Create the version of a local timesheet that is linked to an entry in Zebra after a push.
     *
     * @param TimesheetInterface $timesheet
     * @param TimesheetInterface $remote The entry as Zebra returned it
     * @param bool $isChanged Whether the local timesheet still has changes that Zebra did not accept
     */
    public static function linkToZebra(
        TimesheetInterface $timesheet,
        TimesheetInterface $remote,
        bool $isChanged = false
    ): Timesheet {
        return self::create(
            $timesheet->activity,
            $timesheet->description,
            $timesheet->clientDescription,
            $timesheet->time,
            $timesheet->date,
            $timesheet->role,
            $timesheet->individualAction,
            $timesheet->frameUuids,
            $remote->zebraId,
            $isChanged
                ? self::getTimeOfChange($remote->zebraUpdatedAt)
                : $remote->zebraUpdatedAt ?? $timesheet->updatedAt,
            Uuid::fromHex($timesheet->uuid),
            $timesheet->doNotSync,
            $remote->zebraUpdatedAt
        );
    }

    /**
     * Get the current time, but always later than the last synchronisation, even if the local clock is slow.
     */
    private static function getTimeOfChange(?CarbonInterface $lastSync): CarbonInterface
    {
        $now = Carbon::now()->utc();

        return $lastSync !== null && $lastSync->gte($now->copy()->startOfSecond())
            ? $lastSync->copy()->addSecond()
            : $now;
    }

    public static function fromArray(
        array $data,
        ?ActivityRepositoryInterface $activityRepository = null,
        ?UserRepositoryInterface $userRepository = null
    ): Timesheet {
        if (!isset($data['uuid'])) {
            throw new TrackException("Invalid array format: 'uuid' key is required");
        }

        $uuidHex = $data['uuid'];
        $uuid = Uuid::fromHex($uuidHex);

        if (!isset($data['activity'])) {
            throw new TrackException("Invalid array format: 'activity' key is required");
        }

        if (!isset($data['description'])) {
            throw new TrackException("Invalid array format: 'description' key is required");
        }

        if (!isset($data['time'])) {
            throw new TrackException("Invalid array format: 'time' key is required");
        }

        if (!isset($data['date'])) {
            throw new TrackException("Invalid array format: 'date' key is required");
        }

        if (!isset($data['frameUuids'])) {
            throw new TrackException("Invalid array format: 'frameUuids' key is required");
        }

        if (!is_array($data['frameUuids'])) {
            throw new TrackException("Invalid array format: 'frameUuids' must be an array");
        }

        // Handle activity: support both old format (full activity data) and new format (only key).
        // The activity lookup is deferred to Timesheet's lazy `activity` getter — pass the
        // EntityKey + repository through. The old-format backward-compat path (no repository
        // present and inline activity data) still constructs a real Activity object eagerly.
        $activityData = $data['activity'];
        $activityForConstructor = null;

        if (is_array($activityData)) {
            if (!isset($activityData['key'])) {
                throw new TrackException(
                    "Invalid array format: 'activity' must have 'key' field"
                );
            }

            $activityEntityKey = self::createEntityKeyFromArray($activityData['key']);

            if ($activityRepository !== null) {
                // Defer the repo lookup to Timesheet::$activity getter.
                $activityForConstructor = $activityEntityKey;
            } elseif (isset($activityData['project']) && isset($activityData['name'])) {
                // Old format: reconstruct activity from stored data (no repo to defer to).
                $projectEntityKey = self::createEntityKeyFromArray($activityData['project']);
                $activityForConstructor = new Activity(
                    $activityEntityKey,
                    $activityData['name'],
                    $activityData['desc'] ?? '',
                    $projectEntityKey,
                    $activityData['alias'] ?? null,
                    $activityData['roleRequired'] ?? false
                );
            } else {
                throw new TrackException(
                    "Invalid array format: 'activity' must have 'key' field and " .
                    "ActivityRepositoryInterface must be provided, " .
                    "or old format with 'name' and 'project' fields"
                );
            }
        } elseif ($activityData instanceof ActivityInterface) {
            $activityForConstructor = $activityData;
        } else {
            throw new TrackException(
                "Invalid array format: 'activity' must be an array with 'key' field or ActivityInterface"
            );
        }

        // Handle role: support both old format (full role object) and new format (only roleId)
        $roleId = null;
        if (isset($data['roleId'])) {
            // New format: only roleId
            $roleId = is_int($data['roleId']) ? $data['roleId'] : null;
        } elseif (isset($data['role'])) {
            // Old format: full role object (for backward compatibility during migration)
            if (is_array($data['role']) && isset($data['role']['id'])) {
                $roleId = (int) $data['role']['id'];
            } elseif ($data['role'] instanceof RoleInterface) {
                $roleId = $data['role']->id;
            } else {
                throw new TrackException(
                    "Invalid array format: 'role' must be null, an array with 'id', or RoleInterface"
                );
            }
        }
        // If role is not set in data, it defaults to null (for backward compatibility with old data)

        // Handle doNotSync property (defaults to false for backward compatibility)
        $doNotSync = isset($data['doNotSync']) ? (bool) $data['doNotSync'] : false;

        return new Timesheet(
            $uuid,
            $activityForConstructor,
            $data['description'],
            $data['clientDescription'] ?? null,
            $data['time'],
            $data['date'],
            $roleId, // Pass roleId (int|null), Timesheet will load Role via repository
            $data['individualAction'] ?? false,
            $data['frameUuids'],
            $data['zebraId'] ?? null,
            $data['updatedAt'] ?? null,
            $doNotSync,
            $userRepository,
            $activityRepository,
            isset($data['zebraUpdatedAt']) ? (int) $data['zebraUpdatedAt'] : null
        );
    }

    /**
     * Create a Timesheet from Zebra API response data.
     * Converts API response array to Timesheet object, looking up Activity and Role.
     *
     * @param array<string, mixed> $apiData API response data
     * @param ActivityRepositoryInterface $activityRepo Repository for looking up activities
     * @param UserRepositoryInterface $userRepo Repository for looking up roles
     * @param UuidInterface|null $uuid Optional UUID (generated if not provided)
     * @return Timesheet
     * @throws TrackException If required data is missing or lookups fail
     * @throws \InvalidArgumentException If a value is not possible, e.g. a time that is not a multiple of 0.25
     */
    public static function fromApiResponse(
        array $apiData,
        ActivityRepositoryInterface $activityRepo,
        UserRepositoryInterface $userRepo,
        ?UuidInterface $uuid = null
    ): Timesheet {
        // Generate UUID if not provided
        $timesheetUuid = $uuid ?? Uuid::random();

        // Normalize field names (API uses different names in different contexts)
        // Handle both 'occupation_id' (from GET) and 'occupid' (from POST response)
        $occupationId = $apiData['occupation_id'] ?? $apiData['occupid'] ?? null;
        if ($occupationId === null) {
            throw new TrackException("Invalid API data: 'occupation_id' or 'occupid' is required");
        }
        // Convert to int if string
        $occupationId = is_string($occupationId) ? (int) $occupationId : $occupationId;
        if (!is_int($occupationId)) {
            throw new TrackException("Invalid API data: 'occupation_id' or 'occupid' must be an integer");
        }

        if (!isset($apiData['date']) || !is_string($apiData['date'])) {
            throw new TrackException("Invalid API data: 'date' is required and must be a string");
        }

        if (!isset($apiData['time']) || !is_numeric($apiData['time'])) {
            throw new TrackException("Invalid API data: 'time' is required and must be numeric");
        }

        if (!isset($apiData['description']) || !is_string($apiData['description'])) {
            throw new TrackException("Invalid API data: 'description' is required and must be a string");
        }

        // Look up Activity by occupation_id
        $activityEntityKey = EntityKey::zebra($occupationId);
        $activity = $activityRepo->get($activityEntityKey);
        if ($activity === null) {
            throw new TrackException(
                "Activity not found for occupation_id: {$occupationId}"
            );
        }

        // Look up Role by role_id if present
        $role = null;
        if (!empty($apiData['role_id'])) {
            $roleId = is_string($apiData['role_id']) ? (int) $apiData['role_id'] : $apiData['role_id'];
            if (is_int($roleId)) {
                $userRoles = $userRepo->getCurrentUserRoles();
                foreach ($userRoles as $userRole) {
                    if ($userRole->id === $roleId) {
                        $role = $userRole;
                        break;
                    }
                }
                // If role not found in user roles, create a minimal Role object
                if ($role === null) {
                    $role = new Role($roleId, null, "Role {$roleId}");
                }
            }
        }

        // Parse lu_date (last updated date) - format: "YYYY-MM-DD HH:MM:SS" in Europe/Zurich timezone
        // or 'modified', which the API uses in some responses. It stays unknown if neither can be read.
        $updatedAt = null;
        $updatedAtText = $apiData['lu_date'] ?? $apiData['modified'] ?? null;
        if (is_string($updatedAtText) && $updatedAtText !== '') {
            try {
                $updatedAt = Carbon::parse($updatedAtText, 'Europe/Zurich')->utc()->timestamp;
            } catch (\Exception) {
                $updatedAt = null;
            }
        }

        // Parse date - API returns dates in Europe/Zurich timezone (Y-m-d format)
        $date = $apiData['date'];

        // Get other fields
        $description = $apiData['description'];
        $clientDescription = isset($apiData['client_description']) && $apiData['client_description'] !== ''
            ? (string) $apiData['client_description']
            : null;
        $time = (float) $apiData['time'];
        $individualAction = in_array($apiData['individual_action'] ?? false, [true, 1, '1'], true);
        $missingFields = array_keys(array_filter(
            [
                'clientDescription' => 'client_description',
                'role' => 'role_id',
                'individualAction' => 'individual_action',
            ],
            static fn(string $key): bool => !array_key_exists($key, $apiData)
        ));
        // The local timesheet may know what is missing, so the role is only checked when the entry is stored
        $isRoleMissing = $activity->roleRequired && $role === null && !$individualAction;
        $zebraId = isset($apiData['id']) && is_int($apiData['id']) ? $apiData['id'] : null;

        // Frame UUIDs are not in API response, use empty array
        $frameUuids = [];

        return new Timesheet(
            $timesheetUuid,
            $isRoleMissing ? $activityEntityKey : $activity,
            $description,
            $clientDescription,
            $time,
            $date,
            $role,
            $individualAction,
            $frameUuids,
            $zebraId,
            $updatedAt,
            false, // doNotSync defaults to false for API responses
            activityRepository: $activityRepo,
            zebraUpdatedAt: $updatedAt,
            missingFields: $missingFields
        );
    }

    /**
     * Create an EntityKey from array data.
     *
     * @param array<string, mixed> $entityKeyData
     * @return EntityKey
     */
    private static function createEntityKeyFromArray(array $entityKeyData): EntityKey
    {
        if (!isset($entityKeyData['source']) || !isset($entityKeyData['id'])) {
            throw new TrackException(
                "Invalid array format: 'entityKey' must have 'source' and 'id' keys"
            );
        }

        $source = EntitySource::from($entityKeyData['source']);
        return new EntityKey($source, $entityKeyData['id']);
    }
}
