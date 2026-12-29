<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command\Trait;

use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Activity\Activity;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\IssueKey\IssueKeyExtractor;

/**
 * Trait for commands that create a frame from "<activity> +description".
 */
trait TrackingInputTrait
{
    use ArgumentParsingTrait;
    use ActivityResolutionTrait;

    /**
     * Get the activity and the description for a new frame.
     * Without an activity, the last one with the same issue keys as in the description is used.
     *
     * @param InputInterface $input
     * @param SymfonyStyle $io
     * @return array{activity: Activity, description: string|null}
     * @throws RuntimeException If no activity is given or found
     */
    private function resolveActivityAndDescription(InputInterface $input, SymfonyStyle $io): array
    {
        $arguments = $this->parseActivityArguments($input);
        $description = $arguments['description'] ?? $input->getOption('description');
        $identifier = $arguments['activity'] ?? $input->getOption('activity');

        $issueKeys = $identifier === null ? IssueKeyExtractor::extract($description ?? '') : [];
        $activity = $issueKeys !== []
            ? $this->getFrameRepository()->getLastActivityForIssueKeys($issueKeys)
            : null;

        if ($activity === null) {
            if ($identifier === null && $input->isInteractive()) {
                $identifier = $io->ask('No activity specified. Search for activity', '');
            }
            if ($identifier === null || $identifier === '') {
                throw new RuntimeException($this->getActivityRequiredMessage());
            }

            $activity = $this->resolveActivity($identifier, $io);
            if ($activity === null) {
                throw new RuntimeException("Activity '{$identifier}' not found");
            }
        }

        if (!($activity instanceof Activity)) {
            throw new \RuntimeException('Activity must be an instance of Activity');
        }

        return ['activity' => $activity, 'description' => $description];
    }

    abstract protected function getFrameRepository(): FrameRepositoryInterface;
}
