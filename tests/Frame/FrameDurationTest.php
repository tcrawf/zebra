<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Frame;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Frame\FrameDuration;
use Tcrawf\Zebra\Tests\Helper\TestEntityFactory;

class FrameDurationTest extends TestCase
{
    #[DataProvider('provideFrames')]
    public function testWithinDay(string $start, string $stop, int|null $expected): void
    {
        $frame = TestEntityFactory::createFrame(null, Carbon::parse($start, 'UTC'), Carbon::parse($stop, 'UTC'));
        $day = Carbon::parse('2026-03-10', 'UTC');

        $this->assertSame(
            $expected,
            FrameDuration::within($frame, $day->copy()->startOfDay(), $day->copy()->endOfDay())
        );
    }

    /**
     * @return iterable<string, array{string, string, int|null}>
     */
    public static function provideFrames(): iterable
    {
        yield 'inside' => ['2026-03-10 09:00', '2026-03-10 10:00', 3600];
        yield 'starts the day before' => ['2026-03-09 22:00', '2026-03-10 01:00', 3600];
        yield 'ends the day after' => ['2026-03-10 23:00', '2026-03-11 02:00', 3600];
        yield 'ends at midnight' => ['2026-03-10 23:00', '2026-03-11 00:00', 3600];
        yield 'covers the day' => ['2026-03-09 12:00', '2026-03-11 12:00', 86400];
        yield 'only touches the day' => ['2026-03-09 22:00', '2026-03-10 00:00', null];
        yield 'another day' => ['2026-03-12 09:00', '2026-03-12 10:00', null];
    }

    public function testActiveFrameHasNoDuration(): void
    {
        $frame = TestEntityFactory::createActiveFrame(null, Carbon::parse('2026-03-10 09:00', 'UTC'));

        $this->assertNull(FrameDuration::within(
            $frame,
            Carbon::parse('2026-03-10', 'UTC'),
            Carbon::parse('2026-03-11', 'UTC')
        ));
    }
}
