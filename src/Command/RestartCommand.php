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
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Activity\ActivityInterface;
use Tcrawf\Zebra\Command\Autocompletion\FrameAutocompletion;
use Tcrawf\Zebra\Command\Trait\ErrorOutputTrait;
use Tcrawf\Zebra\Command\Trait\FrameResolutionTrait;
use Tcrawf\Zebra\Command\Trait\RoleResolutionTrait;
use Tcrawf\Zebra\Command\Trait\StoppedFrameTrait;
use Tcrawf\Zebra\Config\ConfigFileStorageInterface;
use Tcrawf\Zebra\Exception\FrameAlreadyStartedException;
use Tcrawf\Zebra\Frame\FrameFormatter;
use Tcrawf\Zebra\Frame\FrameInterface;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Role\RoleInterface;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;
use Tcrawf\Zebra\Track\TrackInterface;
use Tcrawf\Zebra\User\UserRepositoryInterface;

class RestartCommand extends Command
{
    use FrameResolutionTrait;
    use RoleResolutionTrait;
    use StoppedFrameTrait;
    use ErrorOutputTrait;

    public function __construct(
        private readonly TrackInterface $track,
        private readonly FrameRepositoryInterface $frameRepository,
        private readonly FrameAutocompletion $autocompletion,
        private readonly TimezoneFormatter $timezoneFormatter,
        private readonly UserRepositoryInterface $userRepository,
        private readonly ConfigFileStorageInterface $configStorage
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('restart')
            ->setDescription('Restart monitoring time for a previously stopped project')
            ->addArgument(
                'frame',
                InputArgument::OPTIONAL,
                'Frame UUID or index (-1 for last, -2 for second-to-last)',
                '-1'
            )
            ->addOption(
                'frame',
                'f',
                InputOption::VALUE_OPTIONAL,
                'Frame UUID to restart, or omit value to select from today\'s frames'
            )
            ->addOption('at', null, InputOption::VALUE_OPTIONAL, 'Start time (ISO 8601 format)')
            ->addOption('no-gap', null, InputOption::VALUE_NONE, 'Start immediately after previous frame ends')
            ->addOption('stop', null, InputOption::VALUE_NONE, 'Stop the running frame when the restarted one starts')
            ->addOption('no-stop', null, InputOption::VALUE_NONE, 'Do not stop current frame before restarting');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            // Check this before prompting for a frame
            $runningFrame = $this->frameRepository->getCurrent();
            $shouldStop = $input->getOption('stop') === true;
            if ($runningFrame !== null && !$shouldStop) {
                throw FrameAlreadyStartedException::with($runningFrame);
            }

            // --frame without a value shows an interactive list, otherwise the option wins over the argument
            $hasFrameOption = $input->hasParameterOption('--frame') || $input->hasParameterOption('-f');
            $frameIdentifier = $hasFrameOption ? $input->getOption('frame') : $input->getArgument('frame');
            if ($frameIdentifier === null || $frameIdentifier === '') {
                $frame = $this->selectFrameFromToday($io, $input);
                if ($frame === null) {
                    return Command::FAILURE;
                }
            } else {
                $frame = $this->resolveFrame($frameIdentifier);
                if ($frame === null) {
                    $io->writeln('<fg=red>Frame \'' . PlainText::format($frameIdentifier) . '\' not found</fg=red>');
                    return Command::FAILURE;
                }
            }

            $startAt = null;
            if ($input->getOption('at') !== null) {
                $startAt = Carbon::parse($input->getOption('at'));
            }

            $gap = !$input->getOption('no-gap');

            // Restart with the same activity, description, isIndividual, and role
            // Assert that activity is an Activity instance (not just ActivityInterface)
            $activity = $frame->activity;
            if (!($activity instanceof \Tcrawf\Zebra\Activity\Activity)) {
                throw new \RuntimeException('Frame activity must be an Activity instance');
            }
            $restartedFrame = $this->track->start(
                $activity,
                $frame->description,
                $startAt,
                $gap,
                $frame->isIndividual,
                $this->getRoleForRestart($frame, $activity, $input, $io),
                $shouldStop
            );

            $stoppedFrame = $runningFrame !== null ? $this->frameRepository->get($runningFrame->uuid) : null;
            if ($stoppedFrame !== null) {
                $this->writeStoppedFrame($io, $stoppedFrame);
            }

            $io->writeln('<info>Frame restarted successfully</info>');
            $io->writeln("<info>UUID: {$restartedFrame->uuid}</info>");
            $io->writeln('<info>Activity: ' . PlainText::format($restartedFrame->activity->name) . '</info>');
            $io->writeln('<info>Description: ' . PlainText::format($restartedFrame->description) . '</info>');

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $this->writeException($io, $e);
            return Command::FAILURE;
        }
    }

    /**
     * Use the role of the frame, unless the user no longer has it.
     */
    private function getRoleForRestart(
        FrameInterface $frame,
        ActivityInterface $activity,
        InputInterface $input,
        SymfonyStyle $io
    ): ?RoleInterface {
        if ($frame->roleId === null) {
            return null;
        }

        $role = $this->userRepository->getCurrentUserRoleById($frame->roleId);
        if ($role === null) {
            $io->writeln('<comment>You no longer have the role of this frame.</comment>');
            $role = $this->resolveDefaultRole($input, $io, $activity);
        }

        return $role;
    }

    /**
     * Select a frame interactively from today's frames.
     *
     * @param SymfonyStyle $io
     * @param InputInterface $input
     * @return FrameInterface|null
     */
    private function selectFrameFromToday(SymfonyStyle $io, InputInterface $input): ?FrameInterface
    {
        // Check if input is interactive
        if (!$input->isInteractive()) {
            $io->error('Frame selection requires interactive mode. Please provide frame UUID with --frame option.');
            return null;
        }

        // Get frames from today
        $now = Carbon::now();
        $todayStart = $now->copy()->startOfDay()->utc();
        $todayEnd = $now->copy()->endOfDay()->utc();

        $todayFrames = $this->frameRepository->getByDateRange($todayStart, $todayEnd);

        if (empty($todayFrames)) {
            $io->writeln('<fg=red>No frames found for today.</fg=red>');
            return null;
        }

        // Sort by start time, descending (most recent first)
        usort($todayFrames, static function ($a, $b) {
            return $b->startTime->timestamp <=> $a->startTime->timestamp;
        });

        // Build options for choice question
        $frameOptions = [];
        $frameMap = [];

        foreach ($todayFrames as $frame) {
            $startLocal = $this->timezoneFormatter->toLocal($frame->startTime);
            $stopLocal = $frame->stopTime !== null
                ? $this->timezoneFormatter->toLocal($frame->stopTime)
                : null;

            $timeFrame = sprintf(
                '%s - %s',
                $startLocal->format('H:i'),
                $stopLocal?->format('H:i') ?? '--:--'
            );

            $durationFormatted = FrameFormatter::getDurationFormatted($frame) ?? 'N/A';

            $activityDisplay = $frame->activity->alias ?? $frame->activity->name;
            $description = $frame->description !== '' ? $frame->description : '(no description)';

            $displayName = sprintf(
                '%s | %s | %s | %s | %s',
                $frame->uuid,
                $timeFrame,
                $durationFormatted,
                $activityDisplay,
                $description
            );

            $displayName = PlainText::format($displayName);
            $frameOptions[] = $displayName;
            $frameMap[$displayName] = $frame;
        }

        $question = new ChoiceQuestion(
            'Please select a frame to restart:',
            $frameOptions
        );
        $question->setErrorMessage('Invalid frame selection: %s');

        try {
            $selectedOption = $io->askQuestion($question);
            return $frameMap[$selectedOption] ?? null;
        } catch (\Exception $e) {
            $io->error('Failed to read input: ' . PlainText::removeControlSequences($e->getMessage()));
            return null;
        }
    }

    protected function getFrameRepository(): FrameRepositoryInterface
    {
        return $this->frameRepository;
    }

    protected function getUserRepository(): UserRepositoryInterface
    {
        return $this->userRepository;
    }

    protected function getConfigStorage(): ConfigFileStorageInterface
    {
        return $this->configStorage;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('frame')) {
            $this->autocompletion->suggest($input, $suggestions);
        }

        // Handle both long and short option names
        if ($input->mustSuggestOptionValuesFor('frame') || $input->mustSuggestOptionValuesFor('f')) {
            $this->autocompletion->suggest($input, $suggestions);
        }
    }
}
