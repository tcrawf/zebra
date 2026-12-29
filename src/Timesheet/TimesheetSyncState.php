<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Timesheet;

/**
 * Tells on which side a timesheet has been changed since the last synchronisation.
 */
enum TimesheetSyncState
{
    case UpToDate;
    case LocalChanged;
    case RemoteChanged;
    case Conflict;

    /**
     * Each side is compared with the time that Zebra reported at the last synchronisation, not with the other side,
     * because the clocks of this computer and of the server can differ.
     *
     * @param TimesheetInterface $local
     * @param TimesheetInterface $remote The entry as Zebra returned it
     */
    public static function determine(TimesheetInterface $local, TimesheetInterface $remote): self
    {
        $hasDifferences = TimesheetComparison::getDifferences($local, $remote) !== [];
        $lastSync = $local->zebraUpdatedAt?->getTimestamp();
        $remoteTime = $remote->zebraUpdatedAt?->getTimestamp();

        if ($lastSync === null) {
            return $hasDifferences ? self::determineWithoutLastSync($local, $remoteTime) : self::UpToDate;
        }

        $isLocalChanged = $local->getUpdatedAtTimestamp() > $lastSync;
        if (!$hasDifferences) {
            // A cleared field could be hidden behind a field that is missing in the response
            return $isLocalChanged && $remote->missingFields !== [] ? self::LocalChanged : self::UpToDate;
        }

        $isRemoteChanged = $remoteTime === null || $remoteTime > $lastSync;

        return match (true) {
            $isLocalChanged && $isRemoteChanged => self::Conflict,
            $isLocalChanged => self::LocalChanged,
            $isRemoteChanged => self::RemoteChanged,
            default => self::UpToDate,
        };
    }

    /**
     * Timesheets of older versions do not know the time of the last synchronisation. Their own time is the one of
     * Zebra, unless they were changed by a command that set it to the current time. Editing did not do that.
     */
    private static function determineWithoutLastSync(TimesheetInterface $local, ?int $remoteTime): self
    {
        return $remoteTime !== null && $remoteTime <= $local->getUpdatedAtTimestamp()
            ? self::LocalChanged
            : self::Conflict;
    }
}
