<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Timesheet;

/**
 * Interface for timesheet sync service.
 * Defines the contract for syncing timesheets bi-directionally between local storage and Zebra API.
 */
interface TimesheetSyncServiceInterface
{
    /**
     * Push a local timesheet to Zebra.
     * Creates or updates the timesheet in Zebra based on whether it has a zebraId.
     * It does not check whether the entry was changed in Zebra, see TimesheetSyncState.
     *
     * @param TimesheetInterface $timesheet The local timesheet to push
     * @param callable|null $confirmationCallback Optional callback to confirm updates.
     *                                            Should return true to proceed, false to cancel.
     *                                            Receives the timesheet as parameter.
     *                                            Only called for updates (when zebraId exists).
     *                                            If null and timesheet has zebraId, update will be cancelled.
     * @return TimesheetPushResult|null Null if cancelled
     */
    public function pushLocalToZebra(
        TimesheetInterface $timesheet,
        ?callable $confirmationCallback = null
    ): ?TimesheetPushResult;

    /**
     * Store an entry of Zebra locally. An unsynced local timesheet with the same contents is linked to it.
     *
     * @param TimesheetInterface $remote The entry as Zebra returned it
     * @param TimesheetInterface|null $local The linked local timesheet, which is overwritten
     * @return TimesheetInterface The stored timesheet
     */
    public function pullFromZebra(TimesheetInterface $remote, ?TimesheetInterface $local): TimesheetInterface;

    /**
     * Remember the current time of the entry in Zebra if both sides have the same contents.
     *
     * @param TimesheetInterface $local
     * @param TimesheetInterface $remote The entry as Zebra returned it
     */
    public function confirmUpToDate(TimesheetInterface $local, TimesheetInterface $remote): void;
}
