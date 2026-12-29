<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Timesheet;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use InvalidArgumentException;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Client\ZebraApiException;
use Tcrawf\Zebra\Exception\TrackException;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;
use Tcrawf\Zebra\User\UserRepositoryInterface;
use Tcrawf\Zebra\Uuid\Uuid;

/**
 * Repository for storing and retrieving Zebra timesheets via API.
 */
class ZebraTimesheetRepository implements ZebraTimesheetRepositoryInterface
{
    /**
     * @param TimesheetApiServiceInterface $apiService
     * @param ActivityRepositoryInterface $activityRepo
     * @param UserRepositoryInterface $userRepo
     */
    public function __construct(
        private readonly TimesheetApiServiceInterface $apiService,
        private readonly ActivityRepositoryInterface $activityRepo,
        private readonly UserRepositoryInterface $userRepo
    ) {
    }

    /**
     * Get all Zebra timesheets.
     *
     * @return array<TimesheetInterface>
     */
    public function all(): array
    {
        $apiData = $this->apiService->fetchAll();
        return $this->convertApiDataToTimesheets($apiData)->timesheets;
    }

    /**
     * Get a timesheet by its UUID.
     * Note: UUIDs are local-only, so this searches all timesheets for a matching UUID.
     * This is not efficient for large datasets but maintains interface compatibility.
     *
     * @param string $uuid The timesheet UUID
     * @return TimesheetInterface|null
     */
    public function get(string $uuid): ?TimesheetInterface
    {
        // UUIDs are local-only, so we can't query by UUID directly from API
        // We'd need to fetch all and search, which is inefficient
        // For now, return null as UUIDs are not stored in Zebra
        return null;
    }

    /**
     * Get timesheet by Zebra ID.
     *
     * @param int $zebraId The Zebra API ID
     * @return TimesheetInterface|null
     */
    public function getByZebraId(int $zebraId): ?TimesheetInterface
    {
        try {
            $apiData = $this->apiService->fetchById($zebraId);
        } catch (ZebraApiException $e) {
            // Null means that the entry does not exist, any other problem must not look like a deleted entry
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        }

        return TimesheetFactory::fromApiResponse(['id' => $zebraId] + $apiData, $this->activityRepo, $this->userRepo);
    }

    /**
     * Get timesheets within a date range.
     *
     * @param CarbonInterface|int|string $from The start date (inclusive)
     * @param CarbonInterface|int|string|null $to The end date (inclusive, optional)
     * @return array<TimesheetInterface>
     */
    public function getByDateRange(CarbonInterface|int|string $from, CarbonInterface|int|string|null $to = null): array
    {
        return $this->fetchByDateRange($from, $to)->timesheets;
    }

    /**
     * Get timesheets within a date range, together with the entries that cannot be used.
     *
     * @param CarbonInterface|int|string $from The start date (inclusive)
     * @param CarbonInterface|int|string|null $to The end date (inclusive, optional)
     */
    public function fetchByDateRange(
        CarbonInterface|int|string $from,
        CarbonInterface|int|string|null $to = null
    ): ZebraTimesheetList {
        // Convert input dates to Europe/Zurich timezone (API timezone)
        // If input is already a Carbon object, preserve the calendar date when setting timezone
        if ($from instanceof CarbonInterface) {
            $fromDate = $from->copy()->setTimezone('Europe/Zurich')->startOfDay();
        } else {
            $fromDate = $this->convertToCarbon($from)->setTimezone('Europe/Zurich')->startOfDay();
        }

        if ($to !== null) {
            if ($to instanceof CarbonInterface) {
                $toDate = $to->copy()->setTimezone('Europe/Zurich')->startOfDay();
            } else {
                $toDate = $this->convertToCarbon($to)->setTimezone('Europe/Zurich')->startOfDay();
            }
        } else {
            $toDate = null;
        }

        $filters = [
            'start_date' => $fromDate->format('Y-m-d'),
        ];

        if ($toDate !== null) {
            $filters['end_date'] = $toDate->format('Y-m-d');
        }

        $apiData = $this->apiService->fetchAll($filters);
        return $this->convertApiDataToTimesheets($apiData);
    }

    /**
     * Get timesheets by frame UUIDs.
     * Note: Frame UUIDs are local-only, so this cannot be queried from the API.
     * Returns empty array as frame UUIDs are not stored in Zebra.
     *
     * @param array<string> $frameUuids Array of frame UUIDs to search for
     * @return array<TimesheetInterface>
     */
    public function getByFrameUuids(array $frameUuids): array
    {
        // Frame UUIDs are local-only and not stored in Zebra API
        return [];
    }

