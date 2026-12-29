<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Carbon\Carbon;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Backup\Backup;
use Tcrawf\Zebra\Backup\BackupException;
use Tcrawf\Zebra\Backup\BackupStorage;
use Tcrawf\Zebra\Backup\BackupType;

class DeleteBackupCommand extends Command
{
    private const int DEFAULT_DAYS = 30;

    public function __construct(private readonly BackupStorage $backups = new BackupStorage())
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('delete-backup')
            ->setDescription('Delete a backup file')
            ->addArgument(
                'backup',
                InputArgument::OPTIONAL,
                'Backup filename to delete (optional, will prompt if not provided)'
            )
            ->addOption(
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Skip confirmation prompt'
            )
            ->addOption(
                'older-than',
                null,
                InputOption::VALUE_OPTIONAL,
                'Delete backups older than specified number of days, except the newest of each type ' .
                '(30 days if option provided without value)',
                false
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            if (!is_dir($this->backups->getDirectory())) {
                $io->error('No backups directory found. No backups available to delete.');
                return Command::FAILURE;
            }

            $name = $input->getArgument('backup');

            // The option is null if it was given without a value
            $olderThan = $input->getOption('older-than');
            if ($olderThan !== false) {
                if ($name !== null) {
                    $io->error('Use either a backup filename or --older-than, not both.');
                    return Command::FAILURE;
                }
                $days = (string) ($olderThan ?? self::DEFAULT_DAYS);
                if (!preg_match('/^[1-9]\d{0,5}$/', $days)) {
                    $io->error(sprintf(
                        'Invalid value "%s" for --older-than. Use a number of days from 1 to 999999.',
                        PlainText::removeControlSequences($days)
                    ));
                    return Command::FAILURE;
                }

                return $this->deleteOldBackups($io, $input, (int) $days);
            }

            if ($name !== null) {
                $backup = $this->backups->get($name);
            } else {
                $backups = $this->backups->all();
                if ($backups === []) {
                    $io->error('No backup files found.');
                    return Command::FAILURE;
                }
                $backup = BackupChooser::choose($io, $input, 'Please select a backup to delete:', $backups);
                if ($backup === null) {
                    return Command::FAILURE;
                }
            }

            $question = sprintf('Are you sure you want to delete backup "%s"? (y/N): ', $backup->name);
            $exitCode = $this->confirm($io, $input, $question);
            if ($exitCode !== null) {
                return $exitCode;
            }

            $this->backups->delete($backup);
            $io->success(sprintf('Backup deleted: %s', PlainText::removeControlSequences($backup->name)));

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error(sprintf('Delete failed: %s', PlainText::removeControlSequences($e->getMessage())));
            return Command::FAILURE;
        }
    }

    private function deleteOldBackups(SymfonyStyle $io, InputInterface $input, int $days): int
    {
        $oldBackups = $this->findOldBackups($days);
        if ($oldBackups === []) {
            $io->info(sprintf(
                'No backups found older than %d days that can be deleted. The newest backup of each type is kept.',
                $days
            ));
            return Command::SUCCESS;
        }

        $io->writeln(sprintf('Found %d backup(s) older than %d days:', count($oldBackups), $days));
        foreach ($oldBackups as $backup) {
            $io->writeln(sprintf('  - [%s] %s', $backup->type->value, PlainText::format($backup->describe())));
        }

        $question = sprintf('Are you sure you want to delete %d backup(s)? (y/N): ', count($oldBackups));
        $exitCode = $this->confirm($io, $input, $question);
        if ($exitCode !== null) {
            return $exitCode;
        }

        $failedCount = 0;
        foreach ($oldBackups as $backup) {
            try {
                $this->backups->delete($backup);
            } catch (BackupException $e) {
                $failedCount++;
                $io->warning(PlainText::removeControlSequences($e->getMessage()));
            }
        }

        $deletedCount = count($oldBackups) - $failedCount;
        if ($failedCount > 0) {
            $io->error(sprintf('Deleted %d backup(s), failed to delete %d backup(s).', $deletedCount, $failedCount));
            return Command::FAILURE;
        }

        $io->success(sprintf('Deleted %d backup(s) older than %d days.', $deletedCount, $days));

        return Command::SUCCESS;
    }

    /**
     * Backups with a timestamp before the given number of days, the oldest first.
     * The newest backup of each type is never among them, nor the newest one that can be restored.
     *
     * @return list<Backup>
     */
    private function findOldBackups(int $days): array
    {
        $cutoff = Carbon::now('UTC')->subDays($days);
        $oldBackups = [];

        foreach (BackupType::cases() as $type) {
            $hasUsable = false;
            foreach ($this->backups->all($type) as $index => $backup) {
                // Files with another name were made by hand, their age is unknown
                if ($backup->createdAt === null) {
                    continue;
                }
                if (!$hasUsable && $this->isUsable($backup)) {
                    $hasUsable = true;
                    continue;
                }
                if ($index > 0 && $backup->createdAt->lt($cutoff)) {
                    $oldBackups[] = $backup;
                }
            }
        }

        usort($oldBackups, static fn(Backup $a, Backup $b): int => $a->createdAt <=> $b->createdAt);

        return $oldBackups;
    }

    private function isUsable(Backup $backup): bool
    {
        try {
            $this->backups->read($backup);
            return true;
        } catch (BackupException) {
            return false;
        }
    }

    /**
     * @return int|null The exit code if nothing must be deleted
     */
    private function confirm(SymfonyStyle $io, InputInterface $input, string $question): ?int
    {
        if ($input->getOption('force')) {
            return null;
        }

        if (!$input->isInteractive()) {
            $io->error('Deletion requires confirmation. Use --force flag for non-interactive mode.');
            return Command::FAILURE;
        }

        if (!$io->askQuestion(new ConfirmationQuestion(PlainText::format($question), false))) {
            $io->info('Deletion cancelled.');
            return Command::SUCCESS;
        }

        return null;
    }
}
