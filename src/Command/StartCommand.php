<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Carbon\Carbon;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Command\Autocompletion\ActivityOrProjectAutocompletion;
use Tcrawf\Zebra\Command\PlainText;
use Tcrawf\Zebra\Command\Trait\ErrorOutputTrait;
use Tcrawf\Zebra\Command\Trait\RoleResolutionTrait;
use Tcrawf\Zebra\Command\Trait\StoppedFrameTrait;
use Tcrawf\Zebra\Command\Trait\TrackingInputTrait;
use Tcrawf\Zebra\Config\ConfigFileStorageInterface;
use Tcrawf\Zebra\Exception\FrameAlreadyStartedException;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Track\TrackInterface;
use Tcrawf\Zebra\User\UserRepositoryInterface;

class StartCommand extends Command
{
    use TrackingInputTrait;
    use RoleResolutionTrait;
    use StoppedFrameTrait;
    use ErrorOutputTrait;

    public function __construct(
        private readonly TrackInterface $track,
        private readonly ActivityRepositoryInterface $activityRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly FrameRepositoryInterface $frameRepository,
        private readonly ConfigFileStorageInterface $configStorage,
        private readonly ProjectRepositoryInterface $projectRepository,
        private readonly ActivityOrProjectAutocompletion $autocompletion
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('start')
            ->setDescription('Start tracking a new frame')
            ->addArgument(
                'activity',
                InputArgument::OPTIONAL | InputArgument::IS_ARRAY,
                'Activity alias or ID (use +description or +"description text" for frame description)'
            )
            ->addOption(
                'description',
                'd',
                InputOption::VALUE_OPTIONAL,
                'Frame description (alternative: use +description or +"description text" syntax)'
            )
            ->addOption('role', 'r', InputOption::VALUE_OPTIONAL, 'Role ID or name')
            ->addOption(
                'individual',
                null,
                InputOption::VALUE_NONE,
                'Mark frame as individual action (does not require a role)'
            )
            ->addOption('no-gap', null, InputOption::VALUE_NONE, 'Start immediately after previous frame ends')
            ->addOption('at', null, InputOption::VALUE_OPTIONAL, 'Start time (ISO 8601 format)')
            ->addOption('stop', null, InputOption::VALUE_NONE, 'Stop the running frame when the new one starts')
            ->addOption('activity', 'a', InputOption::VALUE_REQUIRED, 'Activity alias or ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            // Check if a frame is already started before prompting for activity
            $runningFrame = $this->track->getCurrent();
            $shouldStop = $input->getOption('stop') === true;
            if ($runningFrame !== null && !$shouldStop) {
                throw FrameAlreadyStartedException::with($runningFrame);
            }

            ['activity' => $activity, 'description' => $description] = $this->resolveActivityAndDescription(
                $input,
                $io
            );

            $gap = !$input->getOption('no-gap');
            $startAt = null;
            if ($input->getOption('at') !== null) {
                $startAt = Carbon::parse($input->getOption('at'));
            }

            $isIndividual = $input->getOption('individual') === true;
            $role = $isIndividual ? null : $this->resolveRole($input, $io, $activity);

            $frame = $this->track->start($activity, $description, $startAt, $gap, $isIndividual, $role, $shouldStop);

            $stoppedFrame = $runningFrame !== null ? $this->frameRepository->get($runningFrame->uuid) : null;
            if ($stoppedFrame !== null) {
                $this->writeStoppedFrame($io, $stoppedFrame);
            }

            $io->writeln('<info>Frame started successfully</info>');
            $io->writeln("<info>UUID: {$frame->uuid}</info>");
            $io->writeln('<info>Activity: ' . PlainText::format($frame->activity->name) . '</info>');
            if ($frame->isIndividual) {
                $io->writeln("<info>Type: Individual</info>");
            } else {
                $io->writeln('<info>Role: ' . PlainText::format($frame->role->name) . '</info>');
            }
            $io->writeln('<info>Description: ' . PlainText::format($frame->description) . '</info>');

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $this->writeException($io, $e);
            return Command::FAILURE;
        }
    }

    /**
     * Get activity repository instance.
     *
     * @return ActivityRepositoryInterface
     */
    protected function getActivityRepository(): ActivityRepositoryInterface
    {
        return $this->activityRepository;
    }

    /**
     * Get project repository instance.
     *
     * @return ProjectRepositoryInterface
     */
    protected function getProjectRepository(): ProjectRepositoryInterface
    {
        return $this->projectRepository;
    }

    /**
     * Get user repository instance.
     *
     * @return UserRepositoryInterface
     */
    protected function getUserRepository(): UserRepositoryInterface
    {
        return $this->userRepository;
    }

    /**
     * Get frame repository instance.
     *
     * @return FrameRepositoryInterface
     */
    protected function getFrameRepository(): FrameRepositoryInterface
    {
        return $this->frameRepository;
    }

    /**
     * Get config storage instance.
     *
     * @return ConfigFileStorageInterface
     */
    protected function getConfigStorage(): ConfigFileStorageInterface
    {
        return $this->configStorage;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('activity')) {
            $this->autocompletion->suggest($input, $suggestions);
        }
    }
}
