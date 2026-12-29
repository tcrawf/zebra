<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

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
use Tcrawf\Zebra\Backup\TimesheetLinks;
use Tcrawf\Zebra\Config\ConfigFileStorageInterface;
use Tcrawf\Zebra\Frame\FrameFileStorageFactory;
use Tcrawf\Zebra\Frame\FrameMigrationService;
use Tcrawf\Zebra\Timesheet\TimesheetFileStorageFactory;
use Tcrawf\Zebra\Timesheet\TimesheetMigrationService;

class RestoreCommand extends Command
{
    /**
     * @param ConfigFileStorageInterface $configStorage
     * @param BackupStorage $backups
     */
    public function __construct(
        private readonly ConfigFileStorageInterface $configStorage,
        private readonly BackupStorage $backups = new BackupStorage()
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('restore')
            ->setDescription('Restore frames, timesheets, local projects, tasks or configuration from a backup')
            ->addArgument(
                'backup',
                InputArgument::OPTIONAL,
                'Backup filename to restore (optional, will prompt if not provided)'
            )
            ->addOption(
                'type',
                null,
                InputOption::VALUE_REQUIRED,
                'Type of backup to restore: ' . $this->listTypes()
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $typeName = $input->getOption('type');
            if ($typeName === null) {
                $io->error(sprintf('The --type option is required. Use --type=%s', $this->listTypes()));
                return Command::FAILURE;
            }

            $type = BackupType::tryFrom($typeName);
            if ($type === null) {
                $io->error(PlainText::removeControlSequences(
                    sprintf('Invalid type "%s". Use --type=%s', $typeName, $this->listTypes())
                ));
                return Command::FAILURE;
            }

            if (!is_dir($this->backups->getDirectory())) {
                $io->error('No backups directory found. No backups available to restore.');
                return Command::FAILURE;
            }

            $name = $input->getArgument('backup');
            if ($name !== null) {
                $backup = $this->backups->get($name);
            } else {
                $backups = $this->backups->all($type);
                if ($backups === []) {
                    $io->error(sprintf('No %s backup files found.', $type->value));
                    return Command::FAILURE;
                }
                $prompt = sprintf('Please select a %s backup to restore:', $type->value);
                $backup = BackupChooser::choose($io, $input, $prompt, $backups);
                if ($backup === null) {
                    return Command::FAILURE;
                }
            }

            if ($backup->type !== $type) {
                $io->error(sprintf(
                    'Backup filename "%s" does not match type "%s"',
                    PlainText::removeControlSequences($backup->name),
                    $type->value
                ));
                return Command::FAILURE;
            }

            $this->restore($io, $backup);
            $this->offerMigration($io, $input, $type);

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error(sprintf('Restore failed: %s', PlainText::removeControlSequences($e->getMessage())));
            return Command::FAILURE;
        }
    }

    /**
     * Replace the live file with the backup, after making a copy of the live file.
     */
    private function restore(SymfonyStyle $io, Backup $backup): void
    {
        $type = $backup->type;
        $data = $this->backups->read($backup);
        $safetyCopy = null;
        $links = null;
        $isCurrentDamaged = false;

        $type->storage()->replace(function (?array $current) use (
            $type,
            $data,
            &$safetyCopy,
            &$links,
            &$isCurrentDamaged
        ): array {
            if ($type === BackupType::CurrentFrame) {
                $this->assertFrameCanContinue($data, $current);
            }

            try {
                $safetyCopy = $this->backups->create($type, allowDamaged: true);
            } catch (BackupException $e) {
                throw new BackupException(
                    'Nothing was restored, because the current data could not be backed up first. ' . $e->getMessage(),
                    0,
                    $e
                );
            }

            $isCurrentDamaged = $current === null;
            if ($type === BackupType::Timesheets) {
                $links = new TimesheetLinks($data, $current ?? []);
                return $links->restored;
            }

            return $data;
        });

        if ($safetyCopy !== null) {
            $io->info(sprintf(
                'Current %s backed up to: %s',
                basename($type->storage()->getPath()),
                $safetyCopy->name
            ));
        }
        $io->success(sprintf(
            '%s restored from backup: %s',
            ucfirst($type->label()),
            PlainText::removeControlSequences($backup->name)
        ));

        if ($links !== null) {
            $this->reportTimesheetLinks($io, $links, $isCurrentDamaged);
        }
    }

