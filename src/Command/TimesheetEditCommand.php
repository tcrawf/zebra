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
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Activity\ActivityInterface;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Command\Autocompletion\TimesheetAutocompletion;
use Tcrawf\Zebra\Command\Trait\ActivityResolutionTrait;
use Tcrawf\Zebra\Editor\EditorException;
use Tcrawf\Zebra\Editor\ExternalEditor;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Role\RoleInterface;
use Tcrawf\Zebra\Timesheet\LocalTimesheetRepositoryInterface;
use Tcrawf\Zebra\Timesheet\TimesheetComparison;
use Tcrawf\Zebra\Timesheet\TimesheetDateHelper;
use Tcrawf\Zebra\Timesheet\TimesheetFactory;
use Tcrawf\Zebra\Timesheet\TimesheetHours;
use Tcrawf\Zebra\Timesheet\TimesheetInterface;
use Tcrawf\Zebra\Timesheet\TimesheetResolver;
use Tcrawf\Zebra\Timesheet\TimesheetSyncState;
use Tcrawf\Zebra\Timesheet\ZebraTimesheetRepositoryInterface;
use Tcrawf\Zebra\User\UserRepositoryInterface;

class TimesheetEditCommand extends Command
{
    use ActivityResolutionTrait;

    public function __construct(
        private readonly LocalTimesheetRepositoryInterface $timesheetRepository,
        private readonly ZebraTimesheetRepositoryInterface $zebraTimesheetRepository,
        private readonly ActivityRepositoryInterface $activityRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly TimesheetAutocompletion $timesheetAutocompletion,
        private readonly ProjectRepositoryInterface $projectRepository,
        private readonly ExternalEditor $externalEditor = new ExternalEditor()
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('timesheet:edit')
            ->setDescription('Edit a timesheet entry')
            ->addArgument('timesheet', InputArgument::OPTIONAL, 'Timesheet UUID, its start, or a position (-1)')
            ->addOption('editor', null, InputOption::VALUE_OPTIONAL, 'Editor command (default: $EDITOR or $VISUAL)')
            ->addOption('activity', 'a', InputOption::VALUE_REQUIRED, 'Activity alias or ID')
            ->addOption('description', 'd', InputOption::VALUE_REQUIRED, 'Description')
            ->addOption(
                'client-description',
                null,
                InputOption::VALUE_REQUIRED,
                'Client description (empty string to clear)'
            )
            ->addOption('time', 't', InputOption::VALUE_REQUIRED, 'Time in hours, e.g. 1.5 (0.25 increments)')
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'Date in Y-m-d format')
            ->addOption('individual', null, InputOption::VALUE_NONE, 'Set as individual action')
            ->addOption('no-individual', null, InputOption::VALUE_NONE, 'Set as non-individual')
            ->addOption('role', 'r', InputOption::VALUE_REQUIRED, 'Role ID')
            ->addOption('do-not-sync', null, InputOption::VALUE_NONE, 'Mark as do-not-sync')
            ->addOption('sync', null, InputOption::VALUE_NONE, 'Mark for sync (unset do-not-sync)')
            ->addOption('sync-remote', null, InputOption::VALUE_NONE, 'Pull latest from Zebra before editing')
            ->addOption(
                'no-sync-remote',
                null,
                InputOption::VALUE_NONE,
                'Skip pulling from Zebra, edit local version'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $timesheetIdentifier = $input->getArgument('timesheet');
        if ($timesheetIdentifier === null) {
            $io->writeln('<fg=red>No timesheet specified. Please provide a timesheet UUID.</fg=red>');
            return Command::FAILURE;
        }

        try {
            $timesheet = (new TimesheetResolver($this->timesheetRepository))->resolve($timesheetIdentifier);
        } catch (\InvalidArgumentException $e) {
            $io->writeln('<fg=red>' . PlainText::format($e->getMessage()) . '</fg=red>');
            return Command::FAILURE;
        }

        $hasEditingFlags = $input->getOption('activity') !== null
            || $input->getOption('description') !== null
            || $input->getOption('client-description') !== null
            || $input->getOption('time') !== null
            || $input->getOption('date') !== null
            || $input->getOption('individual')
            || $input->getOption('no-individual')
            || $input->getOption('role') !== null
            || $input->getOption('do-not-sync')
            || $input->getOption('sync');

        if ($hasEditingFlags) {
            return $this->executeWithFlags($input, $io, $timesheet);
        }

        // Check sync status before editing (interactive editor path)
        if ($timesheet->zebraId !== null) {
            $timesheet = $this->offerSync($timesheet, $io);
        }

        // Create JSON template
        $data = [
            'activity' => [
                'key' => [
                    'source' => $timesheet->activityKey->source->value,
                    'id' => $timesheet->activity->alias ?? $timesheet->activityKey->toString(),
                ],
            ],
            'description' => $timesheet->description,
            'clientDescription' => $timesheet->clientDescription,
            'time' => $timesheet->time,
            'date' => $timesheet->date->format('Y-m-d'),
            'isIndividual' => $timesheet->individualAction,
            'role_id' => $timesheet->roleId,
            'doNotSync' => $timesheet->doNotSync,
        ];

        $jsonTemplate = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        // Open in editor with retry loop
        $editor = $input->getOption('editor');
        $text = $jsonTemplate;

        while (true) {
            try {
                $editedJson = $this->externalEditor->edit($text, $editor);
            } catch (EditorException $e) {
                $io->error(PlainText::removeControlSequences($e->getMessage()));
                return Command::FAILURE;
            }

            // User made no changes
            if ($editedJson === $text) {
                $io->info('No changes made.');
                return Command::SUCCESS;
            }

            try {
                $editedData = json_decode($editedJson, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($editedData)) {
                    throw new \RuntimeException('The content must be a JSON object.');
                }

                // Get activity (use edited activity if provided, otherwise keep existing)
                $activity = $this->getEditedActivity($editedData, $timesheet, $data['activity']['key']['id']);

                // Get isIndividual flag
                $isIndividual = $timesheet->individualAction;
                if (isset($editedData['isIndividual'])) {
                    $isIndividual = $this->getBoolean($editedData, 'isIndividual');
                }

                // Get role
                $role = $timesheet->role;
                if (isset($editedData['role_id'])) {
                    if ($isIndividual) {
                        throw new \RuntimeException(
                            'Cannot set role_id for individual timesheets. Set isIndividual to false first.'
                        );
                    }
                    $roleId = $editedData['role_id'];
                    if (!is_int($roleId) && !(is_string($roleId) && ctype_digit($roleId))) {
                        throw new \RuntimeException('role_id must be a number.');
                    }
                    $newRole = $this->validateAndGetRole((int) $roleId, $timesheet, $io);
                    if ($newRole === null) {
                        throw new \RuntimeException('Invalid role ID.');
                    }
                    $role = $newRole;
                } elseif (array_key_exists('role_id', $editedData)) {
                    $role = null;
                }

                // Validate: if activity requires role and not individual, require role
                // Activities with roleRequired=false (like holidays) can have no role even if not individual
                if ($activity->roleRequired && !$isIndividual && $role === null) {
                    throw new \RuntimeException(
                        'Activity requires a role. Set role_id or set isIndividual to true.'
                    );
                }

                // Validate: if switching to individual, clear role
                if ($isIndividual && $role !== null) {
                    $role = null;
                }

                // Parse date
                if (!isset($editedData['date'])) {
                    throw new \RuntimeException('Date is required.');
                }
                $date = TimesheetDateHelper::parseDateString($this->getText($editedData, 'date'));

                // Validate time
                if (!isset($editedData['time'])) {
                    throw new \RuntimeException('Time is required.');
                }
                $time = TimesheetHours::parse($editedData['time']);

                // Get description
                $description = isset($editedData['description'])
                    ? $this->getText($editedData, 'description')
                    : $timesheet->description;
                if (trim($description) === '') {
                    throw new \RuntimeException('Description cannot be empty.');
                }

                // Get client description, null clears it like an empty text
                $clientDescription = $timesheet->clientDescription;
                if (array_key_exists('clientDescription', $editedData)) {
                    $clientDescription = $editedData['clientDescription'] === null
                        ? null
                        : $this->getText($editedData, 'clientDescription');
                }
                if (trim($clientDescription ?? '') === '') {
                    $clientDescription = null;
                }

                // Get doNotSync flag (use edited value if provided, otherwise keep existing)
                $doNotSync = $timesheet->doNotSync;
                if (isset($editedData['doNotSync'])) {
                    $doNotSync = $this->getBoolean($editedData, 'doNotSync');
                }

                // Recreate timesheet with edited data
                $updatedTimesheet = TimesheetFactory::change(
                    $timesheet,
                    $activity,
                    $description,
                    $clientDescription,
                    $time,
                    $date,
                    $role,
                    $isIndividual,
                    $timesheet->frameUuids,
                    $doNotSync
                );

                // Save the updated timesheet
                $this->timesheetRepository->save($updatedTimesheet);

                $io->writeln('<info>Timesheet updated successfully.</info>');

                return Command::SUCCESS;
            } catch (\Throwable $e) {
                // Whatever is wrong with the content, the user must get back to it
                $io->writeln(sprintf(
                    '<error>Error while parsing inputted values: %s%s</error>',
                    $e instanceof \JsonException ? 'Invalid JSON: ' : '',
                    PlainText::format($e->getMessage())
                ));
                $this->pauseForUser($input, $io);
                $text = $editedJson;
            }
        }
    }

