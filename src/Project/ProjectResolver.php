<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Project;

use InvalidArgumentException;
use Tcrawf\Zebra\EntityKey\EntityKeyInterface;

/**
 * Finds the projects that a user means with a UUID, an ID or a name.
 */
final class ProjectResolver
{
    public function __construct(
        private readonly ProjectRepositoryInterface $projectRepository
    ) {
    }

    /**
     * Resolve the values of a project filter, including closed projects.
     *
     * @param array<string> $identifiers UUIDs, IDs, names or unique parts of a name
     * @return array<EntityKeyInterface>
     * @throws InvalidArgumentException If a value matches no project or several projects
     */
    public function resolve(array $identifiers): array
    {
        if ($identifiers === []) {
            return [];
        }

        $projects = $this->projectRepository->all([]);
        $entityKeys = [];
        $problems = [];
        foreach ($identifiers as $identifier) {
            $matches = $this->find($projects, $identifier);
            if (count($matches) === 1) {
                $entityKeys[] = $matches[0]->entityKey;
                continue;
            }

            $problems[] = $matches === []
                ? sprintf('- "%s" matches no project.', $identifier)
                : sprintf(
                    '- "%s" matches several projects: %s.',
                    $identifier,
                    implode(', ', array_map(
                        static fn(ProjectInterface $project) => sprintf(
                            '%s (%s)',
                            trim($project->name),
                            $project->entityKey->toString()
                        ),
                        $matches
                    ))
                );
        }

        if ($problems !== []) {
            throw new InvalidArgumentException(sprintf(
                "The project filter cannot be used:\n%s\n" .
                'Use an ID, a UUID or the exact name from "zebra projects --all".',
                implode("\n", $problems)
            ));
        }

        return $entityKeys;
    }

    /**
     * Compare two names, ignoring case and surrounding spaces.
     */
    public static function isSameName(string $a, string $b): bool
    {
        return mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    }

    /**
     * @param array<ProjectInterface> $projects
     * @return array<int, ProjectInterface>
     */
    private function find(array $projects, string $identifier): array
    {
        $needle = mb_strtolower(trim($identifier));
        if ($needle === '') {
            return [];
        }

        $rules = [
            static fn(ProjectInterface $project) => strtolower($project->entityKey->toString()) === $needle,
            static fn(ProjectInterface $project) => self::isSameName($project->name, $needle),
            static fn(ProjectInterface $project) => str_contains(mb_strtolower($project->name), $needle),
        ];
        foreach ($rules as $rule) {
            $matches = array_values(array_filter($projects, $rule));
            if ($matches !== []) {
                return $matches;
            }
        }

        return [];
    }
}
