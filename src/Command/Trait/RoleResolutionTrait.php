<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command\Trait;

use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Activity\ActivityInterface;
use Tcrawf\Zebra\Command\PlainText;
use Tcrawf\Zebra\Config\ConfigFileStorageInterface;
use Tcrawf\Zebra\Exception\AmbiguousInputException;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Role\RoleInterface;
use Tcrawf\Zebra\User\UserRepositoryInterface;

/**
 * Trait for resolving roles by ID or name.
 * Requires UserRepositoryInterface, FrameRepositoryInterface, and ConfigFileStorageInterface dependencies.
 */
trait RoleResolutionTrait
{
    /**
     * Resolve a role by ID or name.
     * If no role is provided, first tries to use the last used role for the activity,
     * then falls back to the default role for the current user.
     *
     * @param InputInterface $input
     * @param SymfonyStyle $io
     * @param ActivityInterface $activity The activity to find the last used role for
     * @return RoleInterface
     */
    protected function resolveRole(InputInterface $input, SymfonyStyle $io, ActivityInterface $activity): RoleInterface
    {
        $roleIdentifier = $input->getOption('role');
        if ($roleIdentifier === null) {
            return $this->resolveDefaultRole($input, $io, $activity);
        }

        $roles = $this->getCurrentUserRoles();

        // Try to find by ID first
        if (ctype_digit($roleIdentifier)) {
            return array_find($roles, static fn(RoleInterface $role): bool => $role->id === (int) $roleIdentifier)
                ?? throw new \RuntimeException(
                    "Role with ID '{$roleIdentifier}' not found for current user. See your roles with \"zebra roles\"."
                );
        }

        // Try to find by name, an exact match wins
        $matchingRoles = array_values(array_filter(
            $roles,
            static fn(RoleInterface $role): bool => strcasecmp($role->name, $roleIdentifier) === 0
        ));
        if (count($matchingRoles) !== 1) {
            $matchingRoles = array_values(array_filter(
                $roles,
                static fn(RoleInterface $role): bool => stripos($role->name, $roleIdentifier) !== false
            ));
        }

        if (count($matchingRoles) === 1) {
            return $matchingRoles[0];
        }

        return $matchingRoles === []
            ? $this->chooseRole($input, $io, $roles, "No role found matching '{$roleIdentifier}'.")
            : $this->chooseRole($input, $io, $matchingRoles, "Multiple roles found matching '{$roleIdentifier}'.");
    }

    /**
     * Get the last used role for the activity, or the default role of the user.
     *
     * @param InputInterface $input
     * @param SymfonyStyle $io
     * @param ActivityInterface $activity
     * @return RoleInterface
     */
    protected function resolveDefaultRole(
        InputInterface $input,
        SymfonyStyle $io,
        ActivityInterface $activity
    ): RoleInterface {
        $lastUsedRole = $this->getFrameRepository()->getLastUsedRoleForActivity($activity);
        if ($lastUsedRole !== null) {
            $io->info(PlainText::removeControlSequences(
                "Using last role for activity '{$activity->name}': {$lastUsedRole->name}"
            ));
            return $lastUsedRole;
        }

        $role = $this->getUserRepository()->getCurrentUserDefaultRole();
        if ($role !== null) {
            $io->info(PlainText::removeControlSequences(
                "Using default role for activity '{$activity->name}': {$role->name}"
            ));
            return $role;
        }

        $role = $this->chooseRole(
            $input,
            $io,
            $this->getCurrentUserRoles(),
            'You have no default role, or you no longer have the configured one.'
        );
        $this->getConfigStorage()->set('user.defaultRole.id', $role->id);
        $io->info('Default role set to: ' . PlainText::removeControlSequences($role->name));

        return $role;
    }

    /**
     * Let the user choose a role. Without interactive input, the possible roles are shown in the error message.
     *
     * @param InputInterface $input
     * @param SymfonyStyle $io
     * @param array<RoleInterface> $roles
     * @param string $reason Why the user has to choose
     * @return RoleInterface
     * @throws AmbiguousInputException If the input is not interactive
     */
    private function chooseRole(
        InputInterface $input,
        SymfonyStyle $io,
        array $roles,
        string $reason
    ): RoleInterface {
        $noAnswer = new AmbiguousInputException(sprintf(
            '%s Choose one by ID with --role: %s',
            $reason,
            implode(', ', array_map(
                static fn(RoleInterface $role): string => "{$role->id} ({$role->name})",
                $roles
            ))
        ));
        if (!$input->isInteractive()) {
            throw $noAnswer;
        }

        $names = array_count_values(array_map(static fn(RoleInterface $role): string => $role->name, $roles));
        $rolesByLabel = [];
        foreach ($roles as $role) {
            // Roles with the same name can only be told apart by their ID
            $label = $names[$role->name] > 1 ? "{$role->name} (ID: {$role->id})" : $role->name;
            $rolesByLabel[PlainText::format($label)] = $role;
        }

        try {
            $label = $io->askQuestion(new ChoiceQuestion(
                PlainText::format($reason) . ' Please select a role:',
                array_map(strval(...), array_keys($rolesByLabel))
            ));
        } catch (MissingInputException) {
            throw $noAnswer;
        }

        return $rolesByLabel[$label];
    }

    /**
     * @return non-empty-array<RoleInterface>
     */
    private function getCurrentUserRoles(): array
    {
        $user = $this->getUserRepository()->getCurrentUser();
        if ($user === null) {
            throw new \RuntimeException(
                'No current user available. Please run "zebra user --init" to set up a user.'
            );
        }

        if ($user->roles === []) {
            throw new \RuntimeException('No roles available for current user. Update them with "zebra refresh".');
        }

        return $user->roles;
    }

    /**
     * Get user repository instance.
     * Must be implemented by classes using this trait.
     *
     * @return UserRepositoryInterface
     */
    abstract protected function getUserRepository(): UserRepositoryInterface;

    /**
     * Get frame repository instance.
     * Must be implemented by classes using this trait.
     *
     * @return FrameRepositoryInterface
     */
    abstract protected function getFrameRepository(): FrameRepositoryInterface;

    /**
     * Get config storage instance.
     * Must be implemented by classes using this trait.
     *
     * @return ConfigFileStorageInterface
     */
    abstract protected function getConfigStorage(): ConfigFileStorageInterface;
}
