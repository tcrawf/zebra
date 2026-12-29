<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Carbon\CarbonInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Command\Autocompletion\TimesheetAutocompletion;
use Tcrawf\Zebra\Timesheet\LocalTimesheetRepositoryInterface;
use Tcrawf\Zebra\Timesheet\TimesheetComparison;
use Tcrawf\Zebra\Timesheet\TimesheetDateHelper;
use Tcrawf\Zebra\Timesheet\TimesheetInterface;
use Tcrawf\Zebra\Timesheet\TimesheetResolver;
use Tcrawf\Zebra\Timesheet\TimesheetSyncServiceInterface;
use Tcrawf\Zebra\Timesheet\TimesheetSyncState;
use Tcrawf\Zebra\Timesheet\ZebraTimesheetList;
use Tcrawf\Zebra\Timesheet\ZebraTimesheetRepositoryInterface;

class TimesheetPullCommand extends Command
{
    public function __construct(
        private readonly LocalTimesheetRepositoryInterface $localRepository,
        private readonly ZebraTimesheetRepositoryInterface $zebraRepository,
        private readonly TimesheetSyncServiceInterface $syncService,
        private readonly TimesheetAutocompletion $timesheetAutocompletion
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('timesheet:pull')
            ->setDescription('Pull timesheets from Zebra to local storage')
            ->addArgument(
                'uuid',
                InputArgument::OPTIONAL,
                'UUID, its first characters, or a position such as 1 (default: pull all timesheets of the date)'
            )
            ->addOption(
                'date',
                'd',
                InputOption::VALUE_OPTIONAL,
                'Date for the timesheets (YYYY-MM-DD format, defaults to today, ignored if UUID is provided)',
                null
            )
            ->addOption(
                'yesterday',
                null,
                InputOption::VALUE_NONE,
                'Pull timesheets for yesterday (ignored if UUID is provided)'
            )
            ->addOption(
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Skip confirmation prompts and replace local changes with the version of Zebra'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $force = $input->getOption('force') === true;
        $identifier = $input->getArgument('uuid');

        try {
            return $identifier !== null
                ? $this->pullTimesheet($io, $identifier, $force, $input->isInteractive())
                : $this->pullDate($io, TimesheetDateHelper::parseDateInput($input), $force, $input->isInteractive());
        } catch (\Exception $e) {
            $io->error(PlainText::removeControlSequences($e->getMessage()));
            return Command::FAILURE;
        }
    }

    private function pullTimesheet(SymfonyStyle $io, string $identifier, bool $force, bool $isInteractive): int
    {
        $localTimesheet = (new TimesheetResolver($this->localRepository))->resolve($identifier);
        if ($localTimesheet->zebraId === null) {
            throw new \RuntimeException(
                "Timesheet '{$localTimesheet->uuid}' is not synced to Zebra (no zebraId). Cannot pull."
            );
        }

        $remoteTimesheet = $this->zebraRepository->getByZebraId($localTimesheet->zebraId);
        if ($remoteTimesheet === null) {
            return $this->handleDeletedEntry($io, $localTimesheet, $force, $isInteractive);
        }

        $counts = $this->pullEntries(
            $io,
            [$remoteTimesheet],
            [$localTimesheet->zebraId => $localTimesheet],
            $force,
            false,
            $isInteractive
        );

        $io->writeln('');
        if ($counts['pulled'] > 0) {
            $io->success(sprintf('Pulled timesheet (Zebra ID: %d)', $localTimesheet->zebraId));
        } elseif ($counts['upToDate'] > 0) {
            $io->info('Timesheet is already up to date');
        }

        return $counts['conflict'] + $counts['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    private function handleDeletedEntry(
        SymfonyStyle $io,
        TimesheetInterface $localTimesheet,
        bool $force,
        bool $isInteractive
    ): int {
        $io->warning(sprintf(
            'Timesheet with Zebra ID %d was deleted on the remote server.',
            $localTimesheet->zebraId
        ));

        if (!$force && !$isInteractive) {
            $io->note('Local timesheet will be kept. Use --force to delete it as well.');
            return Command::SUCCESS;
        }

        if (!$force && !$io->confirm('Do you want to delete the local timesheet as well?', false)) {
            $io->info('Local timesheet kept.');
            return Command::SUCCESS;
        }

        $this->localRepository->remove($localTimesheet->uuid);
        $io->success('Local timesheet deleted.');

        return Command::SUCCESS;
    }

    private function pullDate(SymfonyStyle $io, CarbonInterface $date, bool $force, bool $isInteractive): int
    {
        $list = $this->zebraRepository->fetchByDateRange($date, $date);
        $localTimesheets = [];
        foreach ($list->timesheets as $remoteTimesheet) {
            $localTimesheet = $this->localRepository->getByZebraId((int) $remoteTimesheet->zebraId);
            if ($localTimesheet !== null) {
                $localTimesheets[$remoteTimesheet->zebraId] = $localTimesheet;
            }
        }

        $isPullable = array_any(
            $list->timesheets,
            static function (TimesheetInterface $remote) use ($localTimesheets): bool {
                $local = $localTimesheets[$remote->zebraId] ?? null;
                return $local === null
                    || TimesheetSyncState::determine($local, $remote) !== TimesheetSyncState::UpToDate;
            }
        );
        $askEach = false;
        if ($isPullable && !$force && $isInteractive) {
            $this->displayTimesheetSummary($io, $list->timesheets, $localTimesheets);
            $confirmationMode = $this->promptForConfirmationMode($io);

            if ($confirmationMode === 'abort') {
                $io->info('Pull cancelled.');
                return Command::SUCCESS;
            }
            $askEach = $confirmationMode === 'confirm_each';
        }

        $counts = $this->pullEntries($io, $list->timesheets, $localTimesheets, $force, $askEach, $askEach);

        $io->writeln('');
        if ($counts['pulled'] > 0) {
            $io->success(sprintf('Pulled %d timesheet(s)', $counts['pulled']));
        } elseif ($list->timesheets === [] && $list->skipped === []) {
            $io->info('No remote timesheets found for ' . TimesheetDateHelper::formatDateForStorage($date));
        } elseif ($counts['upToDate'] === count($list->timesheets)) {
            $io->info('No timesheets were pulled (all are already up to date)');
        }
        if ($counts['skipped'] > 0) {
            $io->info(sprintf('Skipped %d timesheet(s)', $counts['skipped']));
        }
        $this->displaySkippedEntries($io, $list);
        $this->displayMissingEntries($io, $list, $date);
        if ($counts['conflict'] > 0) {
            $io->error(sprintf(
                '%d timesheet(s) have conflicting changes in Zebra. The local versions were kept.',
                $counts['conflict']
            ));
        }

        return $counts['conflict'] + $counts['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Store entries of Zebra locally. Local changes are only replaced if that is forced or confirmed.
     *
     * @param SymfonyStyle $io
     * @param array<TimesheetInterface> $remoteTimesheets
     * @param array<int, TimesheetInterface> $localTimesheets Linked local timesheets by Zebra ID
     * @param bool $force
     * @param bool $askEach Whether to ask before a timesheet is added or updated
     * @param bool $askConflicts Whether to ask which version to use if both sides were changed
     * @return array<string, int> Number of entries by outcome
     */
    private function pullEntries(
        SymfonyStyle $io,
        array $remoteTimesheets,
        array $localTimesheets,
        bool $force,
        bool $askEach,
        bool $askConflicts
    ): array {
        $counts = ['pulled' => 0, 'upToDate' => 0, 'kept' => 0, 'skipped' => 0, 'conflict' => 0, 'failed' => 0];

        foreach ($remoteTimesheets as $remote) {
            $local = $localTimesheets[$remote->zebraId] ?? null;
            $state = $local === null ? null : TimesheetSyncState::determine($local, $remote);

            try {
                if (
                    $local !== null
                    && $state === TimesheetSyncState::UpToDate
                    && (!$force || TimesheetComparison::getDifferences($local, $remote) === [])
                ) {
                    $this->syncService->confirmUpToDate($local, $remote);
                    $counts['upToDate']++;
                    continue;
                }

                $isLocalChanged = $state === TimesheetSyncState::LocalChanged
                    || $state === TimesheetSyncState::Conflict;
                if ($local !== null && $isLocalChanged && !$force) {
                    if (!$this->confirmReplacement($io, $local, $remote, $state, $askConflicts)) {
                        $counts[$state === TimesheetSyncState::Conflict ? 'conflict' : 'kept']++;
                        continue;
                    }
                } elseif ($askEach && !$io->confirm($this->buildQuestion($local, $remote))) {
                    $counts['skipped']++;
                    continue;
                }

                $pulled = $this->syncService->pullFromZebra($remote, $local);
                $counts['pulled']++;
                if ($local?->individualAction === true && !$pulled->individualAction) {
                    $io->warning(sprintf(
                        'Timesheet %s was an individual action, but Zebra does not show the entry with ID %d as ' .
                        'individual. Check the entry there.',
                        $local->uuid,
                        $remote->zebraId
                    ));
                }
                if ($local !== null && $isLocalChanged) {
                    $io->writeln(sprintf(
                        '<comment>Replaced the local version of timesheet %s: %.2f hours, %s</comment>',
                        $local->uuid,
                        $local->time,
                        PlainText::format($local->description)
                    ));
                }
            } catch (\Exception $e) {
                $counts['failed']++;
                $io->error(PlainText::removeControlSequences(sprintf(
                    'Failed to pull the entry with ID %d: %s',
                    $remote->zebraId,
                    $e->getMessage()
                )));
            }
        }

        return $counts;
    }

    /**
     * Report a local timesheet with changes that are not in Zebra, and ask whether to replace it.
     */
    private function confirmReplacement(
        SymfonyStyle $io,
        TimesheetInterface $local,
        TimesheetInterface $remote,
        TimesheetSyncState $state,
        bool $isQuestionAllowed
    ): bool {
        $differences = [];
        foreach (TimesheetComparison::getDifferences($local, $remote) as $field => $value) {
            $differences[] = sprintf('%s (in Zebra: %s)', $field, $value);
        }

        if ($state === TimesheetSyncState::LocalChanged) {
            $io->writeln(sprintf(
                '<comment>Kept timesheet %s: it has local changes that were not pushed yet%s.</comment>',
                $local->uuid,
                $differences === [] ? '' : ': ' . PlainText::format(implode(', ', $differences))
            ));
            return false;
        }

        $io->warning(PlainText::removeControlSequences(sprintf(
            'Conflict: timesheet %s (Zebra ID: %d) %s. Different: %s.',
            $local->uuid,
            $local->zebraId,
            $local->zebraUpdatedAt === null
                ? 'differs from Zebra, and it is unknown which side was changed since the last push or pull'
                : 'was changed both locally and in Zebra',
            implode(', ', $differences)
        )));
        if ($isQuestionAllowed && $io->confirm('Replace the local timesheet with the version of Zebra?', false)) {
            return true;
        }

        $io->writeln([
            sprintf('  Use the version of Zebra:  zebra timesheet:pull %s --force', $local->uuid),
            sprintf('  Use the local version:     zebra timesheet:push %s --force --overwrite', $local->uuid),
        ]);

        return false;
    }

    private function buildQuestion(?TimesheetInterface $local, TimesheetInterface $remote): string
    {
        return sprintf(
            '%s? ID: %d, Activity: %s, Time: %.2f hours, Date: %s',
            $local === null ? 'Add timesheet' : 'Update timesheet',
            $remote->zebraId,
            PlainText::format($remote->activity->name),
            $remote->time,
            $remote->date->format('Y-m-d')
        );
    }

    private function displaySkippedEntries(SymfonyStyle $io, ZebraTimesheetList $list): void
    {
        if ($list->skipped === []) {
            return;
        }

        $lines = [];
        foreach ($list->skipped as $zebraId => $reason) {
            $lines[] = "ID {$zebraId}: {$reason}";
        }
        $io->warning(PlainText::removeControlSequences(sprintf(
            "Skipped %d %s of Zebra that cannot be read:\n%s",
            count($lines),
            count($lines) === 1 ? 'entry' : 'entries',
            implode("\n", $lines)
        )));
    }

    /**
     * Report local timesheets that should be in Zebra on this day but are not.
     */
    private function displayMissingEntries(SymfonyStyle $io, ZebraTimesheetList $list, CarbonInterface $date): void
    {
        $zebraIds = array_merge(
            array_map(static fn(TimesheetInterface $remote): ?int => $remote->zebraId, $list->timesheets),
            array_keys($list->skipped)
        );
        $lines = [];
        foreach ($this->localRepository->getByDateRange($date, $date) as $timesheet) {
            if ($timesheet->zebraId !== null && !in_array($timesheet->zebraId, $zebraIds, true)) {
                $lines[] = sprintf(
                    '%s (Zebra ID: %d), %.2f hours, %s',
                    $timesheet->uuid,
                    $timesheet->zebraId,
                    $timesheet->time,
                    $timesheet->description
                );
            }
        }

        if ($lines !== []) {
            $io->warning(PlainText::removeControlSequences(sprintf(
                "Zebra has no entry on this day for these local timesheets, they were deleted or moved:" .
                "\n%s\nCheck each of them with: zebra timesheet:pull <uuid>",
                implode("\n", $lines)
            )));
        }
    }

    /**
     * Display a summary table of timesheets to be pulled.
     *
     * @param SymfonyStyle $io
     * @param array<TimesheetInterface> $remoteTimesheets
     * @param array<int, TimesheetInterface> $localTimesheets Linked local timesheets by Zebra ID
     * @return void
     */
    private function displayTimesheetSummary(SymfonyStyle $io, array $remoteTimesheets, array $localTimesheets): void
    {
        $io->writeln('');
        $io->section('Timesheets to be pulled:');

        $rows = [];
        foreach ($remoteTimesheets as $index => $remote) {
            $local = $localTimesheets[$remote->zebraId] ?? null;
            $status = match ($local === null ? null : TimesheetSyncState::determine($local, $remote)) {
                null => 'New',
                TimesheetSyncState::UpToDate => 'Up to date',
                TimesheetSyncState::LocalChanged => 'Changed locally',
                TimesheetSyncState::RemoteChanged => 'Update',
                TimesheetSyncState::Conflict => 'Conflict',
            };

            $rows[] = [
                $index + 1,
                $remote->zebraId ?? '-',
                PlainText::format($remote->activity->name),
                sprintf('%.2f', $remote->time),
                $remote->date->format('Y-m-d'),
                $status,
            ];
        }

        $io->table(
            ['#', 'Zebra ID', 'Activity', 'Hours', 'Date', 'Status'],
            $rows
        );
    }

    /**
     * Prompt user to select confirmation mode.
     *
     * @param SymfonyStyle $io
     * @return string One of: 'confirm_all', 'confirm_each', 'abort'
     */
    private function promptForConfirmationMode(SymfonyStyle $io): string
    {
        $options = [
            'confirm_all' => 'Confirm all',
            'confirm_each' => 'Confirm each',
            'abort' => 'Abort',
        ];

        $question = new ChoiceQuestion(
            'How would you like to proceed?',
            array_values($options),
            0
        );
        $question->setErrorMessage('Invalid choice: %s');

        $selected = $io->askQuestion($question);

        // Find the key for the selected option
        foreach ($options as $key => $value) {
            if ($value === $selected) {
                return $key;
            }
        }

        return 'abort'; // Default to abort if something goes wrong
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('uuid')) {
            $this->timesheetAutocompletion->suggest($input, $suggestions);
        }
    }
}
