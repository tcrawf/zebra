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
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Command\Autocompletion\FrameAutocompletion;
use Tcrawf\Zebra\Command\Trait\ErrorOutputTrait;
use Tcrawf\Zebra\Command\Trait\FrameResolutionTrait;
use Tcrawf\Zebra\Command\Trait\TimesheetWarningTrait;
use Tcrawf\Zebra\Frame\FrameFormatter;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Timesheet\LocalTimesheetRepositoryInterface;

class RemoveCommand extends Command
{
    use FrameResolutionTrait;
    use TimesheetWarningTrait;
    use ErrorOutputTrait;

    public function __construct(
        private readonly FrameRepositoryInterface $frameRepository,
        private readonly FrameAutocompletion $autocompletion,
        private readonly LocalTimesheetRepositoryInterface $timesheetRepository
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('remove')
            ->setDescription('Remove a frame')
            ->addArgument('frame', InputArgument::REQUIRED, 'Frame UUID or index (-1 for last, -2 for second-to-last)')
            ->addOption('force', 'f', InputOption::VALUE_NONE, "Don't ask for confirmation");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $frameIdentifier = $input->getArgument('frame');
        $frame = $this->resolveFrame($frameIdentifier);

        if ($frame === null) {
            $io->writeln('<fg=red>Frame \'' . PlainText::format($frameIdentifier) . '\' not found</fg=red>');
            return Command::FAILURE;
        }

        $force = $input->getOption('force');

        if (!$force && !$input->isInteractive()) {
            return $this->failWithoutConfirmation($io);
        }

        $this->warnAboutTimesheets($io, $frame);

        if (!$force) {
            $confirmed = $io->confirm(
                sprintf(
                    'Are you sure you want to remove frame %s (Activity: %s, Start: %s)?',
                    $frame->uuid,
                    PlainText::format($frame->activity->name),
                    FrameFormatter::formatStart($frame)->toDateTimeString()
                ),
                false
            );

            // Symfony switches interaction off when the input ends before an answer, e.g. with "< /dev/null"
            if (!$confirmed && !$input->isInteractive()) {
                return $this->failWithoutConfirmation($io);
            }

            if (!$confirmed) {
                $io->info('Frame removal cancelled.');
                return Command::SUCCESS;
            }
        }

        try {
            $this->frameRepository->remove($frame->uuid);
            $io->writeln('<info>Frame removed successfully.</info>');
            return Command::SUCCESS;
        } catch (\Exception $e) {
            $this->writeException($io, $e);
            return Command::FAILURE;
        }
    }

    protected function getFrameRepository(): FrameRepositoryInterface
    {
        return $this->frameRepository;
    }

    protected function getTimesheetRepository(): LocalTimesheetRepositoryInterface
    {
        return $this->timesheetRepository;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('frame')) {
            $this->autocompletion->suggest($input, $suggestions);
        }
    }

    private function failWithoutConfirmation(SymfonyStyle $io): int
    {
        $io->writeln('<fg=red>The frame was not removed. Use --force to remove it without confirmation.</fg=red>');

        return Command::FAILURE;
    }
}
