<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Timesheet;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Timesheet\TimesheetHours;

class TimesheetHoursTest extends TestCase
{
    #[DataProvider('validProvider')]
    public function testValidHours(mixed $value, float $expected): void
    {
        $this->assertSame($expected, TimesheetHours::parse($value));
    }

    /**
     * @return list<array{mixed, float}>
     */
    public static function validProvider(): array
    {
        return [['1.5', 1.5], ['1,5', 1.5], [' 2 ', 2.0], ['0.25', 0.25], ['24', 24.0], [3, 3.0], [1.75, 1.75]];
    }

    #[DataProvider('invalidProvider')]
    public function testInvalidHours(mixed $value, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        TimesheetHours::parse($value);
    }

    /**
     * @return list<array{mixed, string}>
     */
    public static function invalidProvider(): array
    {
        return [
            ['1h30', 'must be a number'],
            ['1:30', 'must be a number'],
            ['1.5h', 'must be a number'],
            ['1.000,5', 'must be a number'],
            ['1e1', 'must be a number'],
            ['', 'must be a number'],
            [true, 'must be a number'],
            [['1'], 'must be a number'],
            ['0', 'must be positive'],
            [-1, 'must be positive'],
            ['24.25', 'more than 24'],
            ['150', 'more than 24'],
            ['1.3', 'multiple of 0.25'],
            [1.1, 'multiple of 0.25'],
        ];
    }
}
