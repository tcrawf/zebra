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
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Command\Autocompletion\TimesheetAutocompletion;
use Tcrawf\Zebra\Timesheet\LocalTimesheetRepositoryInterface;
use Tcrawf\Zebra\Timesheet\TimesheetFactory;

class TimesheetMergeCommand extends Command
{
    public function __construct(
        private readonly LocalTimesheetRepositoryInterface $timesheetRepository,
        private readonly TimesheetAutocompletion $timesheetAutocompletion
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('timesheet:merge')
            ->setDescription('Merge multiple timesheets into one')
            ->addArgument(
                'timesheets',
                InputArgument::IS_ARRAY | InputArgument::REQUIRED,
                'Timesheet UUIDs to merge (at least 2 required)'
            )
            ->addOption(
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Skip confirmation prompts'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $force = $input->getOption('force') === true;
        $isInteractive = $input->isInteractive();

        $uuidStrings = array_values(array_unique($input->getArgument('timesheets')));

        if (count($uuidStrings) < 2) {
            $io->error('At least 2 timesheet UUIDs are required for merging');
            return Command::FAILURE;
        }

        // Load all timesheets
        $timesheets = [];
        $notFound = [];

        foreach ($uuidStrings as $uuidString) {
            $timesheet = $this->timesheetRepository->get($uuidString);
            if ($timesheet === null) {
                $notFound[] = $uuidString;
            } else {
                $timesheets[] = $timesheet;
            }
        }

        if (!empty($notFound)) {
            $io->error(PlainText::removeControlSequences(
                'The following timesheets were not found: ' . implode(', ', $notFound)
            ));
            return Command::FAILURE;
        }

        // Validate all timesheets have the same date, the hours of one day must not move to another
        $firstDate = $timesheets[0]->date->format('Y-m-d');
        foreach ($timesheets as $timesheet) {
            if ($timesheet->date->format('Y-m-d') !== $firstDate) {
                $io->error(sprintf(
                    'Timesheet %s is on %s, but the first timesheet is on %s. Only timesheets of the same day can be ' .
                    'merged. To move one, use "timesheet:edit" with the option --date.',
                    $timesheet->uuid,
                    $timesheet->date->format('Y-m-d'),
                    $firstDate
                ));
                return Command::FAILURE;
            }
        }

        // Validate all timesheets have the same activity
        $firstActivityKey = $timesheets[0]->activity->entityKey->toString();
        foreach ($timesheets as $index => $timesheet) {
            if ($timesheet->activity->entityKey->toString() !== $firstActivityKey) {
                $io->error(
                    PlainText::removeControlSequences(sprintf(
                        'Timesheet %s has a different activity (%s) than the first timesheet (%s). ' .
                        'All timesheets must have the same activity to merge.',
                        $timesheet->uuid,
                        $timesheet->activity->name,
                        $timesheets[0]->activity->name
                    ))
                );
                return Command::FAILURE;
            }
        }

        // Validate all timesheets have the same role
        $firstRoleId = $timesheets[0]->roleId;
        foreach ($timesheets as $timesheet) {
            $roleId = $timesheet->roleId;
            if ($roleId !== $firstRoleId) {
                $io->error(
                    sprintf(
                        'Timesheet %s has a different role (%s) than the first timesheet (%s). ' .
                        'All timesheets must have the same role to merge.',
                        $timesheet->uuid,
                        $roleId !== null ? (string) $roleId : 'null',
                        $firstRoleId !== null ? (string) $firstRoleId : 'null'
                    )
                );
                return Command::FAILURE;
            }
        }

        // Validate all timesheets have the same type
        foreach ($timesheets as $timesheet) {
            if ($timesheet->individualAction !== $timesheets[0]->individualAction) {
                $io->error('Timesheets that are individual actions cannot be merged with other timesheets.');
                return Command::FAILURE;
            }
        }

        // Validate all timesheets have the same sync setting
        foreach ($timesheets as $timesheet) {
            if ($timesheet->doNotSync !== $timesheets[0]->doNotSync) {
                $io->error('Timesheets that are synced and timesheets marked as "do not sync" cannot be merged.');
                return Command::FAILURE;
            }
        }

        // If one timesheet exists in Zebra it is kept, so that the next push updates its entry.
        // Two entries in Zebra cannot be merged, one of them would remain and be billed twice.
        $syncedTimesheets = array_values(array_filter(
            $timesheets,
            static fn($timesheet) => $timesheet->zebraId !== null
        ));
        if (count($syncedTimesheets) > 1) {
            $io->error(
                'More than one of these timesheets exists in Zebra. Merging them would leave entries behind there. ' .
                'Edit one of them with "timesheet:edit" and delete the others with "timesheet:delete" instead.'
            );
            return Command::FAILURE;
        }
        $keptTimesheet = $syncedTimesheets[0] ?? $timesheets[0];

        // Display merge preview
        $io->writeln('<info>Timesheets to merge:</info>');
        $totalTime = 0.0;
        $descriptions = [];
        $allFrameUuids = [];

        foreach ($timesheets as $timesheet) {
            $io->writeln(sprintf(
                '  UUID: %s | Date: %s | Time: %.2f hours | Description: %s',
                $timesheet->uuid,
                $timesheet->date->format('Y-m-d'),
                $timesheet->time,
                PlainText::format($timesheet->description)
            ));
            $totalTime += $timesheet->time;
            $descriptions[] = $timesheet->description;
            $allFrameUuids = array_merge($allFrameUuids, $timesheet->frameUuids);
        }

        $io->writeln('');
        $io->writeln('<info>Merged timesheet will have:</info>');
        $io->writeln(sprintf('  Activity: %s', PlainText::format($timesheets[0]->activity->name)));
        $io->writeln(sprintf('  Role: %s', PlainText::format($timesheets[0]->role->name ?? 'Individual')));
        $io->writeln(sprintf('  Date: %s', $keptTimesheet->date->format('Y-m-d')));
        $io->writeln(sprintf('  Total Time: %.2f hours', $totalTime));
        $io->writeln(sprintf('  Combined Description: %s', PlainText::format(implode(' | ', $descriptions))));

        if ($keptTimesheet->zebraId !== null) {
            $io->note(sprintf(
                'Timesheet %s exists in Zebra (ID %d). Push the merged timesheet to update it there.',
                $keptTimesheet->uuid,
                $keptTimesheet->zebraId
            ));
        }

        $io->writeln('');

        // Confirm merge
        if (!$force) {
            if (!$isInteractive) {
                $io->error('Merge requires confirmation. Use --force flag for non-interactive mode.');
                return Command::FAILURE;
            }

            $confirmed = $io->confirm(
                'Are you sure you want to merge these timesheets?',
                false
            );

            // Symfony also switches interaction off when the input ends
            if (!$confirmed && !$input->isInteractive()) {
                $io->error('Nothing was merged, because the question got no answer. Use --force to skip it.');
                return Command::FAILURE;
            }

            if (!$confirmed) {
                $io->info('Merge cancelled.');
                return Command::SUCCESS;
            }
        }

        // Merge timesheets
        try {
            $mergedDescription = implode(' | ', $descriptions);

            // Combine client descriptions if they exist
            $clientDescriptions = [];
            foreach ($timesheets as $timesheet) {
                if ($timesheet->clientDescription !== null && trim($timesheet->clientDescription) !== '') {
                    $clientDescriptions[] = $timesheet->clientDescription;
                }
            }
            $mergedClientDescription = !empty($clientDescriptions) ? implode(' | ', $clientDescriptions) : null;

            // Validate total time is a multiple of 0.25
            $remainder = fmod($totalTime * 100, 25);
            if (abs($remainder) > 0.0001) {
                $io->error(
                    sprintf(
                        'Total time (%.2f hours) must be a multiple of 0.25. ' .
                        'The sum of the timesheets does not meet this requirement.',
                        $totalTime
                    )
                );
                return Command::FAILURE;
            }

            if ($totalTime <= 0) {
                $io->error('Total time must be positive');
                return Command::FAILURE;
            }

            // Remove duplicate frame UUIDs
            $uniqueFrameUuids = array_values(array_unique($allFrameUuids));

            // Create merged timesheet, it replaces the kept one
            $mergedTimesheet = TimesheetFactory::change(
                $keptTimesheet,
                $keptTimesheet->activity,
                $mergedDescription,
                $mergedClientDescription,
                $totalTime,
                $keptTimesheet->date,
                $keptTimesheet->role,
                $keptTimesheet->individualAction,
                $uniqueFrameUuids,
                $keptTimesheet->doNotSync
            );

            // Save the merged timesheet
            $this->timesheetRepository->save($mergedTimesheet);

            // Delete the other timesheets
            foreach ($timesheets as $timesheet) {
                if ($timesheet->uuid !== $keptTimesheet->uuid) {
                    $this->timesheetRepository->remove($timesheet->uuid);
                }
            }

            $io->success(
                sprintf(
                    'Successfully merged %d timesheets into %s',
                    count($timesheets),
                    $keptTimesheet->uuid
                )
            );

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error(PlainText::removeControlSequences('Failed to merge timesheets: ' . $e->getMessage()));
            return Command::FAILURE;
        }
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('timesheets')) {
            $this->timesheetAutocompletion->suggest($input, $suggestions);
        }
    }
}
