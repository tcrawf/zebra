<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command\Trait;

use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Tcrawf\Zebra\Command\PlainText;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;

/**
 * Warns about frames that were left out because their data is damaged.
 */
trait UnreadableFramesTrait
{
    /**
     * Call this after the frames were loaded. The warning goes to stderr to keep JSON and CSV output intact.
     *
     * @param FrameRepositoryInterface $frameRepository
     * @param OutputInterface $output
     * @return void
     */
    private function warnAboutUnreadableFrames(FrameRepositoryInterface $frameRepository, OutputInterface $output): void
    {
        $uuids = $frameRepository->getUnreadableFrameUuids();
        if ($uuids === []) {
            return;
        }

        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $errorOutput->writeln(sprintf(
            '<comment>Warning: %d frame(s) could not be read and are missing here: %s. ' .
            'Check their data in ~/.zebra/frames.json.</comment>',
            count($uuids),
            PlainText::format(implode(', ', $uuids))
        ));
    }
}