    /**
     * Get the activity from the edited JSON.
     *
     * @param array<string, mixed> $editedData
     * @param TimesheetInterface $timesheet
     * @param string $currentIdentifier The identifier that the editor showed
     */
    private function getEditedActivity(
        array $editedData,
        TimesheetInterface $timesheet,
        string $currentIdentifier
    ): ActivityInterface {
        $key = $editedData['activity']['key'] ?? null;
        if ($key === null) {
            return $timesheet->activity;
        }

        $identifier = $key['id'] ?? null;
        if (!is_string($identifier) && !is_int($identifier)) {
            throw new \RuntimeException('The activity needs an alias or an ID.');
        }
        $identifier = (string) $identifier;
        if ($identifier === $currentIdentifier) {
            // An activity that does not exist anymore could not be found again
            return $timesheet->activity;
        }

        $activity = $this->activityRepository->getByAlias($identifier);
        if ($activity === null && ctype_digit($identifier)) {
            $activity = $this->activityRepository->get(EntityKey::zebra($identifier));
        }

        return $activity ?? throw new \RuntimeException("Activity with alias or ID '{$identifier}' not found.");
    }

    /**
     * @param array<string, mixed> $editedData
     */
    private function getText(array $editedData, string $field): string
    {
        return is_string($editedData[$field])
            ? $editedData[$field]
            : throw new \RuntimeException("{$field} must be a text.");
    }