    /**
     * Create a new timesheet in Zebra via API.
     *
     * An earlier attempt may have been stored by Zebra although it failed here, e.g. because of a timeout.
     * If the same entry already exists in Zebra and no local timesheet is linked to it, it is used instead of
     * creating (and billing) it a second time.
     *
     * @param TimesheetInterface $timesheet The timesheet to create
     * @param array<int> $linkedZebraIds Zebra IDs that belong to other local timesheets
     * @return TimesheetInterface The timesheet with zebraId and, if available, remote data
     */
    public function create(TimesheetInterface $timesheet, array $linkedZebraIds = []): TimesheetInterface
    {
        $apiData = $this->convertTimesheetToApiData($timesheet);

        $entriesBefore = $this->fetchEntriesOfDay($timesheet);
        foreach ($entriesBefore as $zebraId => $entry) {
            if (
                !in_array($zebraId, $linkedZebraIds, true)
                && $this->isSameEntry($entry, $timesheet)
                && abs((float) ($entry['time'] ?? 0) - $timesheet->time) < 0.001
            ) {
                return $this->createLinkedTimesheet($zebraId, $entry, $timesheet);
            }
        }

        $response = $this->apiService->create($apiData);

        // POST response structure: { "success": true, "data": { "timesheet": { ... } } }
        $entry = $response['data']['timesheet'] ?? $response['data'] ?? null;
        if (is_array($entry) && isset($entry['id']) && is_numeric($entry['id'])) {
            return $this->createLinkedTimesheet((int) $entry['id'], $entry, $timesheet);
        }

        // The response has no ID: look for the entry that was added.
        // The time is not compared because Zebra may have rounded it.
        $newEntries = array_filter(
            array_diff_key($this->fetchEntriesOfDay($timesheet), $entriesBefore),
            fn(array $entry): bool => $this->isSameEntry($entry, $timesheet)
        );
        if ($newEntries !== []) {
            $zebraId = max(array_keys($newEntries));

            return $this->createLinkedTimesheet($zebraId, $newEntries[$zebraId], $timesheet);
        }

        throw new TrackException(
            'Failed to retrieve created timesheet from Zebra API. ' .
            'The timesheet may have been created but could not be fetched. Check Zebra before you push it again.'
        );
    }

    /**
     * Fetch the raw Zebra entries of the day of a timesheet.
     * Raw data is used because entries that cannot be converted must be found as well.
     *
     * @return array<int, array<string, mixed>> Entries indexed by Zebra ID
     */
    private function fetchEntriesOfDay(TimesheetInterface $timesheet): array
    {
        $date = $timesheet->date->copy()->setTimezone('Europe/Zurich')->format('Y-m-d');

        return $this->apiService->fetchAll(['start_date' => $date, 'end_date' => $date]);
    }

    /**
     * Check whether a raw Zebra entry has the same activity, role and description as a timesheet.
     *
     * @param array<string, mixed> $entry
     */
    private function isSameEntry(array $entry, TimesheetInterface $timesheet): bool
    {
        $activityId = $entry['occupation_id'] ?? $entry['occupid'] ?? null;
        $entryRoleId = $entry['role_id'] ?? null;
        $roleId = $timesheet->roleId;

        return (string) $activityId === (string) $timesheet->activity->entityKey->id
            && trim((string) ($entry['description'] ?? '')) === trim($timesheet->description)
            && ($entryRoleId === null || $roleId === null || (int) $entryRoleId === $roleId);
    }

    /**
     * Get the timesheet for an entry that exists in Zebra. The Zebra ID must never get lost, because the
     * timesheet would be created again on the next push. So the local data is used if the remote data
     * is incomplete.
     *
     * @param array<string, mixed> $entry Raw entry
     */
    private function createLinkedTimesheet(
        int $zebraId,
        array $entry,
        TimesheetInterface $timesheet
    ): TimesheetInterface {
        try {
            $remoteTimesheet = TimesheetFactory::fromApiResponse(
                ['id' => $zebraId] + $entry,
                $this->activityRepo,
                $this->userRepo
            );
        } catch (\Exception) {
            try {
                $remoteTimesheet = $this->getByZebraId($zebraId);
            } catch (\Exception) {
                $remoteTimesheet = null;
            }
        }

        return $remoteTimesheet ?? TimesheetFactory::create(
            $timesheet->activity,
            $timesheet->description,
            $timesheet->clientDescription,
            $timesheet->time,
            $timesheet->date,
            $timesheet->role,
            $timesheet->individualAction,
            $timesheet->frameUuids,
            $zebraId,
            $timesheet->updatedAt,
            Uuid::fromHex($timesheet->uuid),
            $timesheet->doNotSync
        );
    }

