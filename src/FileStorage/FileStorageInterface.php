<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\FileStorage;

/**
 * Common interface for file storage operations.
 * Provides methods to read and write data to files.
 */
interface FileStorageInterface
{
    /**
     * Read data from the file.
     *
     * @return array<string, mixed>
     */
    public function read(): array;

    /**
     * Write data to the file.
     *
     * @param array<array-key, mixed> $data
     * @return void
     */
    public function write(array $data): void;

    /**
     * Read, change and write the data while no other zebra process can change it.
     *
     * @param callable(array<string, mixed>): array<array-key, mixed> $change Receives the data and returns the new data
     * @return void
     */
    public function modify(callable $change): void;

    /**
     * Check if the file exists.
     *
     * @return bool
     */
    public function exists(): bool;
}
