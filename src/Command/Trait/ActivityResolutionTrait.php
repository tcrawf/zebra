<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command\Trait;

use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Activity\ActivityInterface;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Command\PlainText;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\EntityKey\EntityKeyInterface;
use Tcrawf\Zebra\Exception\AmbiguousInputException;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;

/**
 * Trait for resolving activities by alias, ID, or name search.
 * Requires ActivityRepositoryInterface and ProjectRepositoryInterface dependencies.
 */
trait ActivityResolutionTrait
{
    /**
     * Resolve an activity by alias, ID, or name search.
     * First tries exact match by alias, then by ID, then searches by name/alias.
     * Prompts user if multiple matches are found.
     *
     * @param string $identifier Activity alias, ID, or search string
     * @param SymfonyStyle $io
     * @return ActivityInterface|null
     * @throws AmbiguousInputException If multiple matches are found and the input is not interactive
     */
    protected function resolveActivity(string $identifier, SymfonyStyle $io): ?ActivityInterface
    {
        // First, try to find by exact activity alias match
        $activity = $this->getActivityRepository()->getByAlias($identifier);
        if ($activity !== null) {
            return $activity;
        }

        // Try to find by UUID (for local activities)
        // Only try if identifier looks like a UUID (8 hex characters, not purely numeric)
        if (strlen($identifier) === 8 && ctype_xdigit($identifier) && !ctype_digit($identifier)) {
            try {
                $entityKey = EntityKey::local($identifier);
                $activity = $this->getActivityRepository()->get($entityKey);
                if ($activity !== null && $this->isSelectable($activity)) {
                    return $activity;
                }
            } catch (\InvalidArgumentException $e) {
                // Not a valid UUID, continue to other methods
            }
        }

        // If not found by alias or UUID, try to find by exact activity ID match (for Zebra activities)
        if (ctype_digit($identifier)) {
            $entityKey = EntityKey::zebra((int) $identifier);
            $activity = $this->getActivityRepository()->get($entityKey);
            if ($activity !== null && $this->isSelectable($activity)) {
                return $activity;
            }
        }

        // The repositories find activities by alias in active projects only
        if ($this->shouldIncludeInactiveProjects()) {
            $activity = array_find(
                $this->getActivityRepository()->all(false),
                static fn(ActivityInterface $activity): bool => $activity->alias === $identifier
            );
            if ($activity !== null) {
                return $activity;
            }
        }

        // If no exact match, search activities by alias and projects by name
        $activityMatches = $this->getActivityRepository()->searchByAlias($identifier);
        $projectMatches = $this->getProjectRepository()->getByNameLike($identifier);

        // Collect all activities from matching projects
        $activitiesFromProjects = [];
        foreach ($projectMatches as $project) {
            // Only include activities from active projects (status === 1) unless overridden
            if ($this->shouldIncludeInactiveProjects() || $project->status === 1) {
                foreach ($project->activities as $activity) {
                    $activitiesFromProjects[] = $activity;
                }
            }
        }

        if ($this->shouldIncludeInactiveProjects()) {
            $isNothingFound = $activityMatches === [] && $activitiesFromProjects === [];
            $search = strtolower($identifier);
            $contains = static fn(?string $text): bool => str_contains(strtolower($text ?? ''), $search);
            if ($isNothingFound) {
                $activityMatches = array_filter(
                    $this->getActivityRepository()->all(false),
                    static fn(ActivityInterface $activity): bool => $contains($activity->alias)
                );
            }
            foreach ($this->getProjectRepository()->all([]) as $project) {
                // The full name of an inactive project must not silently select an active one with a similar name
                if (strtolower($project->name) === $search || ($isNothingFound && $contains($project->name))) {
                    array_push($activitiesFromProjects, ...$project->activities);
                }
            }
        }

        // Combine activity matches (by alias) and activities from projects (by name)
        // Use activity ID as key to avoid duplicates
        $allMatches = [];
        $seenActivityKeys = [];
        foreach ($activityMatches as $activity) {
            $key = $this->getUniqueKey($activity->entityKey);
            if (!isset($seenActivityKeys[$key])) {
                $allMatches[] = $activity;
                $seenActivityKeys[$key] = true;
            }
        }
        foreach ($activitiesFromProjects as $activity) {
            $key = $this->getUniqueKey($activity->entityKey);
            if (!isset($seenActivityKeys[$key])) {
                $allMatches[] = $activity;
                $seenActivityKeys[$key] = true;
            }
        }

        if (empty($allMatches)) {
            return null;
        }

        if (count($allMatches) === 1) {
            return $allMatches[0];
        }

        // Multiple matches found, group by project and prompt user to select
        return $this->promptForActivitySelection($allMatches, $identifier, $io);
    }