    /**
     * Update an existing timesheet in Zebra via API.
     *
     * @param TimesheetInterface $timesheet The timesheet to update (must have zebraId)
     * @param callable $confirmationCallback Callback to confirm the update.
     *                                       Must return true to proceed, false to cancel.
     *                                       Receives the timesheet as parameter.
     * @return TimesheetInterface|null The entry as Zebra stored it, or null if cancelled
     * @throws TrackException If the entry was updated but could not be loaded afterwards
     */
    public function update(TimesheetInterface $timesheet, callable $confirmationCallback): ?TimesheetInterface
    {
        if ($timesheet->zebraId === null) {
            throw new InvalidArgumentException('Cannot update timesheet without zebraId');
        }

        // Request confirmation (required)
        $confirmed = $confirmationCallback($timesheet);
        if (!$confirmed) {
            return null; // User cancelled
        }

        $apiData = $this->convertTimesheetToApiData($timesheet);
        $this->apiService->update(
            $timesheet->zebraId,
            $apiData + $this->getClearedFields($timesheet->zebraId, $apiData)
        );

        try {
            $updatedTimesheet = $this->getByZebraId($timesheet->zebraId);
            $reason = 'Zebra does not find it anymore';
        } catch (\Exception $e) {
            $updatedTimesheet = null;
            $reason = $e->getMessage();
        }

        return $updatedTimesheet ?? throw new TrackException(sprintf(
            'The entry with ID %1$d was updated in Zebra, but it could not be loaded afterwards: %2$s. ' .
            'The local timesheet was left as it is. Compare it with Zebra: zebra timesheet:pull %3$s',
            $timesheet->zebraId,
            rtrim($reason, '.'),
            $timesheet->uuid
        ));
    }

    /**
     * Get the fields that must be emptied in Zebra. Zebra keeps the value of a field that is not sent, and an empty
     * value is only sent if there is something to clear.
     *
     * @param int $zebraId
     * @param array<string, mixed> $apiData The fields that have a value
     * @return array<string, string>
     */
    private function getClearedFields(int $zebraId, array $apiData): array
    {
        $emptyFields = array_diff(['client_description', 'role_id'], array_keys($apiData));
        if ($emptyFields === []) {
            return [];
        }

        $entry = $this->apiService->fetchById($zebraId);

        return array_fill_keys(
            array_filter($emptyFields, static fn(string $field): bool => !empty($entry[$field])),
            ''
        );
    }

    /**
     * Delete a timesheet from Zebra via API.
     *
     * @param int $zebraId The Zebra timesheet ID
     * @param callable $confirmationCallback Callback to confirm the deletion.
     *                                       Must return true to proceed, false to cancel.
     *                                       Receives the zebraId as parameter.
     * @return bool True if deleted, false if cancelled
     */
    public function delete(int $zebraId, callable $confirmationCallback): bool
    {
        // Request confirmation (required)
        $confirmed = $confirmationCallback($zebraId);
        if (!$confirmed) {
            return false; // User cancelled
        }

        $this->apiService->delete($zebraId);
        return true;
    }

    /**
     * Convert API data array to Timesheet objects.
     *
     * @param array<int, array<string, mixed>> $apiData Entries indexed by Zebra ID
     */
    private function convertApiDataToTimesheets(array $apiData): ZebraTimesheetList
    {
        $timesheets = [];
        $skipped = [];

        foreach ($apiData as $zebraId => $timesheetData) {
            try {
                $timesheets[] = TimesheetFactory::fromApiResponse(
                    $timesheetData,
                    $this->activityRepo,
                    $this->userRepo
                );
            } catch (TrackException | InvalidArgumentException $e) {
                $skipped[$zebraId] = $e->getMessage();
            }
        }

        return new ZebraTimesheetList($timesheets, $skipped);
    }

    /**
     * Convert Timesheet to API request data format.
     *
     * @param TimesheetInterface $timesheet
     * @return array<string, mixed>
     */
    private function convertTimesheetToApiData(TimesheetInterface $timesheet): array
    {
        if (UnknownActivity::is($timesheet->activity)) {
            throw new InvalidArgumentException(sprintf(
                'Its activity (ID %1$s) does not exist in the project data. Run "zebra refresh", ' .
                'or choose another activity with "zebra timesheet:edit %2$s".',
                $timesheet->activityKey->toString(),
                $timesheet->uuid
            ));
        }

        $activityId = is_int($timesheet->activity->entityKey->id)
            ? $timesheet->activity->entityKey->id
            : null;

        if ($activityId === null) {
            throw new InvalidArgumentException('Timesheet activity must have integer ID for API');
        }

        $data = [
            'project_id' => $timesheet->getProjectId(),
            'activity_id' => $activityId,
            'description' => $timesheet->description,
            'time' => $timesheet->time,
            'date' => $timesheet->date->setTimezone('Europe/Zurich')->format('Y-m-d'),
        ];

        if (($timesheet->clientDescription ?? '') !== '') {
            $data['client_description'] = $timesheet->clientDescription;
        }

        if ($timesheet->roleId !== null) {
            $data['role_id'] = $timesheet->roleId;
        }

        return $data;
    }

    /**
     * Convert a time value to a CarbonInterface instance.
     *
     * @param CarbonInterface|int|string $value
     * @return CarbonInterface
     */
    private function convertToCarbon(CarbonInterface|int|string $value): CarbonInterface
    {
        if ($value instanceof CarbonInterface) {
            return $value;
        }

        if (is_int($value)) {
            return Carbon::createFromTimestamp($value);
        }

        // Parse string in local timezone, then convert to UTC
        static $timezoneFormatter = null;
        if ($timezoneFormatter === null) {
            $timezoneFormatter = new TimezoneFormatter();
        }
        return $timezoneFormatter->parseLocalToUtc($value);
    }
}
