<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Timesheet;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tcrawf\Zebra\Tests\Helper\TimesheetSyncTestCase;
use Tcrawf\Zebra\Timesheet\TimesheetResolver;

class TimesheetResolverTest extends TimesheetSyncTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->storeTimesheet(['uuid' => '2abcdef0', 'date' => '2026-03-08']);
        $this->storeTimesheet(['uuid' => '12345abc', 'date' => '2026-03-10', 'time' => 2.0]);
        $this->storeTimesheet(['uuid' => 'abcd0001', 'date' => '2026-03-10', 'time' => 1.0]);
        $this->storeTimesheet(['uuid' => 'abcd0002', 'date' => '2026-03-09']);
    }

    #[DataProvider('identifierProvider')]
    public function testResolve(string $identifier, string $uuid): void
    {
        $this->assertSame($uuid, (new TimesheetResolver($this->timesheets))->resolve($identifier)->uuid);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function identifierProvider(): array
    {
        return [
            'latest' => ['1', '12345abc'],
            'latest, negative' => ['-1', '12345abc'],
            'position wins over the beginning of a UUID' => ['2', 'abcd0001'],
            'last position' => ['4', '2abcdef0'],
            'complete UUID' => ['abcd0002', 'abcd0002'],
            'beginning of a UUID' => ['2abc', '2abcdef0'],
            'upper case' => ['2ABC', '2abcdef0'],
            'digits that are not a position' => ['1234', '12345abc'],
        ];
    }

    #[DataProvider('unknownIdentifierProvider')]
    public function testUnknownIdentifier(string $identifier, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        (new TimesheetResolver($this->timesheets))->resolve($identifier);
    }

    /**
     * @return list<array{string, string}>
     */
    public static function unknownIdentifierProvider(): array
    {
        return [
            ['5', 'Use at least 4 characters'],
            ['2ab', 'Use at least 4 characters'],
            ['abcd', 'matches 2 timesheets'],
            ['ffff', 'not found'],
            ['nonsense', 'not found'],
            ['0', 'not found'],
        ];
    }
}
