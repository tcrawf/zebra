<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Config\ConfigFileStorageInterface;
use Tcrawf\Zebra\Role\RoleInterface;
use Tcrawf\Zebra\User\UserInterface;
use Tcrawf\Zebra\User\UserRepositoryInterface;

class UserCommand extends Command
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly ConfigFileStorageInterface $configStorage
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('user')
            ->setDescription('Display current user information or initialize a new user')
            ->addOption('init', null, InputOption::VALUE_NONE, 'Initialize a new user')
            ->addOption(
                'email',
                'e',
                InputOption::VALUE_REQUIRED,
                'User email (for --init, non-interactive mode)'
            )
            ->addOption(
                'role',
                'r',
                InputOption::VALUE_REQUIRED,
                'Default role ID or name (for --init, non-interactive mode)'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('init')) {
            return $this->initializeUser($input, $io);
        }

        return $this->displayCurrentUser($io);
    }

    /**
     * Initialize a new user by asking for email and default role.
     */
    private function initializeUser(InputInterface $input, SymfonyStyle $io): int
    {
        // Get email from option or prompt
        $email = $input->getOption('email');
        if ($email === null) {
            // Only prompt if input is interactive
            if (!$input->isInteractive()) {
                $io->error('Email is required. Use --email option for non-interactive mode.');
                return Command::FAILURE;
            }

            try {
                $emailQuestion = new Question('Email: ');
                $email = $io->askQuestion($emailQuestion);
            } catch (\Exception $e) {
                $io->error(
                    'Failed to read input. Use --email option for non-interactive mode: ' .
                    'zebra user --init --email=your@email.com'
                );
                return Command::FAILURE;
            }
        }

        if ($email === null || $email === '') {
            $io->error('Email is required.');
            return Command::FAILURE;
        }

        // Fetch user by email
        $user = $this->userRepository->getByEmail($email);
        if ($user === null) {
            $io->error(sprintf("User with email '%s' not found.", PlainText::removeControlSequences($email)));
            return Command::FAILURE;
        }

        $io->info(sprintf('User found: %s (ID: %d)', PlainText::removeControlSequences($user->name), $user->id));

        // Get role from option or prompt
        $roleIdentifier = $input->getOption('role');

        if ($roleIdentifier !== null) {
            $selectedRole = $this->findRoleByIdentifier($user, $roleIdentifier, $io);
        } elseif ($user->roles === []) {
            $this->configStorage->set('user.id', $user->id);
            $io->warning('No roles available for this user.');
            return Command::SUCCESS;
        } elseif (!$input->isInteractive()) {
            $io->error('Role is required. Use --role option for non-interactive mode.');
            return Command::FAILURE;
        } else {
            $selectedRole = $this->askForRole($user, $io);
        }

        if ($selectedRole === null) {
            return Command::FAILURE;
        }

        // Change the configuration only when everything is valid
        $this->configStorage->set('user.id', $user->id);
        $this->configStorage->set('user.defaultRole.id', $selectedRole->id);
        $io->success(sprintf('Default role set to: %s', PlainText::removeControlSequences($selectedRole->name)));

        return Command::SUCCESS;
    }

    private function askForRole(UserInterface $user, SymfonyStyle $io): ?RoleInterface
    {
        // Several roles can have the same name, so the labels contain the ID
        $roles = [];
        foreach ($user->roles as $role) {
            $roles[PlainText::format($this->describeRole($role))] = $role;
        }

        try {
            $label = $io->askQuestion(new ChoiceQuestion('Please select a default role:', array_keys($roles)));
        } catch (\Exception $e) {
            $io->error(
                'Failed to read input. Use --role option for non-interactive mode: ' .
                'zebra user --init --email=your@email.com --role=RoleName'
            );
            return null;
        }

        return $roles[$label];
    }

    /**
     * Find a role by ID or name for the given user.
     * An exact name is preferred to a part of a name.
     *
     * @param UserInterface $user
     * @param string $identifier Role ID (numeric) or name
     * @param SymfonyStyle $io Receives the reason if there is not exactly one matching role
     * @return RoleInterface|null
     */
    private function findRoleByIdentifier(UserInterface $user, string $identifier, SymfonyStyle $io): ?RoleInterface
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            $io->error('The role is empty. Use --role with the ID or name of a role.');
            return null;
        }

        if (ctype_digit($identifier)) {
            foreach ($user->roles as $role) {
                if ($role->id === (int) $identifier) {
                    return $role;
                }
            }
        }

        $name = mb_strtolower($identifier);
        $matches = array_filter(
            $user->roles,
            static fn(RoleInterface $role): bool => in_array(
                $name,
                [mb_strtolower($role->name), mb_strtolower($role->fullName)],
                true
            )
        );
        if ($matches === []) {
            $matches = array_filter(
                $user->roles,
                static fn(RoleInterface $role): bool => str_contains(mb_strtolower($role->name), $name)
            );
        }

        if (count($matches) === 1) {
            return reset($matches);
        }

        if ($matches === []) {
            $io->error(sprintf("Role '%s' not found for this user.", PlainText::removeControlSequences($identifier)));
            return null;
        }

        $io->error([
            PlainText::removeControlSequences(
                "Several roles match '{$identifier}'. Use --role with one of these IDs:"
            ),
            PlainText::removeControlSequences(implode("\n", array_map($this->describeRole(...), $matches))),
        ]);

        return null;
    }

    private function describeRole(RoleInterface $role): string
    {
        return sprintf(
            '%s (ID: %d)',
            $role->fullName !== '' ? $role->fullName : $role->name,
            $role->id
        );
    }

    /**
     * Display current user information.
     */
    private function displayCurrentUser(SymfonyStyle $io): int
    {
        $user = $this->userRepository->getCurrentUser();
        if ($user === null) {
            $io->warning('No user configured. Use "zebra user --init" to set up a user.');
            return Command::SUCCESS;
        }

        $defaultRole = $this->userRepository->getCurrentUserDefaultRole();

        $io->writeln("ID: {$user->id}");
        $io->writeln('Email: ' . PlainText::format($user->email));
        if ($defaultRole !== null) {
            $io->writeln('Default Role: ' . PlainText::format($defaultRole->name));
        } else {
            $io->writeln('Default Role: <fg=yellow>Not set</fg=yellow>');
        }

        return Command::SUCCESS;
    }
}
