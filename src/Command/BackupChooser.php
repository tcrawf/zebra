<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Backup\Backup;

/**
 * Lets the user choose one of several backups.
 */
final class BackupChooser
{
    /**
     * @param list<Backup> $backups
     * @return Backup|null Null if no backup could be chosen, the reason was printed
     */
    public static function choose(
        SymfonyStyle $io,
        InputInterface $input,
        string $prompt,
        array $backups
    ): ?Backup {
        if (!$input->isInteractive()) {
            $io->error('Backup selection requires interactive mode. Please provide backup filename as argument.');
            return null;
        }

        $choices = [];
        foreach ($backups as $backup) {
            $label = PlainText::format(sprintf('[%s] %s', $backup->type->value, $backup->describe()));
            // Names that differ only in removed control characters
            while (isset($choices[$label])) {
                $label .= ' (another file)';
            }
            $choices[$label] = $backup;
        }

        $question = new ChoiceQuestion($prompt, array_keys($choices));
        $question->setErrorMessage('Invalid backup selection: %s');

        try {
            return $choices[$io->askQuestion($question)] ?? null;
        } catch (\Exception $e) {
            $io->error('Failed to read input: ' . PlainText::removeControlSequences($e->getMessage()));
            return null;
        }
    }
}
