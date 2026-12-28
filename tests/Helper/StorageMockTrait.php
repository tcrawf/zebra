<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Helper;

use PHPUnit\Framework\MockObject\MockObject;
use Tcrawf\Zebra\FileStorage\FileStorageInterface;

/**
 * Creates storage mocks whose modify() calls read() and write() like the real storage.
 */
trait StorageMockTrait
{
    private function createStorageMock(): FileStorageInterface&MockObject
    {
        $storage = $this->createMock(FileStorageInterface::class);
        $storage->method('modify')->willReturnCallback(static function (callable $change) use ($storage): void {
            $data = $storage->read();
            $newData = $change($data);
            if ($newData !== $data) {
                $storage->write($newData);
            }
        });

        return $storage;
    }
}
