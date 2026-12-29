<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Timesheet;

/**
 * The outcome of sending a timesheet to Zebra.
 */
final readonly class TimesheetPushResult
{
    /**
     * @param TimesheetInterface $timesheet The local timesheet as it was stored after the push
     * @param array<string, string> $differences Values that Zebra kept or changed, by the name of the field
     * @param bool $isIndividualFlagLost Whether Zebra does not treat an individual timesheet as individual
     */
    public function __construct(
        public TimesheetInterface $timesheet,
        public array $differences = [],
        public bool $isIndividualFlagLost = false
    ) {
    }
}
