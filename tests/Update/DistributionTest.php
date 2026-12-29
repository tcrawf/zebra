<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Update;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Update\Distribution;

class DistributionTest extends TestCase
{
    public function testInstalledPhpUsesThePhar(): void
    {
        $distribution = Distribution::detect();

        $this->assertSame('zebra.phar', $distribution->assetName);
        $this->assertFalse($distribution->isStandalone);
    }

    #[DataProvider('platforms')]
    public function testStandaloneExecutable(string $osFamily, string $machine, string $assetName): void
    {
        $distribution = Distribution::detect('micro', $osFamily, $machine);

        $this->assertSame($assetName, $distribution->assetName);
        $this->assertTrue($distribution->isStandalone);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function platforms(): iterable
    {
        yield 'Linux' => ['Linux', 'x86_64', 'zebra-linux-x86_64'];
        yield 'macOS on Apple Silicon' => ['Darwin', 'arm64', 'zebra-macos-aarch64'];
        yield 'Windows' => ['Windows', 'AMD64', 'zebra-windows-x86_64.exe'];
    }
}
