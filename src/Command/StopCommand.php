<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Carbon\Carbon;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Command\Trait\ErrorOutputTrait;
use Tcrawf\Zebra\Command\Trait\StoppedFrameTrait;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Track\TrackInterface;

class StopCommand extends Command
{
    use StoppedFrameTrait;
    use ErrorOutputTrait;

    public function __construct(
        private readonly TrackInterface $track,
        private readonly FrameRepositoryInterface $frameRepository
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('stop')
            ->setDescription('Stop monitoring time for the current project')
            ->addOption('at', null, InputOption::VALUE_OPTIONAL, 'Stop time (ISO 8601 format)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $stopAt = null;
            if ($input->getOption('at') !== null) {
                $stopAt = Carbon::parse($input->getOption('at'));
            }

            $frame = $this->track->stop($stopAt);

            $this->writeStoppedFrame($io, $frame);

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
}
