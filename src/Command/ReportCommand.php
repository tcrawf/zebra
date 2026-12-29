<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Command\Trait\CommandInputParserTrait;
use Tcrawf\Zebra\Command\Trait\DateRangeParserTrait;
use Tcrawf\Zebra\Command\Trait\PagerTrait;
use Tcrawf\Zebra\Command\Trait\ReportFramesTrait;
use Tcrawf\Zebra\Frame\FrameInterface;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Report\ReportServiceInterface;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;

class ReportCommand extends Command
{
    use CommandInputParserTrait;
    use DateRangeParserTrait;
    use PagerTrait;
    use ReportFramesTrait;

    public function __construct(
        private readonly FrameRepositoryInterface $frameRepository,
        private readonly ReportServiceInterface $reportService,
        private readonly TimezoneFormatter $timezoneFormatter,
        private readonly ProjectRepositoryInterface $projectRepository
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('report')
            ->setDescription('Display a report of the time spent on each project')
            ->addOption('from', 'f', InputOption::VALUE_OPTIONAL, 'Start date (ISO 8601 format)', null)
            ->addOption('to', 't', InputOption::VALUE_OPTIONAL, 'End date (ISO 8601 format)', null)
            ->addOption('day', 'd', InputOption::VALUE_NONE, 'Current day')
            ->addOption('week', 'w', InputOption::VALUE_NONE, 'Current week')
            ->addOption('month', 'm', InputOption::VALUE_NONE, 'Current month')
            ->addOption('year', 'y', InputOption::VALUE_NONE, 'Current year')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Format output as JSON')
            ->addOption('csv', null, InputOption::VALUE_NONE, 'Format output as CSV')
            ->addOption('pager', null, InputOption::VALUE_NONE, 'Use pager for output')
            ->addOption('no-pager', null, InputOption::VALUE_NONE, 'Do not use pager');
        $this->addFilterOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            [$from, $to] = $this->parseDateRange($input);

            $frames = $this->getFilteredFrames($input, $output, $from, $to);
            $runningFrame = $this->findRunningFrame($frames);
            $report = $this->reportService->generateReport($this->countUntilNow($frames, $runningFrame), $from, $to);

            $outputFormat = $this->getOutputFormat($input);
            $this->display(
                $this->formatOutput($report, $outputFormat, $runningFrame),
                $output,
                $outputFormat === 'plain' && $this->shouldUsePager($input)
            );

            return Command::SUCCESS;
        } catch (\Exception $e) {
            (new SymfonyStyle($input, $output))->getErrorStyle()->error(
                PlainText::removeControlSequences($e->getMessage())
            );
            return Command::FAILURE;
        }
    }

    /**
     * Override default pager behavior.
     * ReportCommand defaults to not using pager.
     */
    protected function getDefaultPagerBehavior(): bool
    {
        return false;
    }

    protected function getFrameRepository(): FrameRepositoryInterface
    {
        return $this->frameRepository;
    }

    protected function getProjectRepository(): ProjectRepositoryInterface
    {
        return $this->projectRepository;
    }

    /**
     * Format output based on format type.
     *
     * @param array<string, mixed> $report
     * @param string $format
     * @param FrameInterface|null $runningFrame The running frame, if its time is part of the report
     * @return string
     */
    private function formatOutput(array $report, string $format, ?FrameInterface $runningFrame): string
    {
        if ($format === 'csv') {
            return $this->reportService->formatCsv($report);
        }

        if ($format === 'json') {
            if ($runningFrame !== null) {
                $report['runningFrame'] = $runningFrame->uuid;
            }
            return $this->reportService->formatJson($report);
        }

        $lines = $this->reportService->formatPlainText($report);
        if ($runningFrame !== null) {
            $lines[] = sprintf(
                'Includes the time until now of the running frame %s (started %s).',
                $runningFrame->uuid,
                $this->timezoneFormatter->formatLocal($runningFrame->startTime, 'd M Y H:i')
            );
        }

        return implode("\n", $lines);
    }
}
