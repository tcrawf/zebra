<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Carbon\Carbon;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Command\Autocompletion\TimesheetAutocompletion;
use Tcrawf\Zebra\Command\Trait\ActivityResolutionTrait;
use Tcrawf\Zebra\Editor\EditorException;
use Tcrawf\Zebra\Editor\ExternalEditor;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Role\RoleInterface;
use Tcrawf\Zebra\Timesheet\LocalTimesheetRepositoryInterface;
use Tcrawf\Zebra\Timesheet\TimesheetFactory;
use Tcrawf\Zebra\Timesheet\TimesheetInterface;
use Tcrawf\Zebra\Timesheet\ZebraTimesheetRepositoryInterface;
use Tcrawf\Zebra\User\UserRepositoryInterface;
use Tcrawf\Zebra\Uuid\Uuid;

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
            ->addArgument('timesheet', InputArgument::OPTIONAL, 'Timesheet UUID')
            ->addOption('editor', null, InputOption::VALUE_OPTIONAL, 'Editor command (default: $EDITOR or $VISUAL)')
            ->addOption('activity', 'a', InputOption::VALUE_REQUIRED, 'Activity alias or ID')
            ->addOption('description', 'd', InputOption::VALUE_REQUIRED, 'Description')
            ->addOption(
                'client-description',
                null,
                InputOption::VALUE_REQUIRED,
                'Client description (empty string to clear)'
            )
            ->addOption('time', 't', InputOption::VALUE_REQUIRED, 'Time in hours (0.25 increments)')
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
        $timesheet = $this->resolveTimesheet($timesheetIdentifier, $io);

        if ($timesheet === null) {
            if ($timesheetIdentifier === null) {
                $io->writeln('<fg=red>No timesheet specified. Please provide a timesheet UUID.</fg=red>');
            } else {
                $io->writeln("<fg=red>Timesheet '{$timesheetIdentifier}' not found</fg=red>");
            }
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
            $shouldSync = $this->checkSyncStatus($timesheet, $io, $input);
            if ($shouldSync) {
                // User chose to sync, fetch from Zebra and update local
                try {
                    $remoteTimesheet = $this->zebraTimesheetRepository->getByZebraId($timesheet->zebraId);
                    if ($remoteTimesheet !== null) {
                        // Update local timesheet with remote data, preserving UUID, frameUuids, and doNotSync
                        $existingUuid = Uuid::fromHex($timesheet->uuid);
                        $updatedTimesheet = TimesheetFactory::create(
                            $remoteTimesheet->activity,
                            $remoteTimesheet->description,
                            $remoteTimesheet->clientDescription,
                            $remoteTimesheet->time,
                            $remoteTimesheet->date,
                            $remoteTimesheet->role,
                            $remoteTimesheet->individualAction,
                            $timesheet->frameUuids, // Preserve original frame UUIDs
                            $remoteTimesheet->zebraId,
                            $remoteTimesheet->updatedAt,
                            $existingUuid, // Preserve existing UUID to update, not create new
                            $timesheet->doNotSync // Preserve doNotSync flag
                        );

                        // Verify UUID was preserved
                        if ($updatedTimesheet->uuid !== $timesheet->uuid) {
                            throw new \RuntimeException(
                                sprintf(
                                    'UUID mismatch: expected %s, got %s. Cannot sync.',
                                    $timesheet->uuid,
                                    $updatedTimesheet->uuid
                                )
                            );
                        }

                        // Use update() to ensure we're updating the existing timesheet, not creating a new one
                        $this->timesheetRepository->update($updatedTimesheet);
                        $timesheet = $updatedTimesheet;
                        $io->success('Timesheet synced from Zebra. Proceeding with edit...');
                    }
                } catch (\Exception $e) {
                    $io->warning('Failed to sync from Zebra: ' . $e->getMessage());
                    $io->writeln('Proceeding with local version...');
                }
            }
        }

        // Create JSON template
        $data = [
            'activity' => [
                'key' => [
                    'source' => $timesheet->activity->entityKey->source->value,
                    'id' => $timesheet->activity->alias ?? $timesheet->activity->entityKey->toString(),
                ],
            ],
            'description' => $timesheet->description,
            'clientDescription' => $timesheet->clientDescription,
            'time' => $timesheet->time,
            'date' => $timesheet->date->format('Y-m-d'),
            'isIndividual' => $timesheet->individualAction,
            'role_id' => $timesheet->role !== null ? $timesheet->role->id : null,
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
                $io->error(PlainText::format($e->getMessage()));
                return Command::FAILURE;
            }

            // User made no changes
            if ($editedJson === $text) {
                $io->info('No changes made.');
                return Command::SUCCESS;
            }

            try {
                $editedData = json_decode($editedJson, true, 512, JSON_THROW_ON_ERROR);

                // Get activity (use edited activity if provided, otherwise keep existing)
                $activity = $timesheet->activity;
                if (isset($editedData['activity']) && isset($editedData['activity']['key'])) {
                    $identifier = $editedData['activity']['key']['id'];

                    // Try to resolve by alias first
                    $newActivity = $this->activityRepository->getByAlias($identifier);

                    if ($newActivity === null) {
                        // Not found by alias, try as ID
                        $source = \Tcrawf\Zebra\EntityKey\EntitySource::from($editedData['activity']['key']['source']);

                        if (ctype_digit($identifier)) {
                            // Numeric - try as Zebra ID
                            $entityKey = new EntityKey($source, (int) $identifier);
                            $newActivity = $this->activityRepository->get($entityKey);
                        } else {
                            // Try as UUID string for local activities
                            try {
                                $uuid = Uuid::fromHex($identifier);
                                $entityKey = new EntityKey($source, $uuid);
                                $newActivity = $this->activityRepository->get($entityKey);
                            } catch (\Exception $e) {
                                // Not a valid UUID, continue to error
                            }
                        }
                    }

                    if ($newActivity === null) {
                        throw new \RuntimeException(
                            "Activity with alias or ID '{$identifier}' not found."
                        );
                    }
                    $activity = $newActivity;
                }

                // Get isIndividual flag
                $isIndividual = $timesheet->individualAction;
                if (isset($editedData['isIndividual'])) {
                    $isIndividual = (bool) $editedData['isIndividual'];
                }

                // Get role
                $role = $timesheet->role;
                if (isset($editedData['role_id'])) {
                    if ($isIndividual) {
                        throw new \RuntimeException(
                            'Cannot set role_id for individual timesheets. Set isIndividual to false first.'
                        );
                    }
                    $newRole = $this->validateAndGetRole($editedData['role_id'], $io);
                    if ($newRole === null) {
                        throw new \RuntimeException('Invalid role ID.');
                    }
                    $role = $newRole;
                } elseif (array_key_exists('role_id', $editedData) && $editedData['role_id'] === null) {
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
                try {
                    // Parse date-only strings (Y-m-d format) as Europe/Zurich to match API timezone
                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $editedData['date'])) {
                        $date = Carbon::parse($editedData['date'], 'Europe/Zurich')->startOfDay();
                    } else {
                        // For other formats, parse in local timezone then convert to Europe/Zurich
                        $localTimezone = date_default_timezone_get();
                        $localParsed = Carbon::parse($editedData['date'], $localTimezone);
                        $date = $localParsed->setTimezone('Europe/Zurich')->startOfDay();
                    }
                } catch (\Exception $e) {
                    throw new \RuntimeException("Invalid date format: {$editedData['date']}. Use YYYY-MM-DD format.");
                }

                // Validate time
                if (!isset($editedData['time']) || !is_numeric($editedData['time'])) {
                    throw new \RuntimeException('Time is required and must be numeric.');
                }
                $time = (float) $editedData['time'];

                // Validate time is a multiple of 0.25
                $remainder = fmod($time * 100, 25);
                if (abs($remainder) > 0.0001) {
                    throw new \RuntimeException("Time must be a multiple of 0.25, got: {$time}");
                }

                if ($time <= 0) {
                    throw new \RuntimeException("Time must be positive, got: {$time}");
                }

                // Get description
                $description = $editedData['description'] ?? $timesheet->description;
                if (empty(trim($description))) {
                    throw new \RuntimeException('Description cannot be empty.');
                }

                // Get client description
                $clientDescription = $editedData['clientDescription'] ?? $timesheet->clientDescription;
                if ($clientDescription !== null && empty(trim($clientDescription))) {
                    $clientDescription = null;
                }

                // Preserve UUID, frameUuids, zebraId, and updatedAt
                $uuid = Uuid::fromHex($timesheet->uuid);
                $frameUuids = $timesheet->frameUuids;
                $zebraId = $timesheet->zebraId;
                $updatedAt = $timesheet->updatedAt;

                // Get doNotSync flag (use edited value if provided, otherwise keep existing)
                $doNotSync = $timesheet->doNotSync;
                if (isset($editedData['doNotSync'])) {
                    $doNotSync = (bool) $editedData['doNotSync'];
                }

                // Recreate timesheet with edited data
                $updatedTimesheet = TimesheetFactory::create(
                    $activity,
                    $description,
                    $clientDescription,
                    $time,
                    $date,
                    $role,
                    $isIndividual,
                    $frameUuids,
                    $zebraId,
                    $updatedAt,
                    $uuid,
                    $doNotSync
                );

                // Save the updated timesheet
                $this->timesheetRepository->save($updatedTimesheet);

                $io->writeln('<info>Timesheet updated successfully.</info>');

                return Command::SUCCESS;
            } catch (\JsonException $e) {
                $io->writeln(
                    '<error>Error while parsing inputted values: Invalid JSON: ' . $e->getMessage() . '</error>'
                );
                $this->pauseForUser($input, $io);
                $text = $editedJson;
            } catch (\RuntimeException $e) {
                $io->writeln('<error>Error while parsing inputted values: ' . $e->getMessage() . '</error>');
                $this->pauseForUser($input, $io);
                $text = $editedJson;
            } catch (\Exception $e) {
                $io->writeln('<error>Error while parsing inputted values: ' . $e->getMessage() . '</error>');
                $this->pauseForUser($input, $io);
                $text = $editedJson;
            }
        }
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
                $io->error("Activity '{$activityIdentifier}' not found.");
                return Command::FAILURE;
            }
            $activity = $newActivity;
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
            $clientDescription = $clientDescOption === '' ? null : $clientDescOption;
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
            $newRole = $this->validateAndGetRole((int) $roleOption, $io);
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
            if (!is_numeric($timeOption)) {
                $io->error("Time must be numeric, got: {$timeOption}");
                return Command::FAILURE;
            }
            $time = (float) $timeOption;

            $remainder = fmod($time * 100, 25);
            if (abs($remainder) > 0.0001) {
                $io->error("Time must be a multiple of 0.25, got: {$time}");
                return Command::FAILURE;
            }
            if ($time <= 0) {
                $io->error("Time must be positive, got: {$time}");
                return Command::FAILURE;
            }
        }

        // Resolve date
        $dateOption = $input->getOption('date');
        if ($dateOption !== null) {
            try {
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateOption)) {
                    $date = Carbon::parse($dateOption, 'Europe/Zurich')->startOfDay();
                } else {
                    $localTimezone = date_default_timezone_get();
                    $localParsed = Carbon::parse($dateOption, $localTimezone);
                    $date = $localParsed->setTimezone('Europe/Zurich')->startOfDay();
                }
            } catch (\Exception $e) {
                $io->error("Invalid date format: {$dateOption}. Use YYYY-MM-DD format.");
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

        // Preserve UUID, frameUuids, zebraId, and updatedAt
        $uuid = Uuid::fromHex($timesheet->uuid);
        $frameUuids = $timesheet->frameUuids;
        $zebraId = $timesheet->zebraId;
        $updatedAt = $timesheet->updatedAt;

        $updatedTimesheet = TimesheetFactory::create(
            $activity,
            $description,
            $clientDescription,
            $time,
            $date,
            $role,
            $isIndividual,
            $frameUuids,
            $zebraId,
            $updatedAt,
            $uuid,
            $doNotSync
        );

        $this->timesheetRepository->save($updatedTimesheet);
        $io->writeln('<info>Timesheet updated successfully.</info>');
        return Command::SUCCESS;
    }

    /**
     * Pull latest timesheet data from Zebra for a synced timesheet.
     *
     * @param TimesheetInterface $timesheet
     * @param SymfonyStyle $io
     * @return TimesheetInterface The updated timesheet (or original on failure)
     */
    private function syncFromZebra(TimesheetInterface $timesheet, SymfonyStyle $io): TimesheetInterface
    {
        try {
            $remoteTimesheet = $this->zebraTimesheetRepository->getByZebraId($timesheet->zebraId);
            if ($remoteTimesheet !== null) {
                $existingUuid = Uuid::fromHex($timesheet->uuid);
                $updatedTimesheet = TimesheetFactory::create(
                    $remoteTimesheet->activity,
                    $remoteTimesheet->description,
                    $remoteTimesheet->clientDescription,
                    $remoteTimesheet->time,
                    $remoteTimesheet->date,
                    $remoteTimesheet->role,
                    $remoteTimesheet->individualAction,
                    $timesheet->frameUuids,
                    $remoteTimesheet->zebraId,
                    $remoteTimesheet->updatedAt,
                    $existingUuid,
                    $timesheet->doNotSync
                );

                $this->timesheetRepository->update($updatedTimesheet);
                $io->writeln('<info>Timesheet synced from Zebra.</info>');
                return $updatedTimesheet;
            }
        } catch (\Exception $e) {
            $io->warning('Failed to sync from Zebra: ' . $e->getMessage());
            $io->writeln('Proceeding with local version...');
        }
        return $timesheet;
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
     * Resolve a timesheet by UUID.
     *
     * @param string|null $identifier Timesheet UUID
     * @return TimesheetInterface|null
     */
    private function resolveTimesheet(?string $identifier, SymfonyStyle $io): ?TimesheetInterface
    {
        if ($identifier === null) {
            return null;
        }

        return $this->timesheetRepository->get($identifier);
    }

    /**
     * Check sync status and prompt user if remote is newer.
     *
     * @param TimesheetInterface $timesheet
     * @param SymfonyStyle $io
     * @param InputInterface $input
     * @return bool True if user wants to sync from Zebra
     */
    private function checkSyncStatus(TimesheetInterface $timesheet, SymfonyStyle $io, InputInterface $input): bool
    {
        $io->writeln('<comment>This timesheet has been synced to Zebra (ID: ' . $timesheet->zebraId . ').</comment>');
        $io->writeln('<comment>The remote record may have been updated. Checking for updates...</comment>');

        try {
            // Fetch remote timesheet
            $remoteTimesheet = $this->zebraTimesheetRepository->getByZebraId($timesheet->zebraId);
            if ($remoteTimesheet === null) {
                $io->warning('Could not fetch timesheet from Zebra. Proceeding with local version.');
                return false;
            }

            // Get remote modified date (modified or lu_date) - both are in Europe/Zurich timezone
            // Parse from API response directly to ensure we get the raw date string
            // Note: fetchRawApiData returns the 'data' part of the API response, not the full response
            $apiData = $this->zebraTimesheetRepository->fetchRawApiData($timesheet->zebraId);

            // Check if we have valid data
            if (empty($apiData)) {
                $io->error('Invalid API response structure. Cannot determine remote modification date.');
                if (!$input->isInteractive()) {
                    return false;
                }
                $question = new ConfirmationQuestion(
                    'Proceed with local version anyway? [y/N]: ',
                    false
                );
                return !$io->askQuestion($question);
            }

            // fetchRawApiData returns the data part directly, so access fields at top level
            $remoteModifiedStr = $apiData['modified'] ?? $apiData['lu_date'] ?? null;

            if ($remoteModifiedStr === null || empty($remoteModifiedStr)) {
                $io->error('Could not determine remote modification date from API response.');
                $io->writeln('API response keys: ' . implode(', ', array_keys($apiData)));
                if (!$input->isInteractive()) {
                    return false;
                }
                $question = new ConfirmationQuestion(
                    'Proceed with local version anyway? [y/N]: ',
                    false
                );
                return !$io->askQuestion($question);
            }

            // Parse remote date from Europe/Zurich timezone and convert to UTC
            try {
                $remoteModified = Carbon::parse($remoteModifiedStr, 'Europe/Zurich')->utc();
            } catch (\Exception $e) {
                $io->error(sprintf(
                    'Failed to parse remote modification date "%s": %s',
                    $remoteModifiedStr,
                    $e->getMessage()
                ));
                if (!$input->isInteractive()) {
                    return false;
                }
                $question = new ConfirmationQuestion(
                    'Proceed with local version anyway? [y/N]: ',
                    false
                );
                return !$io->askQuestion($question);
            }

            // Compare with local updatedAt (already in UTC)
            $localUpdatedAt = $timesheet->updatedAt;

            if ($remoteModified->gt($localUpdatedAt)) {
                $io->writeln('');
                $io->writeln('<warning>The remote timesheet is newer than your local version.</warning>');
                $io->writeln(sprintf(
                    '  Local:  %s',
                    $localUpdatedAt->format('Y-m-d H:i:s T')
                ));
                $io->writeln(sprintf(
                    '  Remote: %s (converted from Europe/Zurich)',
                    $remoteModified->format('Y-m-d H:i:s T')
                ));
                $io->writeln('');

                $question = new ConfirmationQuestion(
                    'Would you like to sync the data from Zebra before editing? [y/N]: ',
                    false
                );

                return $io->askQuestion($question);
            }

            // Remote is not newer, proceed with local version
            return false;
        } catch (\Exception $e) {
            $io->warning('Error checking sync status: ' . $e->getMessage());
            $io->writeln('Proceeding with local version...');
            return false;
        }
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
     * Validate that the current user has the given role and return it.
     *
     * @param int $roleId
     * @param SymfonyStyle $io
     * @return RoleInterface|null
     */
    private function validateAndGetRole(int $roleId, SymfonyStyle $io): ?RoleInterface
    {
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
