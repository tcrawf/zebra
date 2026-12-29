<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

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
use Tcrawf\Zebra\Timesheet\TimesheetDateHelper;
use Tcrawf\Zebra\Timesheet\TimesheetInterface;
use Tcrawf\Zebra\Timesheet\TimesheetPushResult;
use Tcrawf\Zebra\Timesheet\TimesheetResolver;
use Tcrawf\Zebra\Timesheet\TimesheetSyncServiceInterface;
use Tcrawf\Zebra\Timesheet\TimesheetSyncState;
use Tcrawf\Zebra\Timesheet\ZebraTimesheetRepositoryInterface;

class TimesheetPushCommand extends Command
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
            ->setName('timesheet:push')
            ->setDescription('Push local timesheets to Zebra')
            ->addArgument(
                'uuid',
                InputArgument::OPTIONAL,
                'UUID, its first characters, or a position such as 1 (default: push all timesheets of the date)'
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
                'Push timesheets for yesterday (ignored if UUID is provided)'
            )
            ->addOption(
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Skip confirmation prompts (entries that were changed in Zebra are not overwritten)'
            )
            ->addOption(
                'overwrite',
                null,
                InputOption::VALUE_NONE,
                'Also overwrite entries that were changed in Zebra since the last push or pull'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $force = $input->getOption('force') === true;
        $isInteractive = $input->isInteractive();
        $overwrite = $input->getOption('overwrite') === true;

        $identifier = $input->getArgument('uuid');
        try {
            if ($identifier !== null) {
                $timesheet = (new TimesheetResolver($this->localRepository))->resolve($identifier);
                $timesheets = [$timesheet];
            } else {
                $date = TimesheetDateHelper::parseDateInput($input);
                $timesheets = $this->localRepository->getByDateRange($date, $date);
            }
        } catch (\InvalidArgumentException $e) {
            $io->error(PlainText::removeControlSequences($e->getMessage()));
            return Command::FAILURE;
        }

        if ($identifier === null) {
            $dateStr = TimesheetDateHelper::formatDateForStorage($date);
            if ($timesheets === []) {
                $io->info("No local timesheets found for {$dateStr}");
                return Command::SUCCESS;
            }

            $timesheets = array_values(array_filter(
                $timesheets,
                static fn(TimesheetInterface $timesheet): bool => !$timesheet->doNotSync
            ));
            if ($timesheets === []) {
                $io->info("No syncable timesheets found for {$dateStr} (all are flagged as doNotSync)");
                return Command::SUCCESS;
            }

            if (!$force && !$input->isInteractive()) {
                $io->error(
                    'Pushing multiple timesheets requires confirmation. ' .
                    'Use --force flag for non-interactive mode.'
                );
                return Command::FAILURE;
            }
        } elseif ($timesheets[0]->doNotSync) {
            $io->writeln(sprintf(
                '<comment>Skipped timesheet %s: flagged as doNotSync</comment>',
                $timesheets[0]->uuid
            ));
            $io->info('Skipped 1 timesheet(s)');
            return Command::SUCCESS;
        }

        [$states, $errors] = $this->loadStates($timesheets);

        $isAnythingToDo = $errors !== [] || array_any(
            $timesheets,
            static fn(TimesheetInterface $timesheet): bool =>
                ($states[$timesheet->uuid] ?? null) !== TimesheetSyncState::UpToDate
        );
        if ($identifier === null && !$force && $isAnythingToDo) {
            $this->displayTimesheetSummary($io, $timesheets, $states, $errors);
            $confirmationMode = $this->promptForConfirmationMode($io);

            // Symfony takes the default answer if the input ends, that is no consent to change entries in Zebra
            if (!$input->isInteractive()) {
                $io->error('Nothing was pushed, because the question got no answer. Use --force to skip questions.');
                return Command::FAILURE;
            }

            if ($confirmationMode === 'abort') {
                $io->info('Push cancelled.');
                return Command::SUCCESS;
            }
        }
        $isConfirmed = $force || ($confirmationMode ?? null) === 'confirm_all';

        $counts = ['pushed' => 0, 'upToDate' => 0, 'skipped' => 0, 'conflict' => 0, 'incomplete' => 0, 'failed' => 0];
        foreach ($timesheets as $timesheet) {
            try {
                if (isset($errors[$timesheet->uuid])) {
                    throw new \RuntimeException($errors[$timesheet->uuid]);
                }
                $state = $states[$timesheet->uuid] ?? null;
                if ($state === TimesheetSyncState::UpToDate) {
                    $counts['upToDate']++;
                    continue;
                }

                $isConflict = $state === TimesheetSyncState::RemoteChanged || $state === TimesheetSyncState::Conflict;
                if ($isConflict && !$overwrite) {
                    if (!$this->confirmConflict($io, $timesheet, $state, $input->isInteractive() && !$force)) {
                        $counts['conflict']++;
                        continue;
                    }
                } elseif (!$isConfirmed) {
                    if (!$isInteractive) {
                        $io->error(
                            'Pushing a timesheet requires confirmation. Use --force flag for non-interactive mode.'
                        );
                        return Command::FAILURE;
                    }
                    if (!$io->confirm($this->buildQuestion($timesheet, $isConflict), false)) {
                        // The input ended, so that nobody declined
                        if (!$input->isInteractive()) {
                            throw new \RuntimeException('The question got no answer. Use --force to skip questions.');
                        }
                        $counts['skipped']++;
                        continue;
                    }
                }

                // Updates are confirmed above
                $result = $this->syncService->pushLocalToZebra(
                    $timesheet,
                    $timesheet->zebraId === null ? null : static fn(): bool => true
                );
                if ($result === null) {
                    $counts['skipped']++;
                    continue;
                }
                $this->displayResult($io, $result, $timesheet->zebraId === null);
                $counts[$result->differences === [] ? 'pushed' : 'incomplete']++;
            } catch (\Exception $e) {
                $counts['failed']++;
                $io->error(PlainText::removeControlSequences(sprintf(
                    'Failed to push timesheet %s: %s',
                    $timesheet->uuid,
                    $e->getMessage()
                )));
            }
        }

        return $this->displayTotals($io, $counts);
    }

    /**
     * Find out which timesheets were changed locally or in Zebra since the last synchronisation.
     *
     * @param array<TimesheetInterface> $timesheets
     * @return array{array<string, TimesheetSyncState>, array<string, string>} States of the timesheets that exist in
     *     Zebra, and reasons why a state is unknown, both by UUID
     */
    private function loadStates(array $timesheets): array
    {
        $syncedTimesheets = array_values(array_filter(
            $timesheets,
            static fn(TimesheetInterface $timesheet): bool => $timesheet->zebraId !== null
        ));

        $remoteTimesheets = [];
        $skipped = [];
        $states = [];
        $errors = [];

        // One request for the day instead of one for each timesheet
        if (count($syncedTimesheets) > 1) {
            try {
                $date = $syncedTimesheets[0]->date;
                $list = $this->zebraRepository->fetchByDateRange($date, $date);
            } catch (\Exception $e) {
                foreach ($syncedTimesheets as $timesheet) {
                    $errors[$timesheet->uuid] = $e->getMessage();
                }
                return [$states, $errors];
            }
            $skipped = $list->skipped;
            foreach ($list->timesheets as $remoteTimesheet) {
                $remoteTimesheets[$remoteTimesheet->zebraId] = $remoteTimesheet;
            }
        }

        foreach ($syncedTimesheets as $timesheet) {
            $zebraId = $timesheet->zebraId;
            try {
                if (isset($skipped[$zebraId])) {
                    throw new \RuntimeException("The entry with ID {$zebraId} cannot be read: {$skipped[$zebraId]}");
                }
                // An entry that is on another day in Zebra is not in the list
                $remoteTimesheet = $remoteTimesheets[$zebraId] ?? $this->zebraRepository->getByZebraId($zebraId);
                if ($remoteTimesheet === null) {
                    throw new \RuntimeException(sprintf(
                        'The entry with ID %d does not exist in Zebra anymore. ' .
                        'To delete the local timesheet as well, run: zebra timesheet:pull %s --force',
                        $zebraId,
                        $timesheet->uuid
                    ));
                }

                $states[$timesheet->uuid] = TimesheetSyncState::determine($timesheet, $remoteTimesheet);
                if ($states[$timesheet->uuid] === TimesheetSyncState::UpToDate) {
                    $this->syncService->confirmUpToDate($timesheet, $remoteTimesheet);
                }
            } catch (\Exception $e) {
                $errors[$timesheet->uuid] = $e->getMessage();
            }
        }

        return [$states, $errors];
    }

    /**
     * Report an entry that was changed in Zebra, and ask whether to overwrite it.
     */
    private function confirmConflict(
        SymfonyStyle $io,
        TimesheetInterface $timesheet,
        TimesheetSyncState $state,
        bool $isQuestionAllowed
    ): bool {
        $io->warning(PlainText::removeControlSequences(sprintf(
            'Conflict: the entry with ID %d (%s, %s) %s.',
            $timesheet->zebraId,
            $timesheet->activity->name,
            $timesheet->date->format('Y-m-d'),
            match (true) {
                $timesheet->zebraUpdatedAt === null =>
                    'differs from Zebra, and it is unknown which side was changed since the last push or pull',
                $state === TimesheetSyncState::Conflict =>
                    'was changed in Zebra since the last push or pull, and the local timesheet was changed as well',
                default => 'was changed in Zebra since the last push or pull',
            }
        )));

        if ($isQuestionAllowed && $io->confirm('Overwrite the entry in Zebra with the local timesheet?', false)) {
            return true;
        }

        $io->writeln([
            sprintf('  Use the version of Zebra:  zebra timesheet:pull %s --force', $timesheet->uuid),
            sprintf('  Use the local version:     zebra timesheet:push %s --force --overwrite', $timesheet->uuid),
        ]);

        return false;
    }

    private function buildQuestion(TimesheetInterface $timesheet, bool $isConflict): string
    {
        $details = sprintf(
            'Activity: %s, Time: %.2f hours, Date: %s',
            PlainText::format($timesheet->activity->name),
            $timesheet->time,
            $timesheet->date->format('Y-m-d')
        );
        if ($timesheet->zebraId === null) {
            return "Create new timesheet in Zebra? {$details}";
        }

        return sprintf(
            'Update timesheet in Zebra? ID: %d, %s%s',
            $timesheet->zebraId,
            $details,
            $isConflict ? ' (WARNING: this overwrites a change that was made in Zebra!)' : ''
        );
    }

    private function displayResult(SymfonyStyle $io, TimesheetPushResult $result, bool $isNew): void
    {
        $zebraId = $result->timesheet->zebraId;

        if ($result->differences !== []) {
            $fields = [];
            foreach ($result->differences as $field => $value) {
                $fields[] = sprintf('%s (in Zebra: %s)', $field, $value);
            }
            $io->warning(PlainText::removeControlSequences(sprintf(
                'The timesheet was %s in Zebra (ID: %d), but Zebra did not accept every value. Different: %s. ' .
                'The local timesheet %s was kept and still counts as changed. ' .
                'Correct the entry in Zebra, or run "zebra timesheet:pull %4$s --force" to use the version of Zebra.',
                $isNew ? 'created' : 'updated',
                $zebraId,
                implode(', ', $fields),
                $result->timesheet->uuid
            )));
        } else {
            $io->writeln(sprintf(
                '<info>%s timesheet in Zebra (ID: %d)</info>',
                $isNew ? 'Created' : 'Updated',
                $zebraId
            ));
        }

        if ($result->isIndividualFlagLost) {
            $io->warning(sprintf(
                'Timesheet %s is an individual action, but Zebra does not show the entry with ID %d as individual. ' .
                'The flag cannot be sent to Zebra. Check the entry there.',
                $result->timesheet->uuid,
                $zebraId
            ));
        }
    }

    /**
     * @param array<string, int> $counts
     */
    private function displayTotals(SymfonyStyle $io, array $counts): int
    {
        $io->writeln('');
        if ($counts['pushed'] > 0) {
            $io->success(sprintf('Pushed %d timesheet(s)', $counts['pushed']));
        }
        if ($counts['upToDate'] > 0) {
            $io->info(sprintf('%d timesheet(s) already up to date', $counts['upToDate']));
        }
        if ($counts['skipped'] > 0) {
            $io->info(sprintf('Skipped %d timesheet(s)', $counts['skipped']));
        }
        if ($counts['incomplete'] > 0) {
            $io->error(sprintf('%d timesheet(s) differ from Zebra after the push', $counts['incomplete']));
        }
        if ($counts['conflict'] > 0) {
            $io->error(sprintf(
                'Did not push %d timesheet(s) that were changed in Zebra. Use "timesheet:pull --force" to take the ' .
                'version of Zebra, or "timesheet:push --overwrite" to replace it.',
                $counts['conflict']
            ));
        }
        if ($counts['failed'] > 0) {
            $io->error(sprintf('Failed to push %d timesheet(s)', $counts['failed']));
        }

        return $counts['incomplete'] + $counts['conflict'] + $counts['failed'] > 0
            ? Command::FAILURE
            : Command::SUCCESS;
    }

    /**
     * Display a summary table of timesheets to be pushed.
     *
     * @param SymfonyStyle $io
     * @param array<TimesheetInterface> $timesheets
     * @param array<string, TimesheetSyncState> $states By UUID
     * @param array<string, string> $errors By UUID
     * @return void
     */
    private function displayTimesheetSummary(SymfonyStyle $io, array $timesheets, array $states, array $errors): void
    {
        $io->writeln('');
        $io->section('Timesheets to be pushed:');

        $rows = [];
        foreach ($timesheets as $index => $timesheet) {
            $status = isset($errors[$timesheet->uuid]) ? 'Error' : match ($states[$timesheet->uuid] ?? null) {
                null => 'New',
                TimesheetSyncState::UpToDate => 'Up to date',
                TimesheetSyncState::LocalChanged => 'Update',
                TimesheetSyncState::RemoteChanged, TimesheetSyncState::Conflict => 'Conflict',
            };
            $rows[] = [
                $index + 1,
                $timesheet->uuid,
                PlainText::format($timesheet->activity->name),
                sprintf('%.2f', $timesheet->time),
                $timesheet->date->format('Y-m-d'),
                $status,
                $timesheet->zebraId ?? '-',
            ];
        }

        $io->table(
            ['#', 'UUID', 'Activity', 'Hours', 'Date', 'Status', 'Zebra ID'],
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
