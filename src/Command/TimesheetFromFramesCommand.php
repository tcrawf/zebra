<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Carbon\CarbonInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Activity\ActivityInterface;
use Tcrawf\Zebra\Command\Trait\FormattingTrait;
use Tcrawf\Zebra\Command\Trait\UnreadableFramesTrait;
use Tcrawf\Zebra\EntityKey\EntitySource;
use Tcrawf\Zebra\Frame\FrameDuration;
use Tcrawf\Zebra\Frame\FrameInterface;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\IssueKey\IssueKeyExtractor;
use Tcrawf\Zebra\Role\Role;
use Tcrawf\Zebra\Role\RoleInterface;
use Tcrawf\Zebra\Timesheet\LocalTimesheetRepositoryInterface;
use Tcrawf\Zebra\Timesheet\TimesheetDateHelper;
use Tcrawf\Zebra\Timesheet\TimesheetFactory;
use Tcrawf\Zebra\Timesheet\TimesheetInterface;
use Tcrawf\Zebra\Timesheet\UnknownActivity;

class TimesheetFromFramesCommand extends Command
{
    use UnreadableFramesTrait;
    use FormattingTrait;

    public function __construct(
        private readonly FrameRepositoryInterface $frameRepository,
        private readonly LocalTimesheetRepositoryInterface $timesheetRepository
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('timesheet:from-frames')
            ->setDescription('Create timesheet entries from aggregated frames for a given day')
            ->addOption(
                'date',
                'd',
                InputOption::VALUE_OPTIONAL,
                'Date for the timesheets (YYYY-MM-DD format, defaults to today)',
                null
            )
            ->addOption(
                'yesterday',
                null,
                InputOption::VALUE_NONE,
                'Create timesheets for yesterday'
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Show what would be created without actually creating timesheets'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // Parse date using centralized helper (defaults to today)
        try {
            $date = TimesheetDateHelper::parseDateInput($input);
        } catch (\InvalidArgumentException $e) {
            $io->error(PlainText::removeControlSequences($e->getMessage()));
            return Command::FAILURE;
        }

        $dryRun = $input->getOption('dry-run') === true;

        try {
            // Get frames for the day
            // Convert Europe/Zurich date to UTC for frame queries (frames use UTC)
            $zurichDate = $date->copy()->setTimezone('Europe/Zurich');
            $dayStart = $zurichDate->copy()->startOfDay()->utc();
            $dayEnd = $zurichDate->copy()->endOfDay()->utc();

            $frames = $this->frameRepository->filter(
                [],
                [],
                [],
                [],
                $dayStart,
                $dayEnd,
                true // include partial frames
            );
            $this->warnAboutUnreadableFrames($this->frameRepository, $output);

            if (empty($frames)) {
                $io->info("No frames found for {$date->format('Y-m-d')}");
                return Command::SUCCESS;
            }

            // Filter out active frames (they don't have a duration)
            $completedFrames = array_filter($frames, static fn($frame) => !$frame->isActive());

            if (empty($completedFrames)) {
                $dateStr = $date->format('Y-m-d');
                $io->info("No completed frames found for {$dateStr}");
                return Command::SUCCESS;
            }

            // Filter to only Zebra activities (timesheets can only be created for Zebra activities)
            // Frames that only touch the day, i.e. that end at midnight, have no time on it
            $zebraFrames = array_values(array_filter(
                $completedFrames,
                static fn($frame) => $frame->activityKey->source === EntitySource::Zebra
                    && FrameDuration::within($frame, $dayStart, $dayEnd) !== null
            ));

            if (empty($zebraFrames)) {
                $dateStr = $date->format('Y-m-d');
                $io->info("No Zebra activity frames found for {$dateStr}");
                return Command::SUCCESS;
            }

            // Sort frames by start time for consistent aggregation
            usort($zebraFrames, static fn($a, $b) => $a->startTime->timestamp <=> $b->startTime->timestamp);

            $createdTimesheets = $this->createTimesheets($zebraFrames, $date, $dryRun, $io);

            if ($dryRun) {
                $io->note('Dry run mode - no timesheets were actually created');
            } else {
                $count = count($createdTimesheets);
                $dateStr = $date->format('Y-m-d');
                $io->success(sprintf('Created %d timesheet(s) for %s', $count, $dateStr));
            }

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error(PlainText::removeControlSequences('An error occurred: ' . $e->getMessage()));
            return Command::FAILURE;
        }
    }

    /**
     * Create or extend the timesheets of a day.
     *
     * @param array<FrameInterface> $frames Frames with time on the day, sorted by start time
     * @param CarbonInterface $date
     * @param bool $dryRun
     * @param SymfonyStyle $io
     * @return array<TimesheetInterface> Created and updated timesheets
     */
    private function createTimesheets(array $frames, CarbonInterface $date, bool $dryRun, SymfonyStyle $io): array
    {
        $changedTimesheets = [];

        // Timesheets of any date that already use these frames, by UUID
        $existingTimesheets = [];
        $frameUuids = array_map(static fn($frame) => $frame->uuid, $frames);
        foreach ($this->timesheetRepository->getByFrameUuids($frameUuids) as $timesheet) {
            $existingTimesheets[$timesheet->uuid] = $timesheet;
        }

        // Timesheets that contain the time of a frame on this day, by frame UUID
        $usedFrames = [];
        foreach ($frames as $frame) {
            $timesheetUuids = $this->findTimesheetsOfDay($frame, $existingTimesheets, $date);
            if ($timesheetUuids !== []) {
                $usedFrames[$frame->uuid] = $timesheetUuids;
            }
        }

        foreach ($this->groupFrames($this->selectBillableFrames($frames, $date, $io)) as $groupFrames) {
            $newFrames = array_values(array_filter(
                $groupFrames,
                static fn($frame) => !isset($usedFrames[$frame->uuid])
            ));
            $groupTimesheets = array_map(
                static fn(string $uuid) => $existingTimesheets[$uuid],
                array_unique(array_merge(...array_map(
                    static fn($frame) => $usedFrames[$frame->uuid] ?? [],
                    $groupFrames
                )))
            );

            if ($newFrames === []) {
                $this->reportUsedFrames($groupFrames, $groupTimesheets, $date, $io);
                continue;
            }

            // Frames of another role, or of a timesheet that was moved to another day, need a timesheet of their own
            $matchingTimesheet = array_find(
                $groupTimesheets,
                static fn(TimesheetInterface $timesheet): bool => $timesheet->date->isSameDay($date)
                    && $timesheet->roleId === $newFrames[0]->roleId
                    && $timesheet->individualAction === $newFrames[0]->isIndividual
            );

            try {
                if ($matchingTimesheet !== null) {
                    $timesheet = $this->addFrames($matchingTimesheet, $newFrames, $frames, $date);
                    $existingTimesheets[$timesheet->uuid] = $timesheet;
                } else {
                    $timesheet = TimesheetFactory::create(
                        $newFrames[0]->activity,
                        $this->buildDescription($newFrames),
                        null, // No client description from frames
                        (float) $this->calculateHours($newFrames, $date),
                        $date,
                        $this->getRole($newFrames[0]),
                        $newFrames[0]->isIndividual,
                        array_map(static fn($frame) => $frame->uuid, $newFrames),
                        uuid: $this->timesheetRepository->allocateUnusedUuid()
                    );
                }

                if (!$dryRun) {
                    $matchingTimesheet !== null
                        ? $this->timesheetRepository->update($timesheet)
                        : $this->timesheetRepository->save($timesheet);
                }
                $changedTimesheets[$timesheet->uuid] = $timesheet;
                $this->displayTimesheet($io, $timesheet, count($newFrames), $matchingTimesheet !== null, $dryRun);
            } catch (\Exception $e) {
                $io->warning(PlainText::removeControlSequences(sprintf(
                    'Failed to create timesheet for %s: %s',
                    $newFrames[0]->activity->name,
                    $e->getMessage()
                )));
            }
        }

        foreach ($existingTimesheets as $timesheet) {
            if ($timesheet->date->isSameDay($date)) {
                $this->checkTimesheet($timesheet, $frames, $date, $io);
                continue;
            }
            $this->reportOtherDay(
                $timesheet,
                array_keys(array_filter(
                    $usedFrames,
                    static fn(array $timesheetUuids): bool => in_array($timesheet->uuid, $timesheetUuids, true)
                )),
                $date,
                $io
            );
        }

        return array_values($changedTimesheets);
    }

    /**
     * Check whether a timesheet names issues, but none of those of a frame. A description without any issue key was
     * written by hand and tells nothing.
     */
    private static function hasOtherIssueKeys(TimesheetInterface $timesheet, FrameInterface $frame): bool
    {
        $issueKeys = IssueKeyExtractor::extract($timesheet->description);

        return $issueKeys !== []
            && $frame->issueKeys !== []
            && array_intersect($issueKeys, $frame->issueKeys) === [];
    }

    /**
     * Leave out frames that cannot be billed, and say so.
     *
     * @param array<FrameInterface> $frames
     * @return array<FrameInterface>
     */
    private function selectBillableFrames(array $frames, CarbonInterface $date, SymfonyStyle $io): array
    {
        $billableFrames = [];
        $emptyFrameUuids = [];
        foreach ($frames as $frame) {
            if ($this->getSeconds($frame, $date) === 0) {
                $emptyFrameUuids[] = $frame->uuid;
            } elseif (UnknownActivity::is($frame->activity)) {
                $io->warning(sprintf(
                    'Skipped frame %s: its activity (ID %s) does not exist in the project data. ' .
                    'Run "zebra refresh", or choose another activity with "zebra edit %1$s".',
                    $frame->uuid,
                    $frame->activityKey->toString()
                ));
            } else {
                $billableFrames[] = $frame;
            }
        }

        if ($emptyFrameUuids !== []) {
            $io->note(sprintf('Skipped frames without any time: %s', implode(', ', $emptyFrameUuids)));
        }

        return $billableFrames;
    }

    /**
     * Group frames that belong into the same timesheet: same activity, issue keys in any order, and role.
     *
     * @param array<FrameInterface> $frames
     * @return list<non-empty-list<FrameInterface>> Sorted by activity name and first issue key
     */
    private function groupFrames(array $frames, bool $isRoleRelevant = true): array
    {
        $groups = [];
        foreach ($frames as $frame) {
            $issueKeys = $frame->issueKeys;
            sort($issueKeys);
            $role = $frame->isIndividual ? 'individual' : $frame->roleId;
            $key = json_encode([$frame->activityKey->toString(), $issueKeys, $isRoleRelevant ? $role : null]);
            $groups[$key][] = $frame;
        }

        usort($groups, static function (array $a, array $b): int {
            $getIssueKey = static fn(array $frames): ?string => $frames[0]->issueKeys === []
                ? null
                : min($frames[0]->issueKeys);

            return strcasecmp($a[0]->activity->name, $b[0]->activity->name)
                ?: ($getIssueKey($a) === null) <=> ($getIssueKey($b) === null)
                ?: strcasecmp($getIssueKey($a) ?? '', $getIssueKey($b) ?? '');
        });

        return $groups;
    }

    /**
     * Find the timesheets that contain the time of a frame on the given day.
     *
     * A frame over midnight belongs to one timesheet for each day. A timesheet can also have been moved to another
     * day, so its hours tell which part of the frame it contains.
     *
     * @param FrameInterface $frame
     * @param array<string, TimesheetInterface> $timesheets By UUID
     * @param CarbonInterface $date
     * @return list<string> UUIDs
     */
    private function findTimesheetsOfDay(FrameInterface $frame, array $timesheets, CarbonInterface $date): array
    {
        $timesheets = array_filter(
            $timesheets,
            static fn(TimesheetInterface $timesheet): bool => in_array($frame->uuid, $timesheet->frameUuids, true)
        );
        $frameDates = $this->getDates($frame);
        if (count($frameDates) < 2) {
            return array_keys($timesheets);
        }

        $timesheetsOfDay = array_filter(
            $timesheets,
            static fn(TimesheetInterface $timesheet): bool => $timesheet->date->isSameDay($date)
        );

        return $timesheetsOfDay !== []
            ? array_keys($timesheetsOfDay)
            : array_keys($this->assignDates($timesheets, $frameDates), $date->format('Y-m-d'), true);
    }

    /**
     * Assign each timesheet of a frame over midnight to the day whose time it contains.
     *
     * @param array<string, TimesheetInterface> $timesheets By UUID
     * @param list<CarbonInterface> $frameDates
     * @return array<string, string> Dates by the UUID of the timesheet
     */
    private function assignDates(array $timesheets, array $frameDates): array
    {
        $hasHours = fn(TimesheetInterface $timesheet, CarbonInterface $date): bool =>
            $this->hasHoursOfDay($timesheet, $this->loadFrames($timesheet), $date);
        $isOwnDate = static fn(TimesheetInterface $timesheet, CarbonInterface $date): bool =>
            $timesheet->date->isSameDay($date);

        // From the most to the least certain sign
        $rules = [
            static fn(TimesheetInterface $timesheet, CarbonInterface $date): bool =>
                $isOwnDate($timesheet, $date) && $hasHours($timesheet, $date),
            $hasHours,
            $isOwnDate,
            static fn(): bool => true,
        ];

        $assignedDates = [];
        foreach ($rules as $rule) {
            foreach (array_diff_key($timesheets, $assignedDates) as $uuid => $timesheet) {
                foreach ($frameDates as $frameDate) {
                    $dateKey = $frameDate->format('Y-m-d');
                    if (!in_array($dateKey, $assignedDates, true) && $rule($timesheet, $frameDate)) {
                        $assignedDates[$uuid] = $dateKey;
                        break;
                    }
                }
            }
        }

        return $assignedDates;
    }

    /**
     * Get the days on which a frame has time.
     *
     * @return list<CarbonInterface>
     */
    private function getDates(FrameInterface $frame): array
    {
        $dates = [];
        $date = $frame->startTime->setTimezone('Europe/Zurich')->startOfDay();
        while ($frame->stopTime !== null && $date->lt($frame->stopTime)) {
            $dates[] = $date->copy();
            $date = $date->copy()->addDay();
        }

        return $dates;
    }

    /**
     * Load the frames of a timesheet that still exist.
     *
     * @return list<FrameInterface>
     */
    private function loadFrames(TimesheetInterface $timesheet): array
    {
        return array_values(array_filter(array_map(
            fn(string $uuid): ?FrameInterface => $this->frameRepository->get($uuid),
            $timesheet->frameUuids
        )));
    }

    /**
     * @param array<FrameInterface> $frames
     */
    private function hasHoursOfDay(TimesheetInterface $timesheet, array $frames, CarbonInterface $date): bool
    {
        return array_any(
            [true, false],
            fn(bool $isRoleRelevant): bool => abs(
                ($this->calculateHours($frames, $date, $isRoleRelevant) ?? -1.0) - $timesheet->time
            ) < 0.001
        );
    }

    /**
     * Create the version of a timesheet with additional frames. Hours and description only follow the frames if they
     * have not been changed by hand.
     *
     * @param TimesheetInterface $timesheet
     * @param array<FrameInterface> $newFrames
     * @param array<FrameInterface> $dayFrames All frames of the day
     * @param CarbonInterface $date
     */
    private function addFrames(
        TimesheetInterface $timesheet,
        array $newFrames,
        array $dayFrames,
        CarbonInterface $date
    ): TimesheetInterface {
        $frameUuids = array_merge($timesheet->frameUuids, array_map(static fn($frame) => $frame->uuid, $newFrames));
        $previousFrames = $this->selectFrames($timesheet->frameUuids, $dayFrames);
        $allFrames = $this->selectFrames($frameUuids, $dayFrames);

        $time = $timesheet->time;
        $areFramesComplete = count($previousFrames) === count(array_unique($timesheet->frameUuids));
        if ($areFramesComplete && $this->hasHoursOfDay($timesheet, $previousFrames, $date)) {
            // Timesheets of older versions can contain several roles, their hours were rounded only once
            $isRoleRelevant = abs($this->calculateHours($previousFrames, $date) - $time) < 0.001;
            $time = (float) $this->calculateHours($allFrames, $date, $isRoleRelevant);
        }

        $description = $timesheet->description === $this->buildDescription($previousFrames)
            ? $this->buildDescription($allFrames)
            : $timesheet->description;

        if ($time === $timesheet->time && $description === $timesheet->description) {
            // Zebra does not know the frames, so there is nothing to push
            return TimesheetFactory::withFrames($timesheet, $frameUuids);
        }

        return TimesheetFactory::change(
            $timesheet,
            $timesheet->activity,
            $description,
            $timesheet->clientDescription,
            $time,
            $timesheet->date,
            $timesheet->role,
            $timesheet->individualAction,
            $frameUuids,
            $timesheet->doNotSync
        );
    }

    private function displayTimesheet(
        SymfonyStyle $io,
        TimesheetInterface $timesheet,
        int $frameCount,
        bool $isUpdate,
        bool $dryRun
    ): void {
        $label = match (true) {
            $isUpdate => $dryRun ? 'Would update timesheet' : 'Updated timesheet',
            default => $dryRun ? 'Would create' : 'Created',
        };
        $frames = sprintf('%d frame%s', $frameCount, $frameCount !== 1 ? 's' : '');

        $io->writeln(sprintf(
            '<info>%s:</info> %s - %s - %.2f hours - %s (%s)',
            $label,
            PlainText::format($timesheet->activity->name),
            PlainText::format($timesheet->description),
            $timesheet->time,
            PlainText::format(
                $timesheet->individualAction ? 'Individual' : ($timesheet->role->name ?? 'No role')
            ),
            $isUpdate
                ? sprintf('%s %s, UUID: %s', $dryRun ? 'adding' : 'added', $frames, $timesheet->uuid)
                : $frames
        ));
    }

    /**
     * Explain why no timesheet is created for a group of frames.
     *
     * @param non-empty-list<FrameInterface> $frames
     * @param array<TimesheetInterface> $timesheets The timesheets that contain the frames
     */
    private function reportUsedFrames(array $frames, array $timesheets, CarbonInterface $date, SymfonyStyle $io): void
    {
        $io->note(PlainText::removeControlSequences(sprintf(
            'Skipping duplicate timesheet: %s - %s - %.2f hours (%d frame%s) (all frames already exist in UUID: %s)',
            $frames[0]->activity->name,
            $this->buildDescription($frames),
            $this->calculateHours($frames, $date),
            count($frames),
            count($frames) !== 1 ? 's' : '',
            implode(', ', array_map(static fn($timesheet) => $timesheet->uuid, $timesheets))
        )));
    }

    /**
     * Report frames whose time is already in a timesheet of another day.
     *
     * @param array<string> $frameUuids
     */
    private function reportOtherDay(
        TimesheetInterface $timesheet,
        array $frameUuids,
        CarbonInterface $date,
        SymfonyStyle $io
    ): void {
        if ($frameUuids === []) {
            return;
        }

        $io->warning(sprintf(
            'Frames of this day are already in timesheet %1$s of %2$s (%3$.2f hours): %4$s. ' .
            'They are not billed again. If the timesheet belongs to this day, run: ' .
            'zebra timesheet:edit %1$s --date %5$s',
            $timesheet->uuid,
            $timesheet->date->format('Y-m-d'),
            $timesheet->time,
            implode(', ', $frameUuids),
            $date->format('Y-m-d')
        ));
    }

    /**
     * Report what does not fit between a timesheet and its frames. Nothing is changed, because the timesheet may
     * have been changed by hand on purpose.
     *
     * @param array<FrameInterface> $dayFrames All frames of the day
     */
    private function checkTimesheet(
        TimesheetInterface $timesheet,
        array $dayFrames,
        CarbonInterface $date,
        SymfonyStyle $io
    ): void {
        $frames = $this->selectFrames($timesheet->frameUuids, $dayFrames);

        $hours = $this->calculateHours($frames, $date) ?? 0.0;
        if (count($frames) !== count(array_unique($timesheet->frameUuids))) {
            $io->warning(sprintf(
                'The time of timesheet %1$s was not changed (%2$.2f hours), because it also refers to frames ' .
                'that do not exist on this day. Check it, and change it with: ' .
                'zebra timesheet:edit %1$s --time <hours>',
                $timesheet->uuid,
                $timesheet->time
            ));
        } elseif (!$this->hasHoursOfDay($timesheet, $frames, $date)) {
            $io->warning(sprintf(
                'Timesheet %1$s has %2$.2f hours, but its frames add up to %3$.2f hours. ' .
                'The time was not changed. To use the time of the frames, run: ' .
                'zebra timesheet:edit %1$s --time %3$.2f',
                $timesheet->uuid,
                $timesheet->time,
                $hours
            ));
        }

        $otherFrames = array_filter(
            $frames,
            static fn(FrameInterface $frame): bool => $frame->roleId !== $timesheet->roleId
                || $frame->isIndividual !== $timesheet->individualAction
                || $frame->activityKey->toString() !== $timesheet->activityKey->toString()
                || self::hasOtherIssueKeys($timesheet, $frame)
        );
        if ($otherFrames !== []) {
            $io->warning(PlainText::removeControlSequences(sprintf(
                'Timesheet %s is booked on %s, %s, but these frames have another activity, role or issue: %s. ' .
                'They are not billed again. Check the timesheet.',
                $timesheet->uuid,
                $timesheet->activity->name,
                $timesheet->individualAction ? 'Individual' : ($timesheet->role->name ?? 'No role'),
                implode(', ', array_map(static fn($frame) => $frame->uuid, $otherFrames))
            )));
        }
    }

    /**
     * Convert seconds to billable hours in steps of 0.25 (15 minutes).
     *
     * - Times <= 0.25h: round up to 0.25h (minimum billable time)
     * - Times > 0.25h: round to nearest 0.25h (standard rounding)
     * - Times > 0.25h with activity alias starting with underscore: round DOWN to nearest 0.25h
     */
    private function roundToBillableHours(int $seconds, ActivityInterface $activity): float
    {
        $hours = $seconds / 3600;

        if ($hours <= 0.25) {
            return 0.25;
        }

        return str_starts_with($activity->alias ?? '', '_')
            ? floor($hours / 0.25) * 0.25
            : round($hours * 4) / 4;
    }

    /**
     * Build the timesheet description from the frame descriptions.
     *
     * @param array<FrameInterface> $frames
     */
    private function buildDescription(array $frames): string
    {
        $descriptions = array_filter(
            array_map(static fn($frame) => $frame->description, $frames),
            static fn(string $description): bool => $description !== ''
        );
        $description = implode(' ', $this->deduplicateDescriptions($descriptions));

        return trim($description) === '' ? 'Time entry' : $description;
    }

    /**
     * Select frames by their UUIDs.
     *
     * @param array<string> $frameUuids
     * @param array<FrameInterface> $frames
     * @return list<FrameInterface>
     */
    private function selectFrames(array $frameUuids, array $frames): array
    {
        return array_values(array_filter(
            $frames,
            static fn($frame) => in_array($frame->uuid, $frameUuids, true)
        ));
    }

    /**
     * Calculate the billable hours of frames on a day. Each group is rounded on its own, as merged timesheets
     * consist of several groups.
     *
     * @param array<FrameInterface> $frames
     * @return float|null Null if the frames have no time on that day
     */
    private function calculateHours(array $frames, CarbonInterface $date, bool $isRoleRelevant = true): ?float
    {
        $hours = null;
        foreach ($this->groupFrames($frames, $isRoleRelevant) as $groupFrames) {
            $seconds = array_sum(array_map(
                fn(FrameInterface $frame): int => $this->getSeconds($frame, $date),
                $groupFrames
            ));
            if ($seconds > 0) {
                $hours += $this->roundToBillableHours($seconds, $groupFrames[0]->activity);
            }
        }

        return $hours;
    }

    private function getSeconds(FrameInterface $frame, CarbonInterface $date): int
    {
        $day = $date->copy()->setTimezone('Europe/Zurich');

        return FrameDuration::within($frame, $day->copy()->startOfDay(), $day->copy()->endOfDay()) ?? 0;
    }

    /**
     * The role of a frame cannot be loaded anymore if the user has lost it, but its time still needs a timesheet.
     */
    private function getRole(FrameInterface $frame): ?RoleInterface
    {
        try {
            return $frame->role;
        } catch (\RuntimeException) {
            return $frame->roleId === null ? null : new Role($frame->roleId, null, "Role {$frame->roleId}");
        }
    }
}
