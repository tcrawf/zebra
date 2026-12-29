<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Command\NegativeIndexArgument;

class NegativeIndexArgumentTest extends TestCase
{
    /**
     * @param list<string> $arguments
     * @param list<string> $expected
     */
    #[DataProvider('argumentsProvider')]
    public function testNormalize(array $arguments, array $expected): void
    {
        $this->assertSame(['zebra', ...$expected], NegativeIndexArgument::normalize(['zebra', ...$arguments]));
    }

    /**
     * @return array<string, array{list<string>, list<string>}>
     */
    public static function argumentsProvider(): array
    {
        return [
            'only index' => [['edit', '-1'], ['edit', '--', '-1']],
            'index before options' => [
                ['edit', '-2', '-d', 'new text'],
                ['edit', '-d', 'new text', '--', '-2'],
            ],
            'option before command' => [['-n', 'timesheet:push', '-1'], ['-n', 'timesheet:push', '--', '-1']],
            'positive index' => [['edit', '1'], ['edit', '1']],
            'already separated' => [['remove', '--', '-1'], ['remove', '--', '-1']],
            'other command' => [['log', '-1'], ['log', '-1']],
            'no command' => [['-1'], ['-1']],
        ];
    }
}