    /**
     * @param array<string, mixed> $editedData
     */
    private function getBoolean(array $editedData, string $field): bool
    {
        return is_bool($editedData[$field])
            ? $editedData[$field]
            : throw new \RuntimeException("{$field} must be true or false.");
    }

    /**
     * Apply edits to a timesheet using CLI flags (non-interactive mode).
     *
     * @param InputInterface $input
     * @param SymfonyStyle $io
     * @param TimesheetInterface $timesheet
     * @return int Command exit code
     */
    private function executeWithFlags(
        InputInterface $input,
        SymfonyStyle $io,
        TimesheetInterface $timesheet
    ): int {
        // Handle sync-remote guard for synced timesheets
        if ($timesheet->zebraId !== null) {
            $syncRemote = $input->getOption('sync-remote');
            $noSyncRemote = $input->getOption('no-sync-remote');

            if ($syncRemote && $noSyncRemote) {
                $io->error('Cannot use --sync-remote and --no-sync-remote together.');
                return Command::FAILURE;
            }

            if (!$syncRemote && !$noSyncRemote) {
                $io->error(
                    'This timesheet has been synced to Zebra (ID: ' . $timesheet->zebraId . '). '
                    . 'You must specify --sync-remote or --no-sync-remote when using flags.'
                );
                return Command::FAILURE;
            }

            if ($syncRemote) {
                $timesheet = $this->syncFromZebra($timesheet, $io);
                if ($timesheet === null) {
                    return Command::FAILURE;
                }
            }
        }

        $activity = $timesheet->activity;
        $isIndividual = $timesheet->individualAction;
        $role = $timesheet->role;
        $description = $timesheet->description;
        $clientDescription = $timesheet->clientDescription;
        $time = $timesheet->time;
        $date = $timesheet->date;
        $doNotSync = $timesheet->doNotSync;

        // Resolve activity
        $activityIdentifier = $input->getOption('activity');
        if ($activityIdentifier !== null) {
            $newActivity = $this->resolveActivity($activityIdentifier, $io);
            if ($newActivity === null) {
                $io->error(PlainText::removeControlSequences("Activity '{$activityIdentifier}' not found."));
                return Command::FAILURE;
            }
            $activity = $newActivity;
            $isExactMatch = strcasecmp($activity->alias ?? '', $activityIdentifier) === 0
                || $activity->entityKey->toString() === $activityIdentifier;
            if (!$isExactMatch) {
                $io->note(PlainText::removeControlSequences(sprintf(
                    "'%s' is not an exact alias. Using activity %s (alias: %s, ID: %s).",
                    $activityIdentifier,
                    $activity->name,
                    $activity->alias ?? '-',
                    $activity->entityKey->toString()
                )));
            }
        }

        // Resolve description
        $descriptionOption = $input->getOption('description');
        if ($descriptionOption !== null) {
            if (empty(trim($descriptionOption))) {
                $io->error('Description cannot be empty.');
                return Command::FAILURE;
            }
            $description = $descriptionOption;
        }

        // Resolve client description (empty string clears it)
        $clientDescOption = $input->getOption('client-description');
        if ($clientDescOption !== null) {
            $clientDescription = trim($clientDescOption) === '' ? null : $clientDescOption;
        }

        // Resolve isIndividual
        if ($input->getOption('individual') && $input->getOption('no-individual')) {
            $io->error('Cannot use --individual and --no-individual together.');
            return Command::FAILURE;
        }
        if ($input->getOption('individual')) {
            $isIndividual = true;
        } elseif ($input->getOption('no-individual')) {
            $isIndividual = false;
        }

        // Resolve role
        $roleOption = $input->getOption('role');
        if ($roleOption !== null) {
            if ($isIndividual) {
                $io->error('Cannot set --role for individual timesheets. Remove --individual first.');
                return Command::FAILURE;
            }
            if (!ctype_digit($roleOption)) {
                $io->error('Role must be a numeric ID.');
                return Command::FAILURE;
            }
            $newRole = $this->validateAndGetRole((int) $roleOption, $timesheet, $io);
            if ($newRole === null) {
                return Command::FAILURE;
            }
            $role = $newRole;
        }

        // Clear role when switching to individual
        if ($isIndividual && $role !== null) {
            $role = null;
        }

        // Validate: activity requires role and not individual
        if ($activity->roleRequired && !$isIndividual && $role === null) {
            $io->error('Activity requires a role. Use --role or --individual.');
            return Command::FAILURE;
        }

        // Resolve time
        $timeOption = $input->getOption('time');
        if ($timeOption !== null) {
            try {
                $time = TimesheetHours::parse($timeOption);
            } catch (\InvalidArgumentException $e) {
                $io->error(PlainText::removeControlSequences($e->getMessage()));
                return Command::FAILURE;
            }
        }

        // Resolve date
        $dateOption = $input->getOption('date');
        if ($dateOption !== null) {
            try {
                $date = TimesheetDateHelper::parseDateString($dateOption);
            } catch (\InvalidArgumentException $e) {
                $io->error(PlainText::removeControlSequences($e->getMessage()));
                return Command::FAILURE;
            }
        }

        // Resolve doNotSync flags
        if ($input->getOption('do-not-sync') && $input->getOption('sync')) {
            $io->error('Cannot use --do-not-sync and --sync together.');
            return Command::FAILURE;
        }
        if ($input->getOption('do-not-sync')) {
            $doNotSync = true;
        } elseif ($input->getOption('sync')) {
            $doNotSync = false;
        }

        $updatedTimesheet = TimesheetFactory::change(
            $timesheet,
            $activity,
            $description,
            $clientDescription,
            $time,
            $date,
            $role,
            $isIndividual,
            $timesheet->frameUuids,
            $doNotSync
        );

        $this->timesheetRepository->save($updatedTimesheet);
        $io->writeln('<info>Timesheet updated successfully.</info>');
        return Command::SUCCESS;
    }

