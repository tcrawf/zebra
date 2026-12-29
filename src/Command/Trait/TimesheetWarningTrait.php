<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command\Trait;

use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Frame\FrameInterface;
use Tcrawf\Zebra\Timesheet\LocalTimesheetRepositoryInterface;

/**
 * Trait for commands that change frames, which does not change the timesheets created from them.
 */
trait TimesheetWarningTrait
{
    private function warnAboutTimesheets(SymfonyStyle $io, FrameInterface $frame): void
    {
        foreach ($this->getTimesheetRepository()->getByFrameUuids([$frame->uuid]) as $timesheet) {
            $io->writeln(sprintf(
                '<comment>Warning: the timesheet %1$s (%2$s, %3$.2f hours) contains this frame and does not change ' .
                'with it. Run "zebra timesheet:from-frames --date %2$s", or correct it with ' .
                '"zebra timesheet:edit %1$s".</comment>',
                $timesheet->uuid,
                $timesheet->date->format('Y-m-d'),
                $timesheet->time
            ));
        }
    }

    abstract protected function getTimesheetRepository(): LocalTimesheetRepositoryInterface;
}
