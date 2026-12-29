<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Tcrawf\Zebra\Command\PlainText;

class PlainTextTest extends TestCase
{
    #[DataProvider('markupProvider')]
    public function testMarkupIsShownLiterally(string $text): void
    {
        $this->assertSame($text, (new OutputFormatter(true))->format(PlainText::format($text)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function markupProvider(): array
    {
        return [
            'style' => ['a <info>b</info> c'],
            'invalid style' => ['<fg=bogus>x'],
            'umlauts' => ['Grüezi – «Test» 😀'],
            'line break and tab' => ["a\n\tb"],
        ];
    }

    #[DataProvider('controlSequenceProvider')]
    public function testControlSequencesAreRemoved(string $text, string $expected): void
    {
        $this->assertSame($expected, PlainText::removeControlSequences($text));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function controlSequenceProvider(): array
    {
        return [
            'clear screen' => ["a\x1b[2Jb", 'ab'],
            'colour' => ["\x1b[31mred\x1b[0m", 'red'],
            'window title' => ["a\x1b]0;title\x07b", 'ab'],
            'link' => ["\x1b]8;;http://x\x1b\\text\x1b]8;;\x1b\\", 'text'],
            'C1 sequence' => ["a\u{9b}31mb", 'ab'],
            'single characters' => ["a\x08\x00b\rc\x7f", 'abc'],
            'nested' => ["a\x1b\x1b[2Jb", 'ab'],
            'windows line break' => ["a\r\nb", "a\r\nb"],
        ];
    }

    public function testInvalidUtf8AndNull(): void
    {
        $this->assertSame('caf?', PlainText::format("caf\xe9"));
        $this->assertSame('', PlainText::format(null));
    }
}
