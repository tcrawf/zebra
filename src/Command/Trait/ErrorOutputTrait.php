<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command\Trait;

use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Command\PlainText;
use Tcrawf\Zebra\Exception\TrackException;

/**
 * Trait for showing why a command failed.
 */
trait ErrorOutputTrait
{
    private function writeException(SymfonyStyle $io, \Exception $e): void
    {
        // These exceptions tell the user what to do, all others are unexpected
        $isExplained = $e instanceof TrackException || $e instanceof ExceptionInterface;
        $io->writeln(sprintf(
            '<fg=red>%s%s</fg=red>',
            $isExplained ? '' : 'An error occurred: ',
            PlainText::format($e->getMessage())
        ));
    }
}
