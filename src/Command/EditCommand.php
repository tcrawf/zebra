<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Activity\ActivityInterface;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Command\Autocompletion\FrameAutocompletion;
use Tcrawf\Zebra\Command\Trait\ActivityResolutionTrait;
use Tcrawf\Zebra\Command\Trait\FrameResolutionTrait;
use Tcrawf\Zebra\Command\Trait\TimesheetWarningTrait;
use Tcrawf\Zebra\Editor\EditedJson;
use Tcrawf\Zebra\Editor\EditorException;
use Tcrawf\Zebra\Editor\ExternalEditor;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\EntityKey\EntitySource;
use Tcrawf\Zebra\Frame\FrameFactory;
use Tcrawf\Zebra\Frame\FrameFormatter;
use Tcrawf\Zebra\Frame\FrameInterface;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Role\RoleInterface;
use Tcrawf\Zebra\Timesheet\LocalTimesheetRepositoryInterface;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;
use Tcrawf\Zebra\User\UserRepositoryInterface;
use Tcrawf\Zebra\Uuid\Uuid;

class EditCommand extends Command
{
    use ActivityResolutionTrait;
    use FrameResolutionTrait;
    use TimesheetWarningTrait;

    /** Types of the values in the JSON that the user edits */
    private const array EDITED_TYPES = [
        'start' => ['string'],
        'stop' => ['string', 'null'],
        'activity' => ['array', 'null'],
        'activity.key' => ['array'],
        'activity.key.id' => ['string', 'int'],
        'activity.key.source' => ['string'],
        'description' => ['string', 'null'],
        'isIndividual' => ['bool', 'null'],
        'role_id' => ['int', 'null'],
    ];

