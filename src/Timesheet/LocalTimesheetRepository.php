<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Timesheet;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use InvalidArgumentException;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;
use Tcrawf\Zebra\User\UserRepositoryInterface;
use Tcrawf\Zebra\Uuid\Uuid;
use Tcrawf\Zebra\Uuid\UuidInterface;

/**
 * Repository for storing and retrieving local timesheets.
 * Uses JSON file storage to persist timesheets.
 */
class LocalTimesheetRepository implements LocalTimesheetRepositoryInterface
{
    private const string DEFAULT_STORAGE_FILENAME = 'timesheets.json';
    private readonly string $storageFilename;

    /**
     * @param TimesheetFileStorageFactoryInterface $storageFactory
     * @param ActivityRepositoryInterface $activityRepository
     * @param UserRepositoryInterface $userRepository
     * @param string $storageFilename The storage filename (defaults to 'timesheets.json')
     */
    public function __construct(
        private readonly TimesheetFileStorageFactoryInterface $storageFactory,
        private readonly ActivityRepositoryInterface $activityRepository,
        private readonly UserRepositoryInterface $userRepository,
        string $storageFilename = self::DEFAULT_STORAGE_FILENAME
    ) {
        $this->storageFilename = $storageFilename;
    }

    /**
     * Save a timesheet to storage.
     *
     * @param TimesheetInterface $timesheet
     * @return void
     * @throws InvalidArgumentException If timesheet has a zebraId that already exists for a different UUID
     */
    public function save(TimesheetInterface $timesheet): void
    {
        $payload = $timesheet->toArray();

        $this->modifyStorage(function (array $timesheets) use ($timesheet, $payload): array {
            // Check for duplicate zebraId (if timesheet has one)
            $this->validateZebraIdUniqueness($timesheet, $timesheets);

            // Store timesheet by UUID (will overwrite if UUID already exists)
            $timesheets[$timesheet->uuid] = $payload;

            return $timesheets;
        });
    }

    public function allocateUnusedUuid(): UuidInterface
    {
        return Uuid::unused(array_keys($this->loadFromStorage()));
    }

    /**
     * Get all timesheets from storage.
     *
     * @return array<TimesheetInterface>
     */
    public function all(): array
    {
        $timesheetsData = $this->loadFromStorage();
        $timesheets = [];

        foreach ($timesheetsData as $timesheetData) {
            try {
                $timesheets[] = TimesheetFactory::fromArray(
                    $timesheetData,
                    $this->activityRepository,
                    $this->userRepository
                );
            } catch (\Exception $e) {
                // Skip timesheets that cannot be deserialized
                continue;
            }
        }

        return $timesheets;
    }

