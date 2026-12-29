<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\IssueKey;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\IssueKey\IssueKeyExtractor;

class IssueKeyExtractorTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('textProvider')]
    public function testExtract(string $text, array $expected): void
    {
        $this->assertSame($expected, IssueKeyExtractor::extract($text));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function textProvider(): array
    {
        return [
            'empty' => ['', []],
            'one key' => ['ABC-123 fix', ['ABC-123']],
            'several keys, one twice' => ['ABC-1, DE-22: ABC-1', ['ABC-1', 'DE-22']],
            'long project key' => ['PROJECTX-123', ['PROJECTX-123']],
            'long number' => ['SVV-1234567', ['SVV-1234567']],
            'digit in project key' => ['ABC2-45', ['ABC2-45']],
            'branch name' => ['feature/ABC-12-fix-login', ['ABC-12']],
            'brackets' => ['[ABC-12](x)', ['ABC-12']],
            'project key too long' => ['ABCDEFGHIJK-1', []],
            'lower case' => ['abc-1', []],
            'part of a word' => ['xABC-1 ÄABC-1 ABC-1a', []],
            'standards' => ['UTF-8 SHA-256 ISO-8601 RFC-2119 CVE-2025-1234', []],
            'security advisories' => ['SA-CORE-2025-001 SA-CONTRIB-2025-010', []],
            'quarter' => ['Q1-2026', []],
        ];
    }
}