    public function __construct(
        private readonly FrameRepositoryInterface $frameRepository,
        private readonly TimezoneFormatter $timezoneFormatter,
        private readonly ActivityRepositoryInterface $activityRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly FrameAutocompletion $autocompletion,
        private readonly ProjectRepositoryInterface $projectRepository,
        private readonly LocalTimesheetRepositoryInterface $timesheetRepository,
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
            ->addOption('role', 'r', InputOption::VALUE_REQUIRED, 'Role ID')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Save the times even if they overlap another frame');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $frameIdentifier = $input->getArgument('frame');
        $frame = $this->resolveFrame($frameIdentifier);

        if ($frame === null) {
            if ($frameIdentifier === null) {
                $io->writeln('<fg=red>No frames found. Please create a frame first.</fg=red>');
            } else {
                $io->writeln('<fg=red>Frame \'' . PlainText::format($frameIdentifier) . '\' not found</fg=red>');
            }
            return Command::FAILURE;
        }

        $hasEditingFlags = $input->getOption('start') !== null
            || $input->getOption('stop') !== null
            || $input->getOption('activity') !== null
            || $input->getOption('description') !== null
            || $input->getOption('individual')
            || $input->getOption('no-individual')
            || $input->getOption('role') !== null;

        if ($hasEditingFlags) {
            return $this->executeWithFlags($input, $io, $frame);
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
        $data['role_id'] = $frame->roleId;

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
                $updatedFrame = $this->createFrameFromJson($editedJson, $data, $frame);
                $overlappingFrame = $input->getOption('force')
                    ? null
                    : $this->findNewOverlap($frame, $updatedFrame);
                if ($overlappingFrame !== null) {
                    $message = sprintf('The time overlaps with %s.', FrameFormatter::summarize($overlappingFrame));
                    if (!$input->isInteractive()) {
                        throw new \RuntimeException($message . ' Use --force to save it anyway.');
                    }
                    if (!$io->confirm(PlainText::format($message) . ' Save it anyway?', false)) {
                        $text = $editedJson;
                        continue;
                    }
                }

                $this->saveFrame($io, $frame, $updatedFrame);

                return Command::SUCCESS;
            } catch (\Exception $e) {
                $io->writeln(sprintf(
                    '<error>Error while parsing inputted values: %s%s</error>',
                    $e instanceof \JsonException ? 'Invalid JSON: ' : '',
                    PlainText::format($e->getMessage())
                ));
                if (!$input->isInteractive()) {
                    $io->writeln('The frame was not changed.');
                    return Command::FAILURE;
                }
                $this->pauseForUser($input, $io);
                $text = $editedJson; // Use edited text for next iteration
            }
        }
    }

    /**
     * Create the changed frame from the JSON that the user edited.
     *
     * @param string $json
     * @param array<string, mixed> $template The data that the user saw. Unchanged values keep what is stored, even if
     *   the text does not describe it completely (time in the repeated hour) or it is gone (role, activity).
     * @param FrameInterface $frame
     * @return FrameInterface
     */
    private function createFrameFromJson(string $json, array $template, FrameInterface $frame): FrameInterface
    {
        $editedData = EditedJson::decode($json, self::EDITED_TYPES);

        // Validate required fields
        if (!isset($editedData['start'])) {
            throw new \RuntimeException('Edited frame must contain start key.');
        }

        // Get activity (use edited activity if provided, otherwise keep existing)
        $activity = $frame->activity;
        if (isset($editedData['activity']['key']) && $editedData['activity']['key'] !== $template['activity']['key']) {
            $activity = $this->getEditedActivity($editedData['activity']['key']);
        }

        // Get isIndividual flag (use edited value if provided, otherwise keep existing)
        $isIndividual = $editedData['isIndividual'] ?? $frame->isIndividual;

        // Get role (use edited role_id if provided, otherwise keep existing)
        $roleId = array_key_exists('role_id', $editedData) ? $editedData['role_id'] : $frame->roleId;
        if ($isIndividual && isset($editedData['role_id'])) {
            throw new \RuntimeException(
                'Cannot set role_id for individual frames. Set isIndividual to false first.'
            );
        }
        if (!$isIndividual && $roleId === null) {
            throw new \RuntimeException(
                'Non-individual frames must have a role. Set role_id or set isIndividual to true.'
            );
        }

        $role = $isIndividual ? null : $this->getRole((int) $roleId, $frame);

        // The dates are in local timezone format (YYYY-MM-DD HH:mm:ss)
        $startTime = $editedData['start'] === $template['start']
            ? $frame->startTime
            : $this->timezoneFormatter->parseLocalToUtc($editedData['start']);
        $stopTime = null;
        if (isset($editedData['stop'])) {
            $stopTime = $editedData['stop'] === ($template['stop'] ?? null)
                ? $frame->stopTime
                : $this->timezoneFormatter->parseLocalToUtc($editedData['stop']);
        }

        return $this->createEditedFrame(
            $frame,
            $startTime,
            $stopTime,
            $activity,
            $role,
            $editedData['description'] ?? $frame->description
        );
    }

    /**
     * Get the activity from the edited JSON. The 'id' can be an alias or an ID.
     *
     * @param array<string, mixed> $key
     * @return ActivityInterface
     */
    private function getEditedActivity(array $key): ActivityInterface
    {
        $identifier = (string) ($key['id'] ?? '');

        // Try to resolve by alias first (searches both local and zebra)
        $activity = $this->activityRepository->getByAlias($identifier);
        if ($activity !== null) {
            return $activity;
        }

        // Not found by alias, try as ID. The source determines which repository to check.
        $source = EntitySource::tryFrom($key['source'] ?? '');
        if ($source === null) {
            throw new \RuntimeException('The source of the activity must be "local" or "zebra".');
        }

        $entityKey = match (true) {
            $source === EntitySource::Zebra && ctype_digit($identifier) => EntityKey::zebra((int) $identifier),
            $source === EntitySource::Local && preg_match('/^[0-9a-f]{8}$/i', $identifier) === 1
                => EntityKey::local($identifier),
            default => null,
        };
        $activity = $entityKey !== null ? $this->activityRepository->get($entityKey) : null;
        if ($activity === null) {
            throw new \RuntimeException("Activity with alias or ID '{$identifier}' not found.");
        }

        return $activity;
    }

    /**
     * Apply edits to a frame using CLI flags (non-interactive mode).
     *
     * @param InputInterface $input
     * @param SymfonyStyle $io
     * @param FrameInterface $frame
     * @return int Command exit code
     */
    private function executeWithFlags(InputInterface $input, SymfonyStyle $io, FrameInterface $frame): int
    {
        try {
            $updatedFrame = $this->createFrameFromFlags($input, $io, $frame);
            $overlappingFrame = $input->getOption('force') ? null : $this->findNewOverlap($frame, $updatedFrame);
            if ($overlappingFrame !== null) {
                throw new \RuntimeException(sprintf(
                    'The time overlaps with %s. Use --force to save it anyway.',
                    FrameFormatter::summarize($overlappingFrame)
                ));
            }

            $this->saveFrame($io, $frame, $updatedFrame);

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error(PlainText::format($e->getMessage()));
            return Command::FAILURE;
        }
    }

    private function createFrameFromFlags(
        InputInterface $input,
        SymfonyStyle $io,
        FrameInterface $frame
    ): FrameInterface {
        // Resolve activity
        $activity = $frame->activity;
        $activityIdentifier = $input->getOption('activity');
        if ($activityIdentifier !== null) {
            $activity = $this->resolveActivity($activityIdentifier, $io)
                ?? throw new \RuntimeException("Activity '{$activityIdentifier}' not found.");
        }

        // Resolve isIndividual (--individual and --no-individual are mutually exclusive)
        if ($input->getOption('individual') && $input->getOption('no-individual')) {
            throw new \RuntimeException('Cannot use --individual and --no-individual together.');
        }
        $isIndividual = $input->getOption('individual')
            || ($frame->isIndividual && !$input->getOption('no-individual'));

        // Resolve role
        $roleId = $frame->roleId;
        $roleOption = $input->getOption('role');
        if ($roleOption !== null) {
            if ($isIndividual) {
                throw new \RuntimeException('Cannot set --role for individual frames. Remove --individual first.');
            }
            if (!ctype_digit($roleOption)) {
                throw new \RuntimeException('Role must be a numeric ID.');
            }
            $roleId = (int) $roleOption;
        }
        if (!$isIndividual && $roleId === null) {
            throw new \RuntimeException('Non-individual frames must have a role. Use --role or --individual.');
        }

        $role = $isIndividual ? null : $this->getRole((int) $roleId, $frame);

        $startOption = $input->getOption('start');
        $stopOption = $input->getOption('stop');

        return $this->createEditedFrame(
            $frame,
            $startOption === null ? $frame->startTime : $this->parseTime($startOption, 'start'),
            match ($stopOption) {
                null => $frame->stopTime,
                '' => null,
                default => $this->parseTime($stopOption, 'stop'),
            },
            $activity,
            $role,
            $input->getOption('description') ?? $frame->description
        );
    }

    private function parseTime(string $time, string $name): CarbonInterface
    {
        try {
            return $this->timezoneFormatter->parseLocalToUtc($time);
        } catch (\Exception) {
            throw new \RuntimeException("Invalid {$name} time format: {$time}");
        }
    }

    /**
     * Create the changed frame with the same UUID. Times are only checked if they changed, so that the other values
     * of a frame with unusual times can still be corrected.
     */
    private function createEditedFrame(
        FrameInterface $frame,
        CarbonInterface $startTime,
        ?CarbonInterface $stopTime,
        ActivityInterface $activity,
        ?RoleInterface $role,
        string $description
    ): FrameInterface {
        if ($stopTime === null && !$frame->isActive()) {
            throw new \RuntimeException(
                'A completed frame must have a stop time. Use "restart" to continue its activity.'
            );
        }

        if ($this->isTimeChanged($frame, $startTime->getTimestamp(), $stopTime?->getTimestamp())) {
            if ($stopTime !== null && $stopTime->getTimestamp() <= $startTime->getTimestamp()) {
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
        }

        // Issue keys are automatically extracted from the description
        return FrameFactory::create(
            $startTime,
            $stopTime,
            $activity,
            $role === null,
            $role,
            $description,
            null, // updatedAt - will default to now
            Uuid::fromHex($frame->uuid)
        );
    }

    private function isTimeChanged(FrameInterface $frame, int $startTimestamp, ?int $stopTimestamp): bool
    {
        return $startTimestamp !== $frame->getStartTimestamp() || $stopTimestamp !== $frame->getStopTimestamp();
    }

    /**
     * Find a frame that overlaps with the changed times.
     */
    private function findNewOverlap(FrameInterface $frame, FrameInterface $updatedFrame): ?FrameInterface
    {
        return $this->isTimeChanged($frame, $updatedFrame->getStartTimestamp(), $updatedFrame->getStopTimestamp())
            ? $this->frameRepository->findOverlapping($updatedFrame)
            : null;
    }

    private function saveFrame(SymfonyStyle $io, FrameInterface $frame, FrameInterface $updatedFrame): void
    {
        if ($updatedFrame->isActive()) {
            // Current frame remains active - update it as current
            $this->frameRepository->saveCurrent($updatedFrame);
        } elseif ($frame->isActive()) {
            // Current frame is being stopped - save as completed and clear current
            $this->frameRepository->save($updatedFrame);
            $this->frameRepository->clearCurrent();
        } else {
            $this->frameRepository->update($updatedFrame);
        }

        $io->writeln('<info>Frame updated successfully.</info>');
        $this->warnAboutTimesheets($io, $frame);
    }

    protected function getFrameRepository(): FrameRepositoryInterface
    {
        return $this->frameRepository;
    }

    protected function getTimesheetRepository(): LocalTimesheetRepositoryInterface
    {
        return $this->timesheetRepository;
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
     * Get a role of the current user. The frame can keep its role, even if the user no longer has it.
     */
    private function getRole(int $roleId, FrameInterface $frame): RoleInterface
    {
        if ($roleId === $frame->roleId && $frame->role !== null) {
            return $frame->role;
        }

        $user = $this->userRepository->getCurrentUser();
        if ($user === null) {
            throw new \RuntimeException(
                'No user ID found in config. Please run "zebra user --init" to set up a user.'
            );
        }

        return array_find($user->roles, static fn(RoleInterface $role): bool => $role->id === $roleId)
            ?? throw new \RuntimeException("Role with ID {$roleId} not found in current user's roles.");
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('frame')) {
            $this->autocompletion->suggest($input, $suggestions);
        }
    }
}
