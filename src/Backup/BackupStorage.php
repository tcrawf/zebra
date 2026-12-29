<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Backup;

use Carbon\Carbon;
use Tcrawf\Zebra\FileStorage\HomeDirectory;

/**
 * Creates, finds, reads and deletes the backups in ~/.zebra/backups.
 */
class BackupStorage
{
    private const string MARKER_FILENAME = '.last_backup_date';

    public function getDirectory(): string
    {
        return $this->getDataDirectory() . DIRECTORY_SEPARATOR . 'backups';
    }

    /**
     * Copy a data file to the backups directory.
     *
     * @param bool $allowDamaged Copy the file even if its content is damaged, to keep whatever can be recovered
     * @return Backup|null Null if there is nothing to copy
     * @throws BackupException If the file is damaged or cannot be copied
     */
    public function create(BackupType $type, bool $allowDamaged = false): ?Backup
    {
        $sourcePath = $type->storage()->getPath();
        if (!file_exists($sourcePath)) {
            return null;
        }

        $content = @file_get_contents($sourcePath);
        if ($content === false) {
            throw new BackupException(sprintf('%s cannot be read', $sourcePath));
        }

        $data = null;
        try {
            $data = $type->decode($content);
        } catch (BackupException $e) {
            if (!$allowDamaged) {
                throw new BackupException(sprintf('%s is damaged: %s', $sourcePath, $e->getMessage()), 0, $e);
            }
        }

        // The file of the current frame stays behind, without content, when no frame is running
        if ($content === '' || ($type === BackupType::CurrentFrame && $data === [])) {
            return null;
        }

        return $this->write($type, $content);
    }

    /**
     * Back up all data files.
     *
     * @param bool $skipExisting Use the backup of today, if there is one, instead of making another copy
     * @return array{backups: list<Backup>, errors: list<string>}
     */
    public function createAll(bool $skipExisting = false): array
    {
        $backups = [];
        $errors = [];
        foreach (BackupType::cases() as $type) {
            try {
                $backup = ($skipExisting ? $this->findOfToday($type) : null) ?? $this->create($type);
                if ($backup !== null) {
                    $backups[] = $backup;
                }
            } catch (BackupException $e) {
                $errors[] = $e->getMessage();
            }
        }

        return ['backups' => $backups, 'errors' => $errors];
    }

    /**
     * All backups, the newest first. Files without a timestamp in their name come last.
     *
     * @return list<Backup>
     */
    public function all(?BackupType $type = null): array
    {
        $directory = $this->getDirectory();
        $backups = [];
        foreach (is_dir($directory) ? (@scandir($directory) ?: []) : [] as $name) {
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            $backup = Backup::fromPath($path);
            if ($backup !== null && ($type === null || $backup->type === $type) && is_file($path)) {
                $backups[] = $backup;
            }
        }

        usort($backups, static fn(Backup $a, Backup $b): int => [
            $b->createdAt?->getTimestamp() ?? PHP_INT_MIN,
            $b->name,
        ] <=> [
            $a->createdAt?->getTimestamp() ?? PHP_INT_MIN,
            $a->name,
        ]);

        return $backups;
    }

    /**
     * Find a backup by its file name.
     *
     * @throws BackupException If there is no such backup
     */
    public function get(string $name): Backup
    {
        // A path could point to the live data
        if ($name === '' || strpbrk($name, "/\\\0") !== false) {
            throw new BackupException(
                sprintf('"%s" is not a backup filename. Use the name of a file in %s.', $name, $this->getDirectory())
            );
        }

        $path = $this->getDirectory() . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path)) {
            throw new BackupException(sprintf('Backup file not found: %s', $path));
        }

        return Backup::fromPath($path) ?? throw new BackupException(
            sprintf('"%s" is not a backup. Backup names look like "%s".', $name, 'frames-2025-01-31_08-00-00-UTC.json')
        );
    }

    /**
     * @return array<array-key, mixed>
     * @throws BackupException If the backup cannot be read or is damaged
     */
    public function read(Backup $backup): array
    {
        $content = @file_get_contents($backup->path);
        if ($content === false) {
            throw new BackupException(sprintf('Failed to read backup file: %s', $backup->path));
        }

        try {
            return $backup->type->decode($content);
        } catch (BackupException $e) {
            throw new BackupException(sprintf('%s in backup file: %s', $e->getMessage(), $backup->path), 0, $e);
        }
    }

    /**
     * @throws BackupException If the file cannot be deleted
     */
    public function delete(Backup $backup): void
    {
        if (!@unlink($backup->path)) {
            throw new BackupException(sprintf('Failed to delete backup: %s', $backup->path));
        }
    }

    /**
     * Whether all files were backed up today (UTC date).
     */
    public function isDoneForToday(): bool
    {
        $marker = @file_get_contents($this->getMarkerPath());

        return $marker !== false && trim($marker) === Carbon::now('UTC')->format('Y-m-d');
    }

    public function markDoneForToday(): void
    {
        $path = $this->getMarkerPath();
        // Without the marker the next command makes another backup, so a failure is harmless
        if (@file_put_contents($path, Carbon::now('UTC')->format('Y-m-d')) !== false) {
            @chmod($path, 0600);
        }
    }

    private function findOfToday(BackupType $type): ?Backup
    {
        $today = Carbon::now('UTC')->format('Y-m-d');
        foreach ($this->all($type) as $backup) {
            if ($backup->createdAt?->format('Y-m-d') !== $today) {
                continue;
            }
            try {
                $this->read($backup);
                return $backup;
            } catch (BackupException) {
                // The safety copy of a damaged file does not count
                continue;
            }
        }

        return null;
    }

    private function write(BackupType $type, string $content): Backup
    {
        $directory = $this->getDirectory();
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new BackupException(sprintf('Failed to create backups directory: %s', $directory));
        }

        // An existing backup must never be overwritten: use the next free second
        $createdAt = Carbon::now('UTC');
        do {
            $path = $directory . DIRECTORY_SEPARATOR . Backup::nameFor($type, $createdAt);
            $file = @fopen($path, 'x');
            $createdAt = $createdAt->copy()->addSecond();
        } while ($file === false && file_exists($path));

        if ($file === false) {
            throw new BackupException(sprintf('Failed to create %s backup: %s', $type->label(), $path));
        }

        @chmod($path, 0600);
        $isComplete = @fwrite($file, $content) === strlen($content);
        if (!fclose($file) || !$isComplete) {
            @unlink($path);
            throw new BackupException(sprintf('Failed to write %s backup: %s', $type->label(), $path));
        }

        return Backup::fromPath($path) ?? throw new \LogicException('Unexpected backup name');
    }

    private function getMarkerPath(): string
    {
        return $this->getDataDirectory() . DIRECTORY_SEPARATOR . self::MARKER_FILENAME;
    }

    private function getDataDirectory(): string
    {
        return HomeDirectory::get() . DIRECTORY_SEPARATOR . '.zebra';
    }
}
