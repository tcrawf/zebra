<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command\Trait;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Tcrawf\Zebra\Frame\Frame;
use Tcrawf\Zebra\Frame\FrameInterface;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Project\ProjectResolver;
use Tcrawf\Zebra\Uuid\Uuid;

/**
 * Selects the frames for log, report and aggregate, so that all of them apply the filter options in the same way.
 */
trait ReportFramesTrait
{
    use UnreadableFramesTrait;

    private function addFilterOptions(): void
    {
        $isList = InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY;
        $this
            ->addOption('project', 'p', $isList, 'Only include these projects (name, ID or UUID)')
            ->addOption('ignore-project', null, $isList, 'Exclude these projects (name, ID or UUID)')
            ->addOption('issue-key', null, $isList, 'Filter by issue keys')
            ->addOption('ignore-issue-key', null, $isList, 'Exclude issue keys')
            ->addOption('current', null, InputOption::VALUE_NONE, 'Include the running frame')
            ->addOption('no-current', null, InputOption::VALUE_NONE, 'Do not include the running frame');
    }

    /**
     * Get the frames that match the filter options, including the running frame if --current is set.
     *
     * @return array<FrameInterface>
     */
    private function getFilteredFrames(
        InputInterface $input,
        OutputInterface $output,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $projects = new ProjectResolver($this->getProjectRepository());
        $frames = $this->getFrameRepository()->filter(
            $projects->resolve($input->getOption('project')),
            $input->getOption('issue-key'),
            $projects->resolve($input->getOption('ignore-project')),
            $input->getOption('ignore-issue-key'),
            $from,
            $to,
            true, // include partial frames
            $input->getOption('current')
        );
        $this->warnAboutUnreadableFrames($this->getFrameRepository(), $output);

        return $frames;
    }

    /**
     * Find the running frame among the filtered frames.
     * A stored frame without a stop time is damaged and must not be counted until now.
     *
     * @param array<FrameInterface> $frames
     */
    private function findRunningFrame(array $frames): ?FrameInterface
    {
        $activeFrames = array_filter($frames, static fn(FrameInterface $frame) => $frame->isActive());
        $currentUuid = $activeFrames === [] ? null : $this->getFrameRepository()->getCurrent()?->uuid;

        return array_find($activeFrames, static fn(FrameInterface $frame) => $frame->uuid === $currentUuid);
    }

    /**
     * Replace the running frame with a copy that ends now, so that its time so far is counted.
     *
     * @param array<FrameInterface> $frames
     * @return array<FrameInterface>
     */
    private function countUntilNow(array $frames, ?FrameInterface $runningFrame): array
    {
        if ($runningFrame === null) {
            return $frames;
        }

        $copy = new Frame(
            Uuid::fromHex($runningFrame->uuid),
            $runningFrame->startTime,
            Carbon::now()->max($runningFrame->startTime),
            $runningFrame->activity,
            $runningFrame->isIndividual,
            $runningFrame->roleId,
            $runningFrame->description,
            $runningFrame->updatedAt
        );

        return array_map(
            static fn(FrameInterface $frame) => $frame === $runningFrame ? $copy : $frame,
            $frames
        );
    }

    abstract protected function getFrameRepository(): FrameRepositoryInterface;

    abstract protected function getProjectRepository(): ProjectRepositoryInterface;
}
