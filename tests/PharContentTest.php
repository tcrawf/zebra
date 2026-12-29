<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests;

use PHPUnit\Framework\TestCase;

class PharContentTest extends TestCase
{
    /**
     * Box leaves out the packages that composer.lock lists as development packages. Composer lists a
     * package there only if no other package needs it, also not as a replacement (see "provide" in composer.json).
     */
    public function testDevelopmentPackagesAreNotPartOfThePhar(): void
    {
        $root = dirname(__DIR__);
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
        $lock = json_decode((string) file_get_contents($root . '/composer.lock'), true);

        $this->assertSame([], array_values(array_intersect(
            array_column($lock['packages'], 'name'),
            array_keys($composer['require-dev'])
        )));
    }
}
