<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Timesheet;

/**
 * Service for syncing timesheets bi-directionally between local storage and Zebra API.
 * TimesheetSyncState tells which side has to be updated.
 */
class TimesheetSyncService implements TimesheetSyncServiceInterface
{
    /**
     * @param LocalTimesheetRepositoryInterface $localRepository
     * @param ZebraTimesheetRepositoryInterface $zebraRepository
     */
    public function __construct(
        private readonly LocalTimesheetRepositoryInterface $localRepository,
        private readonly ZebraTimesheetRepositoryInterface $zebraRepository
    ) {
    }

    /**
     * Push a local timesheet to Zebra.
     *
     * @param TimesheetInterface $timesheet The local timesheet to push
     * @param callable|null $confirmationCallback Optional callback to confirm updates.
     *                                            Should return true to proceed, false to cancel.
     *                                            Receives the timesheet as parameter.
     *                                            Only called for updates (when zebraId exists).
     * @return TimesheetPushResult|null Null if cancelled
     */
    public function pushLocalToZebra(
        TimesheetInterface $timesheet,
        ?callable $confirmationCallback = null
    ): ?TimesheetPushResult {
        if ($timesheet->zebraId === null) {
            // Create new timesheet in Zebra (no confirmation needed for creates)
            $linkedZebraIds = array_values(array_filter(array_map(
                static fn(TimesheetInterface $local): ?int => $local->zebraId,
                $this->localRepository->all()
            )));
            $remoteTimesheet = $this->zebraRepository->create($timesheet, $linkedZebraIds);
        } else {
            // Update existing timesheet in Zebra (requires confirmation)
            if ($confirmationCallback === null) {
                // No confirmation callback provided - cancel update
                return null;
            }
            $remoteTimesheet = $this->zebraRepository->update($timesheet, $confirmationCallback);
            if ($remoteTimesheet === null) {
                return null; // User cancelled
            }
        }

        // The flag cannot be sent to Zebra, so a difference is reported on its own and not sent again
        $differences = TimesheetComparison::getDifferences($timesheet, $remoteTimesheet);
        $isIndividualFlagLost = $timesheet->individualAction
            && isset($differences[TimesheetComparison::INDIVIDUAL]);
        unset($differences[TimesheetComparison::INDIVIDUAL]);

        $linkedTimesheet = TimesheetFactory::linkToZebra($timesheet, $remoteTimesheet, $differences !== []);
        if ($timesheet->zebraId === null) {
            $this->localRepository->save($linkedTimesheet);
        } else {
            $this->localRepository->update($linkedTimesheet);
        }

        return new TimesheetPushResult($linkedTimesheet, $differences, $isIndividualFlagLost);
    }

    /**
     * Store an entry of Zebra locally. An unsynced local timesheet with the same contents is linked to it.
     *
     * @param TimesheetInterface $remote The entry as Zebra returned it
     * @param TimesheetInterface|null $local The linked local timesheet, which is overwritten
     * @return TimesheetInterface The stored timesheet
     */
    public function pullFromZebra(TimesheetInterface $remote, ?TimesheetInterface $local): TimesheetInterface
    {
        $local ??= $this->findUnlinkedTimesheet($remote);
        $newUuid = $local === null ? $this->localRepository->allocateUnusedUuid() : null;
        $timesheet = TimesheetFactory::fromZebra($remote, $local, $newUuid);
        if ($local === null) {
            $this->localRepository->save($timesheet);
        } else {
            $this->localRepository->update($timesheet);
        }

        return $timesheet;
    }

    /**
     * Find the local timesheet of an entry that Zebra stored although the push failed here, e.g. because of a timeout.
     * As a second local timesheet, the entry would hide that the first one does not have to be created anymore.
     */
    private function findUnlinkedTimesheet(TimesheetInterface $remote): ?TimesheetInterface
    {
        return array_find(
            $this->localRepository->all(),
            static fn(TimesheetInterface $local): bool => $local->zebraId === null
                && !$local->doNotSync
                && array_diff_key(
                    TimesheetComparison::getDifferences($local, $remote),
                    [TimesheetComparison::INDIVIDUAL => true]
                ) === []
        );
    }

    /**
     * Remember the current time of the entry in Zebra if both sides have the same contents.
     *
     * @param TimesheetInterface $local
     * @param TimesheetInterface $remote The entry as Zebra returned it
     */
    public function confirmUpToDate(TimesheetInterface $local, TimesheetInterface $remote): void
    {
        $remoteTime = $remote->zebraUpdatedAt?->getTimestamp();
        $isRemembered = $local->zebraUpdatedAt?->getTimestamp() === $remoteTime
            && $local->getUpdatedAtTimestamp() === $remoteTime;
        if ($remoteTime === null || $isRemembered || TimesheetComparison::getDifferences($local, $remote) !== []) {
            return;
        }

        $this->localRepository->update(TimesheetFactory::linkToZebra($local, $remote));
    }
}
