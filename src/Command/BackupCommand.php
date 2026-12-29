<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Backup\Backup;
use Tcrawf\Zebra\Backup\BackupStorage;

class BackupCommand extends Command
{
    public function __construct(private readonly BackupStorage $backups = new BackupStorage())
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('backup')
            ->setDescription(
                'Backup frames, timesheets, local projects, tasks and configuration to the backups sub-directory'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        ['backups' => $backups, 'errors' => $errors] = $this->backups->createAll();

        if ($backups !== []) {
            $io->success(sprintf('%s backed up successfully', $this->describe($backups)));
        }

        if ($errors !== []) {
            $io->error(
                array_map(PlainText::removeControlSequences(...), ['Not everything was backed up.', ...$errors])
            );
            return Command::FAILURE;
        }

        if ($backups === []) {
            $io->warning('No data files found to backup.');
            return Command::SUCCESS;
        }

        $this->backups->markDoneForToday();

        return Command::SUCCESS;
    }

    /**
     * Check if a complete backup exists for today (UTC date).
     */
    public function hasBackupForToday(): bool
    {
        return $this->backups->isDoneForToday();
    }

    /**
     * Create the automatic daily backup. Prints nothing unless a file could not be backed up.
     *
     * @param OutputInterface|null $errorOutput Receives a warning if the backup is incomplete
     * @return bool True if all existing files are backed up, false otherwise or if there are none
     */
    public function executeSilently(?OutputInterface $errorOutput = null): bool
    {
        // Until every file is backed up, this runs before each command: do not copy the other files again
        ['backups' => $backups, 'errors' => $errors] = $this->backups->createAll(skipExisting: true);

        if ($errors !== []) {
            $errorOutput?->writeln(sprintf(
                '<comment>Warning: The daily backup is incomplete. %s</comment>',
                PlainText::format(implode('. ', $errors))
            ));
            return false;
        }

        if ($backups === []) {
            return false;
        }

        $this->backups->markDoneForToday();

        return true;
    }

    /**
     * @param non-empty-list<Backup> $backups
     */
    private function describe(array $backups): string
    {
        $labels = array_map(static fn(Backup $backup): string => $backup->type->label(), $backups);
        $last = array_pop($labels);

        return match (count($labels)) {
            0 => $last,
            1 => $labels[0] . ' and ' . $last,
            default => implode(', ', $labels) . ', and ' . $last,
        };
    }
}
