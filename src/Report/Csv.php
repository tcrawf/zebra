<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Report;

/**
 * Prepares text for CSV output.
 */
final class Csv
{
    /**
     * Escape a text field. Numbers and dates must not be passed, because a negative number is not a formula.
     */
    public static function escape(string $text): string
    {
        // Spreadsheets run a cell that starts with one of these characters as a formula
        if (preg_match('/^[=+\-@\t\r]/', $text) === 1) {
            $text = "'" . $text;
        }

        return strpbrk($text, ",\"\r\n") === false ? $text : '"' . str_replace('"', '""', $text) . '"';
    }
}
