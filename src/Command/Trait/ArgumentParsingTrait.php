<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command\Trait;

use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Trait for parsing command arguments with +description syntax.
 */
trait ArgumentParsingTrait
{
    /**
     * Parse activity arguments and extract description from + syntax.
     * The activity comes first: "svv +fix the login" or "svv +"fix the login"". Everything after the first + belongs
     * to the description, so the activity cannot follow it. Without activity, "+ABC-1 more" is only a description.
     *
     * @param InputInterface $input
     * @return array{activity: string|null, description: string|null}
     * @throws InvalidArgumentException If there are words that belong neither to the activity nor to the description
     */
    protected function parseActivityArguments(InputInterface $input): array
    {
        $args = array_values((array) $input->getArgument('activity'));
        $firstPlusIndex = array_find_key($args, static fn(string $arg): bool => str_starts_with($arg, '+'));
        $activityArgs = array_slice($args, 0, $firstPlusIndex);
        $descriptionArgs = $firstPlusIndex === null ? [] : array_slice($args, $firstPlusIndex);

        if (count($activityArgs) > 1) {
            $activity = array_shift($activityArgs);
            throw new InvalidArgumentException(sprintf(
                'Unexpected words after the activity "%s": "%s". Put a + in front of the description: ' .
                'zebra %s %1$s +"%2$s". If the words belong to the activity or project name, put quotes around it.',
                $activity,
                implode(' ', $activityArgs),
                $this->getName()
            ));
        }

        $descriptionParts = array_filter(
            array_map(
                static fn(string $arg): string => str_starts_with($arg, '+') ? ltrim($arg, '+') : $arg,
                $descriptionArgs
            ),
            static fn(string $part): bool => $part !== ''
        );

        return [
            'activity' => $activityArgs[0] ?? null,
            'description' => $descriptionParts === [] ? null : implode(' ', $descriptionParts),
        ];
    }

    /**
     * Explain how to give the activity, because "+description activity" is read as a description only.
     */
    private function getActivityRequiredMessage(): string
    {
        return sprintf(
            'Activity is required. Put it before the description: zebra %s <activity> +"description"',
            $this->getName()
        );
    }
}
