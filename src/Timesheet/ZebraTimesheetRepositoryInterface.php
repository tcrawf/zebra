<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Timesheet;

use Carbon\CarbonInterface;

/**
 * Interface for Zebra timesheet repository.
 * Defines the contract for retrieving and writing timesheets to Zebra API.
 */
interface ZebraTimesheetRepositoryInterface extends TimesheetRepositoryReadInterface
{
    /**
     * Get timesheets within a date range, together with the entries that cannot be used.
     *
     * @param CarbonInterface|int|string $from The start date (inclusive)
     * @param CarbonInterface|int|string|null $to The end date (inclusive, optional)
     */
    public function fetchByDateRange(
        CarbonInterface|int|string $from,
        CarbonInterface|int|string|null $to = null
    ): ZebraTimesheetList;

    /**
     * Create a new timesheet in Zebra via API.
     * POSTs the timesheet to Zebra and returns the updated timesheet with zebraId.
     * If the same entry exists in Zebra already and is not linked, it is used instead of creating a second one.
     *
     * @param TimesheetInterface $timesheet The timesheet to create
     * @param array<int> $linkedZebraIds Zebra IDs that belong to other local timesheets
     * @return TimesheetInterface The updated timesheet with zebraId and remote data
     */
    public function create(TimesheetInterface $timesheet, array $linkedZebraIds = []): TimesheetInterface;

    /**
     * Update an existing timesheet in Zebra via API.
     * PUTs updates to Zebra and returns the updated timesheet with remote data.
     *
     * @param TimesheetInterface $timesheet The timesheet to update (must have zebraId)
     * @param callable $confirmationCallback Callback to confirm the update.
     *                                       Must return true to proceed, false to cancel.
     *                                       Receives the timesheet as parameter.
     * @return TimesheetInterface|null The entry as Zebra stored it, or null if cancelled
     * @throws \Tcrawf\Zebra\Exception\TrackException If it was updated but could not be loaded afterwards
     */
    public function update(TimesheetInterface $timesheet, callable $confirmationCallback): ?TimesheetInterface;

    /**
     * Delete a timesheet from Zebra via API.
     *
     * @param int $zebraId The Zebra timesheet ID
     * @param callable $confirmationCallback Callback to confirm the deletion.
     *                                       Must return true to proceed, false to cancel.
     *                                       Receives the zebraId as parameter.
     * @return bool True if deleted, false if cancelled
     */
    public function delete(int $zebraId, callable $confirmationCallback): bool;
}
