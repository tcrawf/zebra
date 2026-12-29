<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Carbon\Carbon;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Command\Autocompletion\ProjectAutocompletion;
use Tcrawf\Zebra\Command\Trait\CommandInputParserTrait;
use Tcrawf\Zebra\Command\Trait\DateRangeParserTrait;
use Tcrawf\Zebra\Command\Trait\FormattingTrait;
use Tcrawf\Zebra\Command\Trait\PagerTrait;
use Tcrawf\Zebra\Command\Trait\ProjectNameHelperTrait;
use Tcrawf\Zebra\Command\Trait\ReportFramesTrait;
use Tcrawf\Zebra\EntityKey\EntitySource;
use Tcrawf\Zebra\Frame\FrameInterface;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Report\Csv;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;

class LogCommand extends Command
{
    use CommandInputParserTrait;
    use DateRangeParserTrait;
    use FormattingTrait;
    use PagerTrait;
    use ProjectNameHelperTrait;
    use ReportFramesTrait;

    public function __construct(
        private readonly FrameRepositoryInterface $frameRepository,
        private readonly TimezoneFormatter $timezoneFormatter,
        private readonly ProjectRepositoryInterface $projectRepository,
        private readonly ProjectAutocompletion $autocompletion
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('log')
            ->setDescription('Display each recorded session during the given timespan')
            ->addOption('from', 'f', InputOption::VALUE_OPTIONAL, 'Start date (ISO 8601 format)', null)
            ->addOption('to', 't', InputOption::VALUE_OPTIONAL, 'End date (ISO 8601 format)', null)
            ->addOption('day', 'd', InputOption::VALUE_NONE, 'Current day')
            ->addOption('yesterday', null, InputOption::VALUE_NONE, 'Display frames for yesterday')
            ->addOption('week', 'w', InputOption::VALUE_NONE, 'Current week')
            ->addOption('month', 'm', InputOption::VALUE_NONE, 'Current month')
            ->addOption('year', 'y', InputOption::VALUE_NONE, 'Current year')
            ->addOption('local', 'l', InputOption::VALUE_NONE, 'Show only frames from local projects')
            ->addOption('reverse', null, InputOption::VALUE_NONE, 'Reverse order')
            ->addOption('no-reverse', null, InputOption::VALUE_NONE, 'Do not reverse order')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Format output as JSON')
            ->addOption('csv', null, InputOption::VALUE_NONE, 'Format output as CSV')
            ->addOption('pager', null, InputOption::VALUE_NONE, 'Use pager for output')
            ->addOption('no-pager', null, InputOption::VALUE_NONE, 'Do not use pager');
        $this->addFilterOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            // Parse date range
            [$from, $to] = $this->parseDateRange($input);

            $frames = $this->getFilteredFrames($input, $output, $from, $to);
            $reverse = $this->shouldReverse($input);

            // Filter to local projects only if --local option is set
            $localOnly = $input->getOption('local');
            if ($localOnly) {
                $frames = array_filter(
                    $frames,
                    static fn(FrameInterface $frame) => $frame->activity->projectEntityKey->source
                        === EntitySource::Local
                );
            }

            // Format output
            $outputFormat = $this->getOutputFormat($input);
            $outputContent = $this->formatOutput($frames, $from, $to, $outputFormat, $reverse);

            $this->display($outputContent, $output, $outputFormat === 'plain' && $this->shouldUsePager($input));

            return Command::SUCCESS;
        } catch (\Exception $e) {
            (new SymfonyStyle($input, $output))->getErrorStyle()->error(
                PlainText::removeControlSequences($e->getMessage())
            );
            return Command::FAILURE;
        }
    }

    /**
     * Override default reverse order behavior.
     * LogCommand defaults to chronological order (oldest first).
     */
    protected function getDefaultReverseOrder(): bool
    {
        return false;
    }

    /**
     * Format output based on format type.
     *
     * @param array<FrameInterface> $frames
     * @param Carbon $from
     * @param Carbon $to
     * @param string $format
     * @param bool $reverse
     * @return string
     */
    private function formatOutput(array $frames, Carbon $from, Carbon $to, string $format, bool $reverse): string
    {
        // Sort frames by start time
        usort($frames, static fn($a, $b) => $a->startTime->timestamp <=> $b->startTime->timestamp);

        if ($reverse) {
            $frames = array_reverse($frames);
        }

        return match ($format) {
            'json' => $this->formatJson($frames),
            'csv' => $this->formatCsv($frames),
            default => $this->formatPlainText($frames, $reverse),
        };
    }

    /**
     * Format frames as JSON.
     *
     * @param array<FrameInterface> $frames
     * @return string
     */
    private function formatJson(array $frames): string
    {
        $data = array_map(function ($frame) {
            $startLocal = $this->timezoneFormatter->toLocal($frame->startTime);
            $stopLocal = $frame->stopTime !== null
                ? $this->timezoneFormatter->toLocal($frame->stopTime)
                : null;

            return [
                'id' => $frame->uuid,
                'start' => $startLocal->toIso8601String(),
                'stop' => $stopLocal?->toIso8601String(),
                'project' => $this->getProjectName($frame),
                'activity' => $frame->activity->name,
                'issue_keys' => $frame->issueKeys,
                'duration' => $frame->getDuration(),
            ];
        }, $frames);

        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Format frames as CSV.
     *
     * @param array<FrameInterface> $frames
     * @return string
     */
    private function formatCsv(array $frames): string
    {
        $lines = [];
        $lines[] = 'id,start,stop,project,activity,issue_keys';

        foreach ($frames as $frame) {
            $startLocal = $this->timezoneFormatter->toLocal($frame->startTime);
            $stopLocal = $frame->stopTime !== null
                ? $this->timezoneFormatter->toLocal($frame->stopTime)
                : null;

            $lines[] = sprintf(
                '%s,%s,%s,%s,%s,%s',
                $frame->uuid,
                $startLocal->toIso8601String(),
                $stopLocal?->toIso8601String() ?? '',
                Csv::escape($this->getProjectName($frame)),
                Csv::escape($frame->activity->name),
                Csv::escape(implode(', ', $frame->issueKeys))
            );
        }

        return implode("\n", $lines);
    }

    /**
     * Format frames as plain text.
     *
     * @param array<FrameInterface> $frames
     * @param bool $reverse
     * @return string
     */
    private function formatPlainText(array $frames, bool $reverse): string
    {
        if (empty($frames)) {
            return 'No frames found.';
        }

        // Group by day
        $framesByDay = [];
        foreach ($frames as $frame) {
            $day = $this->timezoneFormatter->toLocal($frame->startTime)->startOfDay();
            $dayKey = $day->format('Y-m-d');

            if (!isset($framesByDay[$dayKey])) {
                $framesByDay[$dayKey] = [
                    'day' => $day,
                    'frames' => [],
                ];
            }

            $framesByDay[$dayKey]['frames'][] = $frame;
        }

        // Sort days - reverse order if $reverse is true
        if ($reverse) {
            krsort($framesByDay);
        } else {
            ksort($framesByDay);
        }

        $lines = [];
        foreach ($framesByDay as $dayData) {
            $day = $dayData['day'];
            $dayFrames = $dayData['frames'];

            // Calculate daily total
            $dailyTotal = 0;
            foreach ($dayFrames as $frame) {
                $duration = $frame->getDuration();
                if ($duration !== null) {
                    $dailyTotal += $duration;
                }
            }

            $dailyTotalFormatted = $this->formatDurationWithoutSeconds($dailyTotal);
            $lines[] = sprintf('%s (%s)', $day->format('l d F Y'), $dailyTotalFormatted);

            // Sort frames within day by start time - always chronological (oldest first)
            usort($dayFrames, static fn($a, $b) => $a->startTime->timestamp <=> $b->startTime->timestamp);

            // Format frames in table format
            $dayLines = $this->formatFramesAsTable($dayFrames);
            $lines = array_merge($lines, $dayLines);

            $lines[] = ''; // Empty line between days
        }

        return implode("\n", $lines);
    }

    protected function getFrameRepository(): FrameRepositoryInterface
    {
        return $this->frameRepository;
    }

    /**
     * Get project repository instance.
     */
    protected function getProjectRepository(): ProjectRepositoryInterface
    {
        return $this->projectRepository;
    }

    /**
     * Get activity display name for log output.
     * Uses activity alias if available, otherwise shows activity name.
     *
     * @param FrameInterface $frame
     * @return string
     */
    private function getActivityDisplay(FrameInterface $frame): string
    {
        $activityAlias = $frame->activity->alias ?? '';
        if ($activityAlias !== '') {
            return $activityAlias;
        }

        return $frame->activity->name;
    }

    /**
     * Format frames as table with columns: UUID, Time frame, Duration, Activity, Description.
     *
     * @param array<FrameInterface> $frames
     * @return array<string>
     */
    private function formatFramesAsTable(array $frames): array
    {
        if (empty($frames)) {
            return [];
        }

        $rows = [];
        foreach ($frames as $frame) {
            $startLocal = $this->timezoneFormatter->toLocal($frame->startTime);
            $stopLocal = $frame->stopTime !== null
                ? $this->timezoneFormatter->toLocal($frame->stopTime)
                : null;

            $timeFrame = sprintf(
                '%s - %s',
                $startLocal->format('H:i'),
                $stopLocal?->format('H:i') ?? '--:--'
            );

            $duration = $frame->getDuration();
            $durationFormatted = $duration !== null
                ? $this->formatDurationWithoutSeconds($duration)
                : 'N/A';

            $activityDisplay = $this->getActivityDisplay($frame);
            $description = $frame->description !== '' ? $frame->description : '';

            $rows[] = [
                'uuid' => $frame->uuid,
                'timeFrame' => $timeFrame,
                'duration' => $durationFormatted,
                'activity' => $activityDisplay,
                'description' => $description,
            ];
        }

        return $this->formatSimpleTable($rows);
    }

    /**
     * Format rows as a simple table (same style as RolesCommand).
     * Renders to a buffer and returns as array of strings for pager compatibility.
     * Wraps description field at 50 characters.
     *
     * @param array<array<string, string>> $rows
     * @return array<string>
     */
    private function formatSimpleTable(array $rows): array
    {
        if (empty($rows)) {
            return [];
        }

        $bufferedOutput = new BufferedOutput();
        $table = new Table($bufferedOutput);
        $table->setHeaders(['UUID', 'Time frame', 'Duration', 'Activity', 'Description']);

        $descriptionWidth = 50;

        foreach ($rows as $row) {
            // Wrap description
            $descriptionLines = $this->wrapDescription(
                PlainText::removeControlSequences($row['description']),
                $descriptionWidth
            );

            // Create rows for each description line
            foreach ($descriptionLines as $lineIndex => $descriptionLine) {
                if ($lineIndex === 0) {
                    // First line includes all other columns
                    $table->addRow([
                        $row['uuid'],
                        $row['timeFrame'],
                        $row['duration'],
                        PlainText::format($row['activity']),
                        PlainText::format($descriptionLine),
                    ]);
                } else {
                    // Subsequent lines only show description (other columns empty)
                    $table->addRow([
                        '',
                        '',
                        '',
                        '',
                        PlainText::format($descriptionLine),
                    ]);
                }
            }
        }

        $table->setColumnMaxWidth(4, $descriptionWidth);
        $table->render();

        $renderedTable = $bufferedOutput->fetch();
        return explode("\n", rtrim($renderedTable, "\n"));
    }

    /**
     * Wrap description text at specified width, trying to break on words.
     *
     * @param string $text
     * @param int $width
     * @return array<string>
     */
    private function wrapDescription(string $text, int $width): array
    {
        if (mb_strlen($text) <= $width) {
            return [$text];
        }

        $lines = [];
        $remaining = $text;

        while (mb_strlen($remaining) > $width) {
            // Try to find a word boundary (space, comma, etc.) before the width limit
            $breakPos = $width;
            $foundBreak = false;

            // Look for word boundaries (space, comma, semicolon, period) going backwards from width
            for ($i = min($width, mb_strlen($remaining)); $i > 0; $i--) {
                $char = mb_substr($remaining, $i - 1, 1);
                if (in_array($char, [' ', ',', ';', '.', ':', '!', '?'], true)) {
                    $breakPos = $i;
                    $foundBreak = true;
                    break;
                }
            }

            // Extract line up to break point
            $line = mb_substr($remaining, 0, $breakPos);
            $remaining = mb_substr($remaining, $breakPos);

            // Trim leading whitespace from remaining text
            $remaining = ltrim($remaining);

            $lines[] = $line;
        }

        // Add remaining text if any
        if (mb_strlen($remaining) > 0) {
            $lines[] = $remaining;
        }

        return $lines;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        // Handle both long and short option names for project
        if ($input->mustSuggestOptionValuesFor('project') || $input->mustSuggestOptionValuesFor('p')) {
            $this->autocompletion->suggest($input, $suggestions);
        }
        // Handle ignore-project option
        if ($input->mustSuggestOptionValuesFor('ignore-project')) {
            $this->autocompletion->suggest($input, $suggestions);
        }
    }
}
