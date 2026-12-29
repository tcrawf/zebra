<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command\Task;

use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Command\PlainText;
use Tcrawf\Zebra\Task\TaskInterface;

/**
 * Trait for showing a task after it was saved. Requires a $timezoneFormatter property.
 */
trait TaskOutputTrait
{
    private function writeTask(SymfonyStyle $io, TaskInterface $task): void
    {
        $io->writeln(sprintf('UUID: %s', $task->uuid));
        $io->writeln(sprintf('Summary: %s', PlainText::format($task->summary)));
        $io->writeln(sprintf('Status: %s', $task->status->value));
        if (!empty($task->issueTags)) {
            $io->writeln(sprintf('Issue tags: %s', PlainText::format(implode(', ', $task->issueTags))));
        }
        if ($task->activity !== null) {
            $io->writeln(sprintf('Activity: %s', PlainText::format($task->activity->name)));
        }
        if ($task->dueAt !== null) {
            $io->writeln(sprintf('Due: %s', $this->timezoneFormatter->toLocal($task->dueAt)->toDateTimeString()));
        }
        if ($task->completedAt !== null) {
            $io->writeln(sprintf(
                'Completed at: %s',
                $this->timezoneFormatter->toLocal($task->completedAt)->toDateTimeString()
            ));
        }
        if ($task->completionNote !== '') {
            $io->writeln(sprintf('Completion note: %s', PlainText::format($task->completionNote)));
        }
    }
}
