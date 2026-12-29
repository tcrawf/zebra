<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Activity\ActivityInterface;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Command\Autocompletion\ActivityOrProjectAutocompletion;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\Role\RoleInterface;
use Tcrawf\Zebra\Timesheet\LocalTimesheetRepositoryInterface;
use Tcrawf\Zebra\Timesheet\TimesheetDateHelper;
use Tcrawf\Zebra\Timesheet\TimesheetFactory;
use Tcrawf\Zebra\Timesheet\TimesheetHours;
use Tcrawf\Zebra\User\UserRepositoryInterface;

class TimesheetCreateCommand extends Command
{
    public function __construct(
        private readonly LocalTimesheetRepositoryInterface $timesheetRepository,
        private readonly ActivityRepositoryInterface $activityRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly ActivityOrProjectAutocompletion $autocompletion
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('timesheet:create')
            ->setDescription('Create a new timesheet entry')
            ->addArgument(
                'activity',
                InputArgument::REQUIRED,
                'Activity alias or ID'
            )
            ->addArgument(
                'description',
                InputArgument::REQUIRED,
                'Timesheet description'
            )
            ->addArgument(
                'time',
                InputArgument::REQUIRED,
                'Time in hours (multiple of 0.25, at most 24, e.g. 0.25, 1.5 or 1,5)'
            )
            ->addOption(
                'date',
                'd',
                InputOption::VALUE_OPTIONAL,
                'Date for the timesheet (YYYY-MM-DD format, defaults to today)',
                null
            )
            ->addOption(
                'client-description',
                'c',
                InputOption::VALUE_OPTIONAL,
                'Client-facing description',
                null
            )
            ->addOption(
                'role',
                'r',
                InputOption::VALUE_OPTIONAL,
                'Role ID or name'
            )
            ->addOption(
                'individual',
                'i',
                InputOption::VALUE_NONE,
                'Mark as individual action (does not require a role)'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // Resolve activity
        $activityIdentifier = $input->getArgument('activity');
        try {
            $activity = $this->resolveActivity($activityIdentifier, $io, $input->isInteractive());
        } catch (\RuntimeException $e) {
            $io->error(PlainText::removeControlSequences($e->getMessage()));
            return Command::FAILURE;
        }

        if ($activity === null) {
            $io->error(PlainText::removeControlSequences("Activity '{$activityIdentifier}' not found"));
            return Command::FAILURE;
        }

        // Parse date and time using centralized helpers
        try {
            $date = TimesheetDateHelper::parseDateInput($input);
            $time = TimesheetHours::parse($input->getArgument('time'));
        } catch (\InvalidArgumentException $e) {
            $io->error(PlainText::removeControlSequences($e->getMessage()));
            return Command::FAILURE;
        }

        // Get description
        $description = $input->getArgument('description');
        if (empty(trim($description))) {
            $io->error('Description cannot be empty');
            return Command::FAILURE;
        }

        // Get client description
        $clientDescription = $input->getOption('client-description');
        if ($clientDescription !== null && empty(trim($clientDescription))) {
            $clientDescription = null;
        }

        // Resolve role
        $isIndividual = $input->getOption('individual') === true;
        $role = $isIndividual ? null : $this->resolveRole($input, $io, $activity);

        if (!$isIndividual && $role === null) {
            $io->error('Either --role must be provided or --individual flag must be set');
            return Command::FAILURE;
        }

        try {
            // Create timesheet locally (without zebraId initially)
            $timesheet = TimesheetFactory::create(
                $activity,
                $description,
                $clientDescription,
                $time,
                $date,
                $role,
                $isIndividual,
                [], // No frame UUIDs for manually created timesheets
                null, // No zebraId initially
                null, // updatedAt will default to current time
                $this->timesheetRepository->allocateUnusedUuid()
            );

            // Save to local repository
            $this->timesheetRepository->save($timesheet);

            $io->success('Timesheet created successfully');
            $io->writeln("<info>UUID: {$timesheet->uuid}</info>");
            $io->writeln("<info>Activity: " . PlainText::format($timesheet->activity->name) . '</info>');
            $io->writeln("<info>Project: {$timesheet->activity->projectEntityKey->toString()}</info>");
            $io->writeln("<info>Date: {$date->format('Y-m-d')}</info>");
            $io->writeln("<info>Time: {$time} hours</info>");
            $io->writeln("<info>Description: " . PlainText::format($description) . '</info>');
            if ($clientDescription !== null) {
                $io->writeln('<info>Client Description: ' . PlainText::format($clientDescription) . '</info>');
            }
            if ($isIndividual) {
                $io->writeln("<info>Type: Individual Action</info>");
            } else {
                $io->writeln('<info>Role: ' . PlainText::format($role->name) . '</info>');
            }
            $io->writeln("<info>Status: Local (not yet synced to Zebra)</info>");

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error(PlainText::removeControlSequences('An error occurred: ' . $e->getMessage()));
            return Command::FAILURE;
        }
    }

    /**
     * Resolve an activity by alias, ID, or name search.
     *
     * @param string $identifier Activity alias, ID, or search string
     * @param SymfonyStyle $io
     * @param bool $isInteractive
     * @return ActivityInterface|null
     * @throws \RuntimeException If the choice was declined, or cannot be made without a question
     */
    private function resolveActivity(string $identifier, SymfonyStyle $io, bool $isInteractive): ?ActivityInterface
    {
        // First, try to find by exact activity alias match
        $activity = $this->activityRepository->getByAlias($identifier);
        if ($activity !== null) {
            return $activity;
        }

        // If not found by alias, try to find by exact activity ID match
        if (ctype_digit($identifier)) {
            $entityKey = EntityKey::zebra((int) $identifier);
            $activity = $this->activityRepository->get($entityKey);
            // get() returns activities of closed projects as well, no time can be booked on them
            if ($activity !== null && $this->isInActiveProject($activity)) {
                return $activity;
            }
        }

        // If no exact match, search activities by alias
        $activityMatches = $this->activityRepository->searchByAlias($identifier);

        if (empty($activityMatches)) {
            return null;
        }

        if (count($activityMatches) === 1) {
            $this->confirmPartialMatch($identifier, $activityMatches[0], $io, $isInteractive);
            return $activityMatches[0];
        }

        // Multiple matches found, prompt user to select
        $activityOptions = [];
        $activityMap = [];

        foreach ($activityMatches as $activity) {
            $displayName = PlainText::format(sprintf(
                '%s (alias: %s, ID: %s)',
                $activity->name,
                $activity->alias ?? '-',
                $activity->entityKey->toString()
            ));
            $activityOptions[] = $displayName;
            $activityMap[$displayName] = $activity;
        }

        if (!$isInteractive) {
            throw new \RuntimeException(sprintf(
                "Multiple activities found matching '%s'. Use the exact alias or the ID of one of them: %s",
                $identifier,
                implode(', ', array_map(
                    static fn(ActivityInterface $activity): string => sprintf(
                        '%s (ID: %s)',
                        $activity->alias ?? $activity->name,
                        $activity->entityKey->toString()
                    ),
                    $activityMatches
                ))
            ));
        }

        $question = new ChoiceQuestion(
            sprintf("Multiple activities found matching '%s'. Please select one:", PlainText::format($identifier)),
            $activityOptions
        );
        $selectedOption = $io->askQuestion($question);

        return $activityMap[$selectedOption] ?? null;
    }

    /**
     * An activity that only contains the search text may not be the one the user means.
     *
     * @throws \RuntimeException If the user declines
     */
    private function confirmPartialMatch(
        string $identifier,
        ActivityInterface $activity,
        SymfonyStyle $io,
        bool $isInteractive
    ): void {
        if (strcasecmp($activity->alias ?? '', $identifier) === 0) {
            return;
        }

        $match = sprintf(
            "No activity has the exact alias '%s'. The only match is %s (alias: %s, ID: %s).",
            $identifier,
            $activity->name,
            $activity->alias ?? '-',
            $activity->entityKey->toString()
        );
        if (!$isInteractive) {
            $io->note(PlainText::removeControlSequences($match . ' It is used.'));
            return;
        }

        if (!$io->confirm(PlainText::format($match) . ' Use it?', false)) {
            throw new \RuntimeException('No timesheet was created. Use the exact alias or the ID of the activity.');
        }
    }

    /**
     * Check whether an activity belongs to an active project.
     */
    private function isInActiveProject(ActivityInterface $activity): bool
    {
        $entityKey = $activity->entityKey->toString();

        return array_any(
            $this->activityRepository->all(),
            static fn(ActivityInterface $active): bool => $active->entityKey->toString() === $entityKey
        );
    }

    /**
     * Resolve a role by ID or name.
     * If no role is provided, uses the default role for the current user.
     *
     * @param InputInterface $input
     * @param SymfonyStyle $io
     * @param ActivityInterface $activity The activity (for potential future use)
     * @return RoleInterface|null
     */
    private function resolveRole(InputInterface $input, SymfonyStyle $io, ActivityInterface $activity): ?RoleInterface
    {
        $roleIdentifier = $input->getOption('role');

        // If no role provided, use default role
        if ($roleIdentifier === null) {
            $role = $this->userRepository->getCurrentUserDefaultRole();
            if ($role === null) {
                $io->error('No default role configured. Please provide --role or set a default role.');
                return null;
            }
            $io->info(PlainText::removeControlSequences("Using default role: {$role->name}"));
            return $role;
        }

        $user = $this->userRepository->getCurrentUser();
        if ($user === null) {
            $io->error('No user ID found in config. Please run "zebra user --init" to set up a user.');
            return null;
        }

        // Try to find by ID first
        if (ctype_digit($roleIdentifier)) {
            $roleId = (int) $roleIdentifier;
            foreach ($user->roles as $role) {
                if ($role->id === $roleId) {
                    return $role;
                }
            }
            $io->error(PlainText::removeControlSequences(
                "Role with ID '{$roleIdentifier}' not found for current user."
            ));
            return null;
        }

        // Try to find by name
        $matchingRoles = $user->findAllRolesByName($roleIdentifier);

        if (empty($matchingRoles)) {
            $io->error(PlainText::removeControlSequences("No role found matching '{$roleIdentifier}'."));
            return null;
        }

        if (count($matchingRoles) === 1) {
            return $matchingRoles[0];
        }

        // Multiple matches, ask user to choose
        $roles = [];
        foreach ($matchingRoles as $matchingRole) {
            $roles[PlainText::format("{$matchingRole->name} (ID: {$matchingRole->id})")] = $matchingRole;
        }
        if (!$input->isInteractive()) {
            $io->error(PlainText::removeControlSequences(sprintf(
                "Multiple roles found matching '%s'. Use the ID of one of them: %s",
                $roleIdentifier,
                implode(', ', array_map(
                    static fn(RoleInterface $role): string => "{$role->name} (ID: {$role->id})",
                    $matchingRoles
                ))
            )));
            return null;
        }

        $question = new ChoiceQuestion(
            sprintf("Multiple roles found matching '%s'. Please select one:", PlainText::format($roleIdentifier)),
            array_keys($roles)
        );

        return $roles[$io->askQuestion($question)] ?? null;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('activity')) {
            $this->autocompletion->suggest($input, $suggestions);
        }
    }
}
