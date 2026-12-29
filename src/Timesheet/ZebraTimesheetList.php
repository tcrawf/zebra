<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Timesheet;

/**
 * The entries that Zebra returned for a period.
 */
final readonly class ZebraTimesheetList
{
    /**
     * @param list<TimesheetInterface> $timesheets
     * @param array<int, string> $skipped Reasons why entries could not be read, by Zebra ID
     */
    public function __construct(
        public array $timesheets,
        public array $skipped = []
    ) {
    }
}
