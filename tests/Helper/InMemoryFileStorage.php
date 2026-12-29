<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Helper;

use Tcrawf\Zebra\FileStorage\FileStorageInterface;

/**
 * File storage that keeps its data in memory.
 * Data passes through JSON on every write, exactly like the real storage.
 */
class InMemoryFileStorage implements FileStorageInterface
{
    public int $writes = 0;
    private string|null $json = null;

    /**
     * @param array<string, mixed>|null $data
     */
    public function __construct(array|null $data = null)
    {
        if ($data !== null) {
            $this->json = json_encode($data, JSON_THROW_ON_ERROR);
        }
    }

    public function read(): array
    {
        return $this->json === null ? [] : json_decode($this->json, true, 512, JSON_THROW_ON_ERROR);
    }

    public function write(array $data): void
    {
        $this->json = json_encode($data, JSON_THROW_ON_ERROR);
        $this->writes++;
    }

    public function modify(callable $change): void
    {
        $data = $this->read();
        $newData = $change($data);
        if ($newData !== $data) {
            $this->write($newData);
        }
    }

    public function exists(): bool
    {
        return $this->json !== null;
    }
}