    /**
     * Pull latest timesheet data from Zebra for a synced timesheet. Local changes are not replaced.
     *
     * @param TimesheetInterface $timesheet
     * @param SymfonyStyle $io
     * @return TimesheetInterface|null The timesheet to edit, or null if both sides were changed
     */
    private function syncFromZebra(TimesheetInterface $timesheet, SymfonyStyle $io): ?TimesheetInterface
    {
        $remoteTimesheet = $this->fetchFromZebra($timesheet, $io);
        if ($remoteTimesheet === null) {
            return $timesheet;
        }

        $state = TimesheetSyncState::determine($timesheet, $remoteTimesheet);
        if ($state === TimesheetSyncState::Conflict) {
            $io->error(sprintf(
                'This timesheet was changed both locally and in Zebra. To use the version of Zebra, run ' .
                '"zebra timesheet:pull %s --force" first. To edit the local version, use --no-sync-remote.',
                $timesheet->uuid
            ));
            return null;
        }
        if ($state === TimesheetSyncState::LocalChanged) {
            $io->writeln('<comment>Zebra has no newer version. The local changes are kept.</comment>');
            return $timesheet;
        }

        $updatedTimesheet = TimesheetFactory::fromZebra($remoteTimesheet, $timesheet);
        $this->timesheetRepository->update($updatedTimesheet);
        $io->writeln('<info>Timesheet synced from Zebra.</info>');

        return $updatedTimesheet;
    }