    /**
     * @param array<array-key, mixed> $data The frame of the backup
     * @param array<array-key, mixed>|null $current The running frame, null if the file is damaged
     */
    private function assertFrameCanContinue(array $data, ?array $current): void
    {
        if ($current !== null && $current !== []) {
            throw new BackupException(
                'A frame is running. Stop it with "zebra stop" or discard it with "zebra cancel" first.'
            );
        }

        $uuid = $data['uuid'] ?? null;
        if (is_string($uuid) && isset(BackupType::Frames->storage()->read()[$uuid])) {
            throw new BackupException(
                'The frame of this backup was already stopped and saved. Use "zebra restart" to continue the work.'
            );
        }
    }

    private function reportTimesheetLinks(SymfonyStyle $io, TimesheetLinks $links, bool $isCurrentDamaged): void
    {
        if ($isCurrentDamaged) {
            $io->warning(
                'The current timesheets.json was damaged, so zebra does not know which timesheets were pushed since ' .
                'the backup. Pushing them again creates duplicates: compare them with Zebra before the next push.'
            );
        } elseif ($links->unknown !== []) {
            $io->warning(
                'The timesheets below were not in the current data and have no Zebra ID. If they were pushed since ' .
                'the backup, pushing them again creates duplicates: compare them with Zebra before the next push.'
            );
            $this->listTimesheets($io, $links->unknown);
        }

        if ($links->onlyInZebra !== []) {
            $io->warning(
                'The timesheets below are not in the backup, but they are still in Zebra. ' .
                'Get them back with "zebra timesheet:pull", or delete them in Zebra.'
            );
            $this->listTimesheets($io, $links->onlyInZebra);

            // The frames are linked only in the local file, not in Zebra
            if (array_filter(array_column($links->onlyInZebra, 'frameUuids')) !== []) {
                $io->warning(
                    'Pulled timesheets have no link to their frames. Do not run "zebra timesheet:from-frames" for ' .
                    'the dates above as long as these timesheets are in Zebra: it would create them again.'
                );
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $timesheets
     */
    private function listTimesheets(SymfonyStyle $io, array $timesheets): void
    {
        foreach ($timesheets as $timesheet) {
            $parts = [$timesheet['date'] ?? '?', ($timesheet['time'] ?? '?') . 'h'];
            if (isset($timesheet['zebraId'])) {
                $parts[] = 'Zebra ID ' . $timesheet['zebraId'];
            }
            $parts[] = $timesheet['description'] ?? '';
            $io->writeln('  - ' . PlainText::format(implode(', ', array_map(
                static fn(mixed $part): string => is_scalar($part) ? (string) $part : '?',
                $parts
            ))));
        }
        $io->newLine();
    }

    /**
     * Old backups can contain data in an old format.
     */
    private function offerMigration(SymfonyStyle $io, InputInterface $input, BackupType $type): void
    {
        if ($type === BackupType::Timesheets) {
            $name = 'timesheets';
            $service = new TimesheetMigrationService(new TimesheetFileStorageFactory());
            $migrate = $service->migrateTimesheets(...);
        } elseif ($type === BackupType::Frames || $type === BackupType::CurrentFrame) {
            $name = 'frames';
            $service = new FrameMigrationService(new FrameFileStorageFactory());
            $migrate = $service->migrateFrames(...);
        } else {
            return;
        }

        // The data is restored at this point, so a problem here must not look like a failed restore
        try {
            if (!$service->needsMigration()) {
                $this->configStorage->set($name . '.migrated', true);
                return;
            }

            $this->configStorage->set($name . '.migrated', false);
            $io->warning(sprintf('Restored %s use old format. Run "zebra migrate-%s" to migrate.', $name, $name));
            if (!$input->isInteractive()) {
                return;
            }

            if (!$io->askQuestion(new ConfirmationQuestion('Migrate now? (yes/no) ', true))) {
                $io->info('Migration skipped. Zebra asks again when you run the next command.');
                return;
            }

            $migratedCount = $migrate();
            $this->configStorage->set($name . '.migrated', true);
            $io->success(sprintf('Successfully migrated %d %s.', $migratedCount, rtrim($name, 's') . '(s)'));
        } catch (\Exception $e) {
            $io->warning(sprintf(
                'The restore is completed, but the check for old data failed: %s',
                PlainText::removeControlSequences($e->getMessage())
            ));
        }
    }

    private function listTypes(): string
    {
        $types = array_column(BackupType::cases(), 'value');
        $last = array_pop($types);

        return implode(', ', $types) . ' or ' . $last;
    }
}
