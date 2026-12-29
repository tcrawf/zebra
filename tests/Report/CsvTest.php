<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Report;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Report\Csv;

class CsvTest extends TestCase
{
    #[DataProvider('provideTexts')]
    public function testEscape(string $text, string $expected): void
    {
        $this->assertSame($expected, Csv::escape($text));
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function provideTexts(): iterable
    {
        yield ['Test value', 'Test value'];
        yield ['Test, value', '"Test, value"'];
        yield ['Test "value"', '"Test ""value"""'];
        yield ["Test\nvalue", "\"Test\nvalue\""];
        yield ["Test\rvalue", "\"Test\rvalue\""];
        yield ['=1+1', "'=1+1"];
        yield ['+1', "'+1"];
        yield ['-1', "'-1"];
        yield ['@SUM(A1)', "'@SUM(A1)"];
        yield ['=HYPERLINK("a","b")', '"\'=HYPERLINK(""a"",""b"")"'];
        yield ['a=1', 'a=1'];
        yield ['', ''];
    }
}
