<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\FileStorage;

use JsonException;

/**
 * Abstract base class for file storage implementations.
 * Handles common file read/write operations.
 */
abstract class AbstractFileStorage implements FileStorageInterface
{
    use HomeDirectoryTrait;

    protected string $filePath;

    /**
     * @param string $filename The filename (e.g., 'frames.json', 'projects.json')
     */
    public function __construct(string $filename)
    {
        $directory = $this->getDirectory();
        $this->filePath = $directory . DIRECTORY_SEPARATOR . $filename;
    }

    /**
     * Read data from the file.
     *
     * @return array<string, mixed> Empty if the file does not exist
     * @throws StorageException If the file exists but cannot be read
     */
    public function read(): array
    {
        if (!file_exists($this->filePath)) {
            return [];
        }

        $jsonContent = @file_get_contents($this->filePath);
        if ($jsonContent === false) {
            return $this->handleUnreadableFile('it cannot be opened');
        }

        try {
            $data = json_decode($jsonContent, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->handleUnreadableFile($jsonContent === '' ? 'it is empty' : $e->getMessage());
        }

        if (!is_array($data)) {
            return $this->handleUnreadableFile('it does not contain a list of entries');
        }

        return $data;
    }

    /**
     * Write data to the file.
     * The new content is written to a temporary file first, so the existing file is either replaced
     * completely or not touched at all.
     *
     * @param array<array-key, mixed> $data
     * @return void
     * @throws StorageException If the data cannot be written
     */
    public function write(array $data): void
    {
        try {
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | $this->getJsonFlags());
        } catch (JsonException $e) {
            throw new StorageException(
                sprintf('Nothing was saved, the data cannot be stored as JSON: %s', $e->getMessage()),
                0,
                $e
            );
        }

        $this->createDirectory();

        // Replace the file itself, not a symlink that points to it
        $targetPath = is_link($this->filePath) ? (realpath($this->filePath) ?: $this->filePath) : $this->filePath;
        $exists = file_exists($targetPath);
        if ($exists && !is_writable($targetPath)) {
            throw new StorageException(sprintf('Nothing was saved, the file is not writable: %s', $targetPath));
        }

        $temporaryPath = sprintf(
            '%s%s.%s.%s.tmp',
            dirname($targetPath),
            DIRECTORY_SEPARATOR,
            basename($targetPath),
            bin2hex(random_bytes(6))
        );
        // Descriptions can be confidential, so nobody but the owner gets access
        $permissions = $exists ? fileperms($targetPath) : false;

        try {
            if (
                @file_put_contents($temporaryPath, $json) !== strlen($json)
                || !@chmod($temporaryPath, $permissions === false ? 0600 : $permissions & 0700)
                || !@rename($temporaryPath, $targetPath)
            ) {
                throw new StorageException(sprintf('Nothing was saved, could not write %s', $targetPath));
            }
        } finally {
            if (file_exists($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }
    }

    /**
     * Read, change and write the data while no other zebra process can change it.
     *
     * @param callable(array<string, mixed>): array<array-key, mixed> $change Receives the data, returns the new data.
     *                                                                        Must not modify the same file again.
     * @return void
     * @throws StorageException If the data cannot be read or written
     */
    public function modify(callable $change): void
    {
        $this->withLock(function () use ($change): void {
            $data = $this->read();
            $newData = $change($data);
            if ($newData !== $data) {
                $this->write($newData);
            }
        });
    }

    /**
     * Replace the data while no other zebra process can change it. Unlike modify(), this also works if the
     * existing file is damaged.
     *
     * @param callable(array<string, mixed>|null): array<array-key, mixed> $replace Receives the current data, or null
     *                                                                             if the file is damaged
     * @return void
     * @throws StorageException If the data cannot be written
     */
    public function replace(callable $replace): void
    {
        $this->withLock(function () use ($replace): void {
            try {
                $current = $this->read();
            } catch (StorageException) {
                $current = null;
            }
            $this->write($replace($current));
        });
    }

    public function getPath(): string
    {
        return $this->filePath;
    }

    private function withLock(callable $action): void
    {
        $this->createDirectory();

        // The data file is replaced on every write, so the lock needs a file of its own
        $lockPath = dirname($this->filePath) . DIRECTORY_SEPARATOR . '.' . basename($this->filePath) . '.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new StorageException(sprintf('Nothing was saved, could not lock %s', $this->filePath));
        }
        @chmod($lockPath, 0600);

        try {
            $action();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * React to a file that exists but has no usable content.
     * Treating it as empty would make the next write destroy whatever can still be recovered.
     *
     * @return array<string, mixed>
     */
    protected function handleUnreadableFile(string $reason): array
    {
        throw new StorageException(sprintf(
            '%s is damaged (%s). It was left unchanged. Repair it by hand, or restore it from a ' .
            'backup with "zebra restore".',
            $this->filePath,
            $reason
        ));
    }

    /**
     * Additional flags for json_encode().
     */
    protected function getJsonFlags(): int
    {
        return 0;
    }

    private function createDirectory(): void
    {
        $directory = dirname($this->filePath);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new StorageException(sprintf('Directory "%s" was not created', $directory));
        }
    }

    /**
     * Check if the file exists.
     *
     * @return bool
     */
    public function exists(): bool
    {
        return file_exists($this->filePath);
    }

    /**
     * Get the directory path where files should be stored.
     * Must be implemented by subclasses.
     *
     * @return string
     */
    abstract protected function getDirectory(): string;
}