    /**
     * Get a timesheet by its UUID.
     *
     * @param string $uuid
     * @return TimesheetInterface|null
     */
    public function get(string $uuid): ?TimesheetInterface
    {
        $timesheetsData = $this->loadFromStorage();

        if (!isset($timesheetsData[$uuid])) {
            return null;
        }

        try {
            return TimesheetFactory::fromArray(
                $timesheetsData[$uuid],
                $this->activityRepository,
                $this->userRepository
            );
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Get timesheet by Zebra ID.
     *
     * @param int $zebraId The Zebra API ID
     * @return TimesheetInterface|null
     */
    public function getByZebraId(int $zebraId): ?TimesheetInterface
    {
        $timesheetsData = $this->loadFromStorage();

        foreach ($timesheetsData as $timesheetData) {
            if (($timesheetData['zebraId'] ?? null) !== $zebraId) {
                continue;
            }

            try {
                return $this->hydrateTimesheet($timesheetData);
            } catch (\Exception $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * Get timesheets within a date range.
     * Filters timesheets by their date.
     *
     * @param CarbonInterface|int|string $from The start date (inclusive)
     * @param CarbonInterface|int|string|null $to The end date (inclusive, optional)
     * @return array<TimesheetInterface>
     */
    public function getByDateRange(CarbonInterface|int|string $from, CarbonInterface|int|string|null $to = null): array
    {
        // Convert input dates to Europe/Zurich timezone for comparison (matches API timezone)
        $fromDate = $this->convertDateToCarbon($from)->setTimezone('Europe/Zurich')->startOfDay();
        $toDate = $to !== null ? $this->convertDateToCarbon($to)->setTimezone('Europe/Zurich')->startOfDay() : null;

        $timesheetsData = $this->loadFromStorage();
        $filteredTimesheets = [];
        $fromDateKey = $fromDate->format('Y-m-d');
        $toDateKey = $toDate?->format('Y-m-d');

        foreach ($timesheetsData as $timesheetData) {
            if (!$this->rawTimesheetMatchesDateRange($timesheetData, $fromDateKey, $toDateKey)) {
                continue;
            }

            try {
                $filteredTimesheets[] = $this->hydrateTimesheet($timesheetData);
            } catch (\Exception $e) {
                continue;
            }
        }

        return $filteredTimesheets;
    }

    /**
     * Get timesheets by frame UUIDs.
     * Returns all timesheets that reference any of the provided frame UUIDs.
     *
     * @param array<string> $frameUuids Array of frame UUIDs to search for
     * @return array<TimesheetInterface>
     */
    public function getByFrameUuids(array $frameUuids): array
    {
        if (empty($frameUuids)) {
            return [];
        }

        $timesheetsData = $this->loadFromStorage();
        $filteredTimesheets = [];

        foreach ($timesheetsData as $timesheetData) {
            if (!$this->rawTimesheetMatchesFrameUuids($timesheetData, $frameUuids)) {
                continue;
            }

            try {
                $filteredTimesheets[] = $this->hydrateTimesheet($timesheetData);
            } catch (\Exception $e) {
                continue;
            }
        }

        return $filteredTimesheets;
    }

    /**
     * Get all timesheets for a specific date.
     *
     * @param CarbonInterface $date The date to filter by
     * @return array<TimesheetInterface>
     */
    public function getByDate(CarbonInterface $date): array
    {
        return $this->getByDateRange($date, $date);
    }

    /**
     * Get all timesheets without a zebraId (not yet pushed to Zebra).
     *
     * @return array<TimesheetInterface>
     */
    public function getUnsynced(): array
    {
        $timesheetsData = $this->loadFromStorage();
        $unsyncedTimesheets = [];

        foreach ($timesheetsData as $timesheetData) {
            if (($timesheetData['zebraId'] ?? null) !== null) {
                continue;
            }

            try {
                $unsyncedTimesheets[] = $this->hydrateTimesheet($timesheetData);
            } catch (\Exception $e) {
                continue;
            }
        }

        return $unsyncedTimesheets;
    }

    /**
     * Update an existing timesheet.
     *
     * @param TimesheetInterface $timesheet
     * @return void
     * @throws InvalidArgumentException If timesheet has a zebraId that already exists for a different UUID
     */
    public function update(TimesheetInterface $timesheet): void
    {
        $payload = $timesheet->toArray();

        $this->modifyStorage(function (array $timesheets) use ($timesheet, $payload): array {
            if (!isset($timesheets[$timesheet->uuid])) {
                throw new InvalidArgumentException(
                    "Cannot update timesheet: timesheet with UUID '{$timesheet->uuid}' does not exist."
                );
            }

            // Check for duplicate zebraId (if timesheet has one)
            $this->validateZebraIdUniqueness($timesheet, $timesheets);

            $timesheets[$timesheet->uuid] = $payload;

            return $timesheets;
        });
    }

    /**
     * Remove a timesheet by UUID.
     *
     * @param string $uuid
     * @return void
     */
    public function remove(string $uuid): void
    {
        $this->modifyStorage(static function (array $timesheets) use ($uuid): array {
            if (!isset($timesheets[$uuid])) {
                throw new InvalidArgumentException(
                    "Cannot remove timesheet: timesheet with UUID '{$uuid}' does not exist."
                );
            }

            unset($timesheets[$uuid]);

            return $timesheets;
        });
    }

    /**
     * Convert a date value to a CarbonInterface instance in Europe/Zurich timezone.
     * Date-only strings (Y-m-d format) are parsed as Europe/Zurich dates (API timezone).
     * Other strings are parsed in the local/system timezone, then converted to Europe/Zurich.
     *
     * @param CarbonInterface|int|string $value
     * @return CarbonInterface
     */
    private function convertDateToCarbon(CarbonInterface|int|string $value): CarbonInterface
    {
        if ($value instanceof CarbonInterface) {
            return $value->setTimezone('Europe/Zurich');
        }

        if (is_int($value)) {
            return Carbon::createFromTimestamp($value, 'Europe/Zurich');
        }

        // Check if it's a date-only string (Y-m-d format) - these are stored as Europe/Zurich dates
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            // Parse as Europe/Zurich date to match API timezone
            return Carbon::parse($value, 'Europe/Zurich')->startOfDay();
        }

        // Parse other strings in local timezone, then convert to Europe/Zurich
        // This ensures strings without timezone info are interpreted in user's local timezone
        static $timezoneFormatter = null;
        if ($timezoneFormatter === null) {
            $timezoneFormatter = new TimezoneFormatter();
        }
        $localParsed = $timezoneFormatter->parseLocalToUtc($value);
        return $localParsed->setTimezone('Europe/Zurich');
    }

    /**
     * @param array<string, mixed> $timesheetData
     */
    private function hydrateTimesheet(array $timesheetData): TimesheetInterface
    {
        return TimesheetFactory::fromArray(
            $timesheetData,
            $this->activityRepository,
            $this->userRepository
        );
    }

    /**
     * @param array<string, mixed> $timesheetData
     */
    private function rawTimesheetMatchesDateRange(array $timesheetData, string $fromDateKey, ?string $toDateKey): bool
    {
        $timesheetDateKey = $this->getRawTimesheetDateKey($timesheetData);
        if ($timesheetDateKey === null) {
            return false;
        }

        if ($timesheetDateKey < $fromDateKey) {
            return false;
        }

        return $toDateKey === null || $timesheetDateKey <= $toDateKey;
    }

    /**
     * @param array<string, mixed> $timesheetData
     */
    private function getRawTimesheetDateKey(array $timesheetData): ?string
    {
        $date = $timesheetData['date'] ?? null;
        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $date;
        }

        if (is_int($date) || is_string($date)) {
            try {
                return $this->convertDateToCarbon($date)->setTimezone('Europe/Zurich')->startOfDay()->format('Y-m-d');
            } catch (\Exception $e) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $timesheetData
     * @param array<string> $frameUuids
     */
    private function rawTimesheetMatchesFrameUuids(array $timesheetData, array $frameUuids): bool
    {
        $timesheetFrameUuids = $timesheetData['frameUuids'] ?? null;
        if (!is_array($timesheetFrameUuids)) {
            return false;
        }

        foreach ($timesheetFrameUuids as $timesheetFrameUuid) {
            if (is_string($timesheetFrameUuid) && in_array($timesheetFrameUuid, $frameUuids, true)) {
                return true;
            }
        }

        return false;
    }


    /**
     * Load timesheets from storage file.
     * Returns timesheets as an associative array keyed by UUID.
     *
     * @return array<string, array<string, mixed>>
     */
    private function loadFromStorage(): array
    {
        $storage = $this->storageFactory->create($this->storageFilename);
        $data = $storage->read();

        if (empty($data)) {
            return [];
        }

        return $data;
    }

    /**
     * Change the timesheets in the storage file while no other process can change them.
     *
     * @param callable(array<string, array<string, mixed>>): array<string, array<string, mixed>> $change
     * @return void
     */
    private function modifyStorage(callable $change): void
    {
        $this->storageFactory->create($this->storageFilename)->modify($change);
    }

    /**
     * Validate that a timesheet's zebraId is unique (doesn't exist for another UUID).
     *
     * @param TimesheetInterface $timesheet The timesheet to validate
     * @param array<string, array<string, mixed>> $existingTimesheets Existing timesheets data
     * @return void
     * @throws InvalidArgumentException If zebraId already exists for a different UUID
     */
    private function validateZebraIdUniqueness(
        TimesheetInterface $timesheet,
        array $existingTimesheets
    ): void {
        // Only validate if timesheet has a zebraId
        if ($timesheet->zebraId === null) {
            return;
        }

        foreach ($existingTimesheets as $existingUuid => $existingData) {
            // Skip the same UUID (updating existing timesheet is allowed)
            if ($existingUuid === $timesheet->uuid) {
                continue;
            }

            // Check if another timesheet already has this zebraId
            if (isset($existingData['zebraId']) && $existingData['zebraId'] === $timesheet->zebraId) {
                throw new InvalidArgumentException(
                    sprintf(
                        "Cannot save timesheet: zebraId %d already exists for timesheet UUID '%s'. " .
                        "Each zebraId must be unique. This usually indicates a duplicate timesheet was created. " .
                        "Please remove the duplicate timesheet before saving.",
                        $timesheet->zebraId,
                        $existingUuid
                    )
                );
            }
        }
    }
}
