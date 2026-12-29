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
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Command\Autocompletion\FrameAutocompletion;
use Tcrawf\Zebra\Command\Trait\ActivityResolutionTrait;
use Tcrawf\Zebra\Editor\EditorException;
use Tcrawf\Zebra\Editor\ExternalEditor;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\EntityKey\EntitySource;
use Tcrawf\Zebra\Frame\FrameFactory;
use Tcrawf\Zebra\Frame\FrameInterface;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Role\RoleInterface;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;
use Tcrawf\Zebra\User\UserRepositoryInterface;
use Tcrawf\Zebra\Uuid\Uuid;

class EditCommand extends Command
{
    use ActivityResolutionTrait;

    public function __construct(
        private readonly FrameRepositoryInterface $frameRepository,
        private readonly TimezoneFormatter $timezoneFormatter,
        private readonly ActivityRepositoryInterface $activityRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly FrameAutocompletion $autocompletion,
        private readonly ProjectRepositoryInterface $projectRepository,
        private readonly ExternalEditor $externalEditor = new ExternalEditor()
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('edit')
            ->setDescription('Edit a frame')
            ->addArgument('frame', InputArgument::OPTIONAL, 'Frame UUID or index (-1 for last, -2 for second-to-last)')
            ->addOption('editor', null, InputOption::VALUE_OPTIONAL, 'Editor command (default: $EDITOR or $VISUAL)')
            ->addOption('start', null, InputOption::VALUE_REQUIRED, 'Start time in local timezone')
            ->addOption(
                'stop',
                null,
                InputOption::VALUE_REQUIRED,
                'Stop time in local timezone (empty to clear, only for the current frame)'
            )
            ->addOption('activity', 'a', InputOption::VALUE_REQUIRED, 'Activity alias or ID')
            ->addOption('description', 'd', InputOption::VALUE_REQUIRED, 'Description/notes')
            ->addOption('individual', null, InputOption::VALUE_NONE, 'Set frame as individual (no role)')
            ->addOption('no-individual', null, InputOption::VALUE_NONE, 'Set frame as non-individual (requires role)')
            ->addOption('role', 'r', InputOption::VALUE_REQUIRED, 'Role ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $frameIdentifier = $input->getArgument('frame');
        $frameResult = $this->resolveFrame($frameIdentifier);

        if ($frameResult === null) {
            if ($frameIdentifier === null) {
                $io->writeln('<fg=red>No frames found. Please create a frame first.</fg=red>');
            } else {
                $io->writeln("<fg=red>Frame '{$frameIdentifier}' not found</fg=red>");
            }
            return Command::FAILURE;
        }

        // frameResult is an array with 'frame' and 'isCurrent' keys
        $frame = $frameResult['frame'];
        $isCurrentFrame = $frameResult['isCurrent'];

        $hasEditingFlags = $input->getOption('start') !== null
            || $input->getOption('stop') !== null
            || $input->getOption('activity') !== null
            || $input->getOption('description') !== null
            || $input->getOption('individual')
            || $input->getOption('no-individual')
            || $input->getOption('role') !== null;

        if ($hasEditingFlags) {
            return $this->executeWithFlags($input, $io, $frame, $isCurrentFrame);
        }

        // Create JSON template in local timezone format (YYYY-MM-DD HH:mm:ss) like watson
        // Note: issue_keys are automatically extracted from description by FrameFactory
        $dateFormat = 'Y-m-d H:i:s'; // Matches watson's 'YYYY-MM-DD HH:mm:ss' format
        $localStart = $this->timezoneFormatter->toLocal($frame->startTime);

        // Use alias if available, otherwise use ID (user can enter either)
        $activityIdentifier = $frame->activity->alias ?? $frame->activityKey->toString();

        $data = [
            'start' => $localStart->format($dateFormat),
        ];

        // Add stop immediately after start (if not an active frame)
        if ($frame->stopTime !== null) {
            $localStop = $this->timezoneFormatter->toLocal($frame->stopTime);
            $data['stop'] = $localStop->format($dateFormat);
        }

        // Add remaining fields after start/stop
        $data['activity'] = [
            'key' => [
                'source' => $frame->activityKey->source->value,
                'id' => $activityIdentifier, // Can be alias or ID
            ],
        ];
        $data['description'] = $frame->description;
        $data['isIndividual'] = $frame->isIndividual;
        $data['role_id'] = $frame->role !== null ? $frame->role->id : null;

        $jsonTemplate = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        // Open in editor with retry loop (Watson-style)
        $editor = $input->getOption('editor');
        $text = $jsonTemplate; // Start with original template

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

                // Validate required fields
                if (!isset($editedData['start'])) {
                    throw new \RuntimeException('Edited frame must contain start key.');
                }

                // Get activity (use edited activity if provided, otherwise keep existing)
                // The 'id' field in activity.key can contain either an alias or an ID
                $activity = $frame->activity;
                if (isset($editedData['activity']) && isset($editedData['activity']['key'])) {
                    $identifier = $editedData['activity']['key']['id'];

                    // Try to resolve by alias first (searches both local and zebra)
                    $newActivity = $this->activityRepository->getByAlias($identifier);

                    if ($newActivity === null) {
                        // Not found by alias, try as ID
                        // Use the source from edited data to determine which repository to check
                        $source = EntitySource::from($editedData['activity']['key']['source']);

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

                // Get isIndividual flag (use edited value if provided, otherwise keep existing)
                $isIndividual = $frame->isIndividual;
                if (isset($editedData['isIndividual'])) {
                    $isIndividual = (bool) $editedData['isIndividual'];
                }

                // Get role (use edited role_id if provided, otherwise keep existing)
                $role = $frame->role;
                if (isset($editedData['role_id'])) {
                    if ($isIndividual) {
                        throw new \RuntimeException(
                            'Cannot set role_id for individual frames. Set isIndividual to false first.'
                        );
                    }
                    $newRole = $this->validateAndGetRole($editedData['role_id'], $io);
                    if ($newRole === null) {
                        throw new \RuntimeException('Invalid role ID.');
                    }
                    $role = $newRole;
                } elseif (array_key_exists('role_id', $editedData) && $editedData['role_id'] === null) {
                    // Explicitly setting role_id to null
                    $role = null;
                }

                // Validate: if switching from individual to non-individual, require role
                if (!$isIndividual && $role === null) {
                    throw new \RuntimeException(
                        'Non-individual frames must have a role. Set role_id or set isIndividual to true.'
                    );
                }

                // Validate: if switching to individual, clear role
                if ($isIndividual && $role !== null) {
                    $role = null;
                }

                // Parse dates from local timezone format and convert to UTC for storage
                // The dates are in local timezone format (YYYY-MM-DD HH:mm:ss)
                $startTime = $this->timezoneFormatter->parseLocalToUtc($editedData['start']);
                $stopTime = isset($editedData['stop'])
                    ? $this->timezoneFormatter->parseLocalToUtc($editedData['stop'])
                    : null;

                // For current (active) frames, stop time is optional
                // If stop time is provided for current frame, it will stop the frame
                // If stop time is not provided, frame remains active
                if (!$isCurrentFrame && $stopTime === null) {
                    throw new \RuntimeException('A completed frame must have a stop time.');
                }

                // Validate stop time is after start time (for completed frames or when stopping current)
                if ($stopTime !== null && $stopTime->lt($startTime)) {
                    throw new \RuntimeException('Stop time must be after start time.');
                }

                // Validate times are not in the future
                $now = Carbon::now()->utc();
                if ($startTime->gt($now)) {
                    throw new \RuntimeException('Start time cannot be in the future.');
                }
                if ($stopTime !== null && $stopTime->gt($now)) {
                    throw new \RuntimeException('Stop time cannot be in the future.');
                }

                // Preserve UUID
                $uuid = Uuid::fromHex($frame->uuid);

                // Assert ActivityInterface is Activity for FrameFactory
                if (!($activity instanceof \Tcrawf\Zebra\Activity\Activity)) {
                    throw new \RuntimeException('Activity must be an instance of Activity');
                }

                // Recreate frame with edited data, preserving UUID
                // Issue keys will be automatically extracted from description
                // For current frame: if stop time is provided, frame becomes completed; otherwise stays active
                $updatedFrame = FrameFactory::create(
                    $startTime->utc(),
                    $stopTime?->utc(),
                    $activity,
                    $isIndividual,
                    $role,
                    $editedData['description'] ?? $frame->description,
                    null, // updatedAt - will default to now
                    $uuid
                );

                // Save the frame: use saveCurrent() for active frames, update() for completed frames
                if ($isCurrentFrame && $updatedFrame->isActive()) {
                    // Current frame remains active - update it as current
                    $this->frameRepository->saveCurrent($updatedFrame);
                } elseif ($isCurrentFrame && !$updatedFrame->isActive()) {
                    // Current frame is being stopped - save as completed and clear current
                    $this->frameRepository->save($updatedFrame);
                    $this->frameRepository->clearCurrent();
                } else {
                    // Completed frame - just update it
                    $this->frameRepository->update($updatedFrame);
                }

                $io->writeln('<info>Frame updated successfully.</info>');

                return Command::SUCCESS;
            } catch (\JsonException $e) {
                $io->writeln(
                    '<error>Error while parsing inputted values: Invalid JSON: ' . $e->getMessage() . '</error>'
                );
                $this->pauseForUser($input, $io);
                $text = $editedJson; // Use edited text for next iteration
            } catch (\RuntimeException $e) {
                $io->writeln('<error>Error while parsing inputted values: ' . $e->getMessage() . '</error>');
                $this->pauseForUser($input, $io);
                $text = $editedJson; // Use edited text for next iteration
            } catch (\Exception $e) {
                $io->writeln('<error>Error while parsing inputted values: ' . $e->getMessage() . '</error>');
                $this->pauseForUser($input, $io);
                $text = $editedJson; // Use edited text for next iteration
            }
        }
    }

    /**
     * Apply edits to a frame using CLI flags (non-interactive mode).
     *
     * @param InputInterface $input
     * @param SymfonyStyle $io
     * @param FrameInterface $frame
     * @param bool $isCurrentFrame
     * @return int Command exit code
     */
    private function executeWithFlags(
        InputInterface $input,
        SymfonyStyle $io,
        FrameInterface $frame,
        bool $isCurrentFrame
    ): int {
        $activity = $frame->activity;
        $isIndividual = $frame->isIndividual;
        $role = $frame->role;
        $description = $frame->description;
        $startTime = $frame->startTime->utc();
        $stopTime = $frame->stopTime?->utc();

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
            $description = $descriptionOption;
        }

        // Resolve isIndividual (--individual and --no-individual are mutually exclusive)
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
                $io->error('Cannot set --role for individual frames. Remove --individual first.');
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

        // Validate: non-individual frames must have a role
        if (!$isIndividual && $role === null) {
            $io->error('Non-individual frames must have a role. Use --role or --individual.');
            return Command::FAILURE;
        }

        // Resolve start time
        $startOption = $input->getOption('start');
        if ($startOption !== null) {
            try {
                $startTime = $this->timezoneFormatter->parseLocalToUtc($startOption);
            } catch (\Exception $e) {
                $io->error("Invalid start time format: {$startOption}");
                return Command::FAILURE;
            }
        }

        // Resolve stop time (empty string clears it)
        $stopOption = $input->getOption('stop');
        if ($stopOption !== null) {
            if ($stopOption === '') {
                if (!$isCurrentFrame) {
                    $io->error('A completed frame must have a stop time. Use "restart" to continue its activity.');
                    return Command::FAILURE;
                }
                $stopTime = null;
            } else {
                try {
                    $stopTime = $this->timezoneFormatter->parseLocalToUtc($stopOption);
                } catch (\Exception $e) {
                    $io->error("Invalid stop time format: {$stopOption}");
                    return Command::FAILURE;
                }
            }
        }

        // Validate stop > start
        if ($stopTime !== null && $stopTime->lt($startTime)) {
            $io->error('Stop time must be after start time.');
            return Command::FAILURE;
        }

        // Validate times are not in the future
        $now = Carbon::now()->utc();
        if ($startTime->gt($now)) {
            $io->error('Start time cannot be in the future.');
            return Command::FAILURE;
        }
        if ($stopTime !== null && $stopTime->gt($now)) {
            $io->error('Stop time cannot be in the future.');
            return Command::FAILURE;
        }

        // Assert ActivityInterface is Activity for FrameFactory
        if (!($activity instanceof \Tcrawf\Zebra\Activity\Activity)) {
            $io->error('Activity must be an instance of Activity.');
            return Command::FAILURE;
        }

        $uuid = Uuid::fromHex($frame->uuid);

        $updatedFrame = FrameFactory::create(
            $startTime->utc(),
            $stopTime?->utc(),
            $activity,
            $isIndividual,
            $role,
            $description,
            null,
            $uuid
        );

        if ($isCurrentFrame && $updatedFrame->isActive()) {
            $this->frameRepository->saveCurrent($updatedFrame);
        } elseif ($isCurrentFrame && !$updatedFrame->isActive()) {
            $this->frameRepository->save($updatedFrame);
            $this->frameRepository->clearCurrent();
        } else {
            $this->frameRepository->update($updatedFrame);
        }

        $io->writeln('<info>Frame updated successfully.</info>');
        return Command::SUCCESS;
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
     * Resolve a frame by UUID or negative index.
     * Returns array with 'frame' and 'isCurrent' keys, or null if not found.
     *
     * @param string|null $identifier Frame UUID or negative index (-1, -2, etc.)
     * @return array{frame: FrameInterface, isCurrent: bool}|null
     */
    private function resolveFrame(?string $identifier): ?array
    {
        // If no identifier provided, check for current frame first (like watson)
        if ($identifier === null) {
            $currentFrame = $this->frameRepository->getCurrent();
            if ($currentFrame !== null) {
                return ['frame' => $currentFrame, 'isCurrent' => true];
            }
            // No current frame, default to last completed frame
            $identifier = '-1';
        }

        // Check if it's a negative index
        if (preg_match('/^-?\d+$/', $identifier)) {
            $index = (int) $identifier;
            $allFrames = $this->frameRepository->all();

            // Filter out active frames and sort by start time descending
            $completedFrames = array_filter(
                $allFrames,
                static fn($frame) => $frame->stopTime !== null
            );

            // Sort by start time, descending (most recent first)
            usort($completedFrames, static function ($a, $b) {
                return $b->startTime->timestamp <=> $a->startTime->timestamp;
            });

            // Convert negative index to positive array index
            if ($index < 0) {
                $arrayIndex = abs($index) - 1;
            } else {
                $arrayIndex = $index - 1;
            }

            if ($arrayIndex >= 0 && $arrayIndex < count($completedFrames)) {
                // array_values needed to reindex after array_filter preserves keys
                // @phpstan-ignore-next-line arrayValues.list
                $completedFramesArray = array_values($completedFrames);
                return ['frame' => $completedFramesArray[$arrayIndex], 'isCurrent' => false];
            }

            return null;
        }

        // Try as UUID - check if it's the current frame
        $frame = $this->frameRepository->get($identifier);
        if ($frame === null) {
            return null;
        }

        $currentFrame = $this->frameRepository->getCurrent();
        $isCurrent = $currentFrame !== null && $currentFrame->uuid === $frame->uuid;

        return ['frame' => $frame, 'isCurrent' => $isCurrent];
    }

    /**
     * Pause and wait for user to press Enter (equivalent to click.pause()).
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
        if ($input->mustSuggestArgumentValuesFor('frame')) {
            $this->autocompletion->suggest($input, $suggestions);
        }
    }
}
