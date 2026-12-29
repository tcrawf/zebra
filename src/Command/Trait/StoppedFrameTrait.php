<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command\Trait;

use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Command\PlainText;
use Tcrawf\Zebra\Frame\FrameFormatter;
use Tcrawf\Zebra\Frame\FrameInterface;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;

/**
 * Trait for commands that stop the running frame.
 */
trait StoppedFrameTrait
{
    private function writeStoppedFrame(SymfonyStyle $io, FrameInterface $frame): void
    {
        $io->writeln('<info>Frame stopped successfully</info>');
        $io->writeln("<info>UUID: {$frame->uuid}</info>");
        $io->writeln('<info>Activity: ' . PlainText::format($frame->activity->name) . '</info>');
        $io->writeln('<info>Duration: ' . (FrameFormatter::getDurationFormatted($frame) ?? 'N/A') . '</info>');

        $description = trim($frame->description);
        if ($description !== '') {
            $io->writeln('<info>Description: ' . PlainText::format($description) . '</info>');
        }

        $overlappingFrame = $this->getFrameRepository()->findOverlapping($frame);
        if ($overlappingFrame !== null) {
            $io->writeln(sprintf(
                '<comment>Warning: its time overlaps with %s, so it would be billed twice. ' .
                'Correct one of them with "zebra edit".</comment>',
                PlainText::format(FrameFormatter::summarize($overlappingFrame))
            ));
        }
    }

    abstract protected function getFrameRepository(): FrameRepositoryInterface;
}