    /**
     * Fetch the entry of a timesheet, or explain why the local version is used.
     */
    private function fetchFromZebra(TimesheetInterface $timesheet, SymfonyStyle $io): ?TimesheetInterface
    {
        try {
            $remoteTimesheet = $this->zebraTimesheetRepository->getByZebraId((int) $timesheet->zebraId);
        } catch (\Exception $e) {
            $io->warning(PlainText::removeControlSequences(
                'Failed to sync from Zebra: ' . $e->getMessage() . ' Proceeding with local version.'
            ));
            return null;
        }

        if ($remoteTimesheet === null) {
            $io->warning('The entry does not exist in Zebra anymore. Proceeding with local version.');
        }

        return $remoteTimesheet;
    }

    /**
     * Get activity repository instance (required by ActivityResolutionTrait).
     */
    protected function getActivityRepository(): ActivityRepositoryInterface
    {
        return $this->activityRepository;
    }

    /**
     * Get project repository instance (required by ActivityResolutionTrait).
     */
    protected function getProjectRepository(): ProjectRepositoryInterface
    {
        return $this->projectRepository;
    }

    /**
     * Ask whether to use the version of Zebra if the entry was changed there.
     *
     * @return TimesheetInterface The timesheet to edit
     */
    private function offerSync(TimesheetInterface $timesheet, SymfonyStyle $io): TimesheetInterface
    {
        $io->writeln('<comment>This timesheet has been synced to Zebra (ID: ' . $timesheet->zebraId . ').</comment>');
        $io->writeln('<comment>The remote record may have been updated. Checking for updates...</comment>');

        $remoteTimesheet = $this->fetchFromZebra($timesheet, $io);
        if ($remoteTimesheet === null) {
            return $timesheet;
        }

        $state = TimesheetSyncState::determine($timesheet, $remoteTimesheet);
        if ($state !== TimesheetSyncState::RemoteChanged && $state !== TimesheetSyncState::Conflict) {
            return $timesheet;
        }

        $io->writeln('');
        $io->writeln('The entry in Zebra was changed since the last push or pull. Different values in Zebra:');
        foreach (TimesheetComparison::getDifferences($timesheet, $remoteTimesheet) as $field => $value) {
            $io->writeln(sprintf('  %s: %s', $field, PlainText::format($value)));
        }
        if ($state === TimesheetSyncState::Conflict) {
            $io->writeln('The local timesheet may have changes as well. They are lost if you use the entry in Zebra.');
        }

        if (!$io->askQuestion(new ConfirmationQuestion('Use the entry in Zebra before editing? [y/N]: ', false))) {
            return $timesheet;
        }

        $updatedTimesheet = TimesheetFactory::fromZebra($remoteTimesheet, $timesheet);
        $this->timesheetRepository->update($updatedTimesheet);
        $io->success('Timesheet synced from Zebra. Proceeding with edit...');

        return $updatedTimesheet;
    }

