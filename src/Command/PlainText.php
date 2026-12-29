<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Prepares text that comes from the user, a data file or the API for console output.
 */
final class PlainText
{
    /**
     * Remove control sequences and escape console markup, so that the text is shown literally.
     * Use it for every description, name, note, option value and exception message that is written
     * to the console as part of a formatted message, a table cell or a question.
     * Message blocks of SymfonyStyle (error, success, warning, info, note) escape markup themselves and need
     * removeControlSequences() instead.
     * JSON and CSV need OutputInterface::OUTPUT_RAW instead.
     */
    public static function format(?string $text): string
    {
        return OutputFormatter::escape(self::removeControlSequences($text ?? ''));
    }

    /**
     * Remove everything that a terminal could interpret, except line breaks and tabs.
     */
    public static function removeControlSequences(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');

        return (string) preg_replace(
            // OSC, DCS, SOS, PM and APC sequences including their content, e.g. the window title
            '/(?:\x1b[\]PX^_]|[\x{90}\x{98}\x{9d}-\x{9f}])[^\x07\x1b\x{9c}]*(?:\x07|\x1b\\\\|\x{9c})?'
            // CSI sequences, e.g. colours and cursor movements
            . '|(?:\x1b\[|\x{9b})[0-?]*[ -\/]*[@-~]?'
            // Other escape sequences and single control characters
            . '|\x1b[ -\/]*[0-~]?|\r(?!\n)|[\x00-\x08\x0b\x0c\x0e-\x1f\x7f\x{80}-\x{9f}]/u',
            '',
            $text
        );
    }
}
