<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command\Trait;

use Carbon\Carbon;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Trait for parsing date ranges from command input options.
 *
 * Supports various date shortcuts (year, month, week, day, today, yesterday)
 * and custom date ranges via --from and --to options.
 */
trait DateRangeParserTrait
{
    /**
     * Parse date range from input options.
     *
     * @param InputInterface $input
     * @return array{Carbon, Carbon}
     */
    private function parseDateRange(InputInterface $input): array
    {
        $now = Carbon::now();

        // Check for shortcuts first (mutually exclusive)
        // Use hasOption to check if option exists before calling getOption
        if ($input->hasOption('year') && $input->getOption('year')) {
            $from = $now->copy()->startOfYear();
            $to = $now->copy()->endOfYear();
        } elseif ($input->hasOption('month') && $input->getOption('month')) {
            $from = $now->copy()->startOfMonth();
            $to = $now->copy()->endOfMonth();
        } elseif ($input->hasOption('week') && $input->getOption('week')) {
            $from = $now->copy()->startOfWeek();
            $to = $now->copy()->endOfWeek();
        } elseif ($input->hasOption('yesterday') && $input->getOption('yesterday')) {
            $yesterday = $now->copy()->subDay();
            $from = $yesterday->copy()->startOfDay();
            $to = $yesterday->copy()->endOfDay();
        } elseif ($input->hasOption('day') && $input->getOption('day')) {
            $from = $now->copy()->startOfDay();
            $to = $now->copy()->endOfDay();
        } else {
            // Use --from and --to options
            $fromStr = $input->getOption('from');
            $toStr = $input->getOption('to');

            if ($fromStr !== null) {
                $from = Carbon::parse($fromStr);
            } else {
                $from = $now->copy()->subDays(7)->startOfDay();
            }

            if ($toStr !== null) {
                $to = $this->parseEndDate($toStr);
            } else {
                $to = $now->copy()->endOfDay();
            }
        }

        // Convert to UTC for comparison with frames stored in UTC
        return [$from->utc(), $to->utc()];
    }

    /**
     * Parse the --to option. A date without a time includes the whole day.
     *
     * @param string $value
     * @return Carbon
     */
    private function parseEndDate(string $value): Carbon
    {
        $date = Carbon::parse($value);
        $parts = date_parse($value);

        $isDayName = in_array(strtolower(trim($value)), ['today', 'yesterday', 'tomorrow'], true)
            || isset($parts['relative']['weekday']);
        $isDateWithoutTime = $parts['hour'] === false && $parts['day'] !== false;

        return $isDayName || $isDateWithoutTime ? $date->endOfDay() : $date;
    }
}