    /**
     * Pause and wait for user to press Enter.
     *
     * @param InputInterface $input
     * @param SymfonyStyle $io
     * @return void
     */
    private function pauseForUser(InputInterface $input, SymfonyStyle $io): void
    {
        $io->writeln('<comment>Press Enter to continue editing...</comment>');
        // Only pause if input is interactive, STDIN is available, is a TTY, and not in test environment
        // This prevents hanging in non-interactive environments and tests
        // Check multiple conditions to ensure we don't block in test environments
        $phpunitRunning = getenv('PHPUNIT_RUNNING');
        $phpunitEnv = getenv('PHPUNIT');
        $isTestEnvironment = ($phpunitRunning !== false && $phpunitRunning !== '') ||
            ($phpunitEnv !== false && $phpunitEnv !== '') ||
            class_exists(\PHPUnit\Framework\TestCase::class, false);

        $shouldPause = $input->isInteractive() &&
            !$isTestEnvironment &&
            defined('STDIN') &&
            is_resource(STDIN) &&
            stream_isatty(STDIN);

        if ($shouldPause) {
            $line = fgets(STDIN);
            // Consume the input even if empty (user just pressed Enter)
            if ($line === false) {
                // STDIN was closed, continue without blocking
                return;
            }
        }
    }

    /**
     * Validate that the current user has the given role and return it. The timesheet can always keep its role.
     *
     * @param int $roleId
     * @param TimesheetInterface $timesheet
     * @param SymfonyStyle $io
     * @return RoleInterface|null
     */
    private function validateAndGetRole(
        int $roleId,
        TimesheetInterface $timesheet,
        SymfonyStyle $io
    ): ?RoleInterface {
        if ($roleId === $timesheet->roleId) {
            return $timesheet->role;
        }

        $user = $this->userRepository->getCurrentUser();
        if ($user === null) {
            $io->writeln(
                '<fg=red>No user ID found in config. Please run "zebra user --init" to set up a user.</fg=red>'
            );
            return null;
        }

        // Find the role in the user's roles
        foreach ($user->roles as $userRole) {
            if ($userRole->id === $roleId) {
                return $userRole;
            }
        }

        $io->writeln("<fg=red>Role with ID {$roleId} not found in current user's roles.</fg=red>");
        return null;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('timesheet')) {
            $this->timesheetAutocompletion->suggest($input, $suggestions);
        }
    }
}
