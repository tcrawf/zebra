<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command\Trait;

/**
 * Trait for common formatting utilities.
 */
trait FormattingTrait
{
    /**
     * Format duration in seconds to human-readable format, rounded to the nearest minute.
     * Cutting off the seconds would make the rows add up to clearly less than their total.
     *
     * @param int $seconds
     * @return string
     */
    private function formatDurationWithoutSeconds(int $seconds): string
    {
        $totalMinutes = (int) round($seconds / 60);
        $hours = intdiv($totalMinutes, 60);
        $minutes = $totalMinutes % 60;

        return $hours > 0 ? sprintf('%dh %dm', $hours, $minutes) : sprintf('%dm', $minutes);
    }

    /**
     * Abbreviate project name to specified maximum length.
     *
     * @param string $name
     * @param int $maxLength
     * @return string
     */
    private function abbreviateProjectName(string $name, int $maxLength = 20): string
    {
        if (mb_strlen($name) <= $maxLength) {
            return $name;
        }

        return mb_substr($name, 0, $maxLength);
    }

    /**
     * Remove exact duplicate descriptions from an array, preserving order.
     *
     * @param array<string> $descriptions
     * @return array<string>
     */
    private function deduplicateDescriptions(array $descriptions): array
    {
        $seen = [];
        $result = [];

        foreach ($descriptions as $description) {
            if (!in_array($description, $seen, true)) {
                $seen[] = $description;
                $result[] = $description;
            }
        }

        return $result;
    }
}