    /**
     * A local and a remote entity can have the same ID.
     */
    private function getUniqueKey(EntityKeyInterface $entityKey): string
    {
        return $entityKey->source->value . ':' . $entityKey->toString();
    }

    /**
     * Check whether an activity that was found by its ID can be used, i.e. that its project is not closed.
     */
    private function isSelectable(ActivityInterface $activity): bool
    {
        if ($this->shouldIncludeInactiveProjects()) {
            return true;
        }

        $project = $this->getProjectRepository()->get($activity->projectEntityKey);

        return $project === null || $project->status === 1;
    }

    /**
     * Prompt user to select an activity from multiple matches.
     *
     * @param array<ActivityInterface> $allMatches
     * @param string $identifier
     * @param SymfonyStyle $io
     * @return ActivityInterface
     * @throws AmbiguousInputException
     */
    private function promptForActivitySelection(
        array $allMatches,
        string $identifier,
        SymfonyStyle $io
    ): ActivityInterface {
        $activitiesByProject = [];
        $projects = [];
        foreach ($allMatches as $activity) {
            $projectKey = $this->getUniqueKey($activity->projectEntityKey);
            $activitiesByProject[$projectKey][] = $activity;
            $projects[$projectKey] ??= $this->getProjectRepository()->get($activity->projectEntityKey);
        }

        // Sort projects by name for consistent display
        uksort(
            $activitiesByProject,
            static fn(string $a, string $b): int => strcasecmp($projects[$a]->name ?? '', $projects[$b]->name ?? '')
        );

        // Display grouped list visually
        $io->writeln("Multiple activities found matching '" . PlainText::format($identifier) . "':");
        $io->newLine();

        $activityList = []; // Map index (1-based) to activity
        $index = 0;

        // Build options grouped by project
        foreach ($activitiesByProject as $projectKey => $activities) {
            $project = $projects[$projectKey];
            $projectName = PlainText::format(
                $project->name ?? "Project {$activities[0]->projectEntityKey->toString()}"
            );

            // Add status indicator (status 1 = active, status 0 = inactive)
            $statusLabel = '';
            if ($project !== null) {
                $statusLabel = $project->status === 1
                    ? ' <info>(active)</info>'
                    : ' <fg=red>(inactive)</fg=red>';
            }

            // Display project header
            $io->writeln("  <comment>━━━ {$projectName}{$statusLabel} ━━━</comment>");

            // Display activities for this project
            foreach ($activities as $activity) {
                $index++;

                // Build display name with ANSI codes for visual display
                $displayPartsAnsi = [];
                $displayPartsAnsi[] = $projectName . $statusLabel;
                $displayPartsAnsi[] = PlainText::format($activity->name);
                if ($activity->alias !== null) {
                    $displayPartsAnsi[] = sprintf(
                        '(alias: <fg=cyan>%s</fg=cyan>)',
                        PlainText::format($activity->alias)
                    );
                }
                $displayPartsAnsi[] = "ID {$activity->entityKey->toString()}";
                $displayNameAnsi = implode(' - ', $displayPartsAnsi);

                $io->writeln("  [{$index}] {$displayNameAnsi}");
                $activityList[$index] = $activity;
            }
            $io->newLine();
        }

        // Prompt for activity number
        $maxIndex = $index;
        try {
            $selectedNumber = $io->ask(
                "Please select an activity (1-{$maxIndex}):",
                null,
                static function ($value) use ($maxIndex): int {
                    $num = (int) $value;
                    if ($num < 1 || $num > $maxIndex) {
                        throw new \InvalidArgumentException("Please enter a number between 1 and {$maxIndex}");
                    }
                    return $num;
                }
            );
        } catch (MissingInputException) {
            $selectedNumber = null;
        }

        // Without interactive input, nothing is asked and the answer is empty
        if ($selectedNumber === null) {
            throw new AmbiguousInputException(
                "Several activities match '{$identifier}' (see the list above). Use the alias or ID of one activity."
            );
        }

        // Return the selected activity
        return $activityList[$selectedNumber];
    }

    /**
     * Determine if inactive projects should be included in activity search.
     * Override to return true for commands that should include inactive projects.
     *
     * @return bool
     */
    protected function shouldIncludeInactiveProjects(): bool
    {
        return false;
    }

    /**
     * Get activity repository instance.
     * Must be implemented by classes using this trait.
     *
     * @return ActivityRepositoryInterface
     */
    abstract protected function getActivityRepository(): ActivityRepositoryInterface;

    /**
     * Get project repository instance.
     * Must be implemented by classes using this trait.
     *
     * @return ProjectRepositoryInterface
     */
    abstract protected function getProjectRepository(): ProjectRepositoryInterface;
}
