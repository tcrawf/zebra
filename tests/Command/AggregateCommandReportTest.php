<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Activity\Activity;
use Tcrawf\Zebra\Command\AggregateCommand;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\Frame\Frame;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Report\ReportService;
use Tcrawf\Zebra\Tests\Helper\CommandTestTrait;
use Tcrawf\Zebra\Tests\Helper\TestEntityFactory;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;

/**
 * Checks the aggregated hours using the real report service.
 */
class AggregateCommandReportTest extends TestCase
{
    use CommandTestTrait;

    private const array RANGE = ['--from' => '2026-01-05 00:00:00', '--to' => '2026-01-06 23:59:59'];

    private Activity $remote;
    private Activity $local;

    protected function setUp(): void
    {
        $this->remote = TestEntityFactory::createActivity(name: 'Coding', alias: 'code');
        $this->local = TestEntityFactory::createLocalActivity(name: 'Learning');
    }

    public function testHoursPerDayAndSubtotals(): void
    {
        $display = $this->aggregate($this->frames());

        $this->assertMatchesRegularExpression(
            '/Monday 05 January 2026 \(.*3h.*45m.*\).*Tuesday 06 January 2026 \(.*30m.*\)/s',
            $display
        );
        $this->assertMatchesRegularExpression('/Local activities: .*1h/', $display);
        $this->assertMatchesRegularExpression('/Zebra activities: .*2h.*45m/', $display);
        $this->assertMatchesRegularExpression('/Total activities: .*3h.*45m/', $display);
        $this->assertStringContainsString('code', $display);
        $this->assertStringContainsString('ABC-1', $display);
        $this->assertStringContainsString('Review ABC-1', $display);
    }

    public function testReverseShowsNewestDayFirst(): void
    {
        $display = $this->aggregate($this->frames(), ['--reverse' => true]);

        $this->assertLessThan(strpos($display, 'Monday'), strpos($display, 'Tuesday'));
    }

    public function testJsonSumsFramesOfTheSameIssueAndActivity(): void
    {
        $reports = json_decode($this->aggregate($this->frames(), ['--json' => true]), true);

        $this->assertCount(2, $reports);
        $this->assertSame(13500, $reports[0]['time']);
        $this->assertSame(1800, $reports[1]['time']);
        $times = array_column($reports[0]['issueKeys'], 'time');
        sort($times);
        $this->assertSame([3600, 9900], $times);
    }

    public function testCurrentFrameWithoutDurationDoesNotCount(): void
    {
        $current = TestEntityFactory::createActiveFrame(
            startTime: Carbon::parse('2026-01-05 18:00:00'),
            activity: $this->remote
        );

        $reports = json_decode(
            $this->aggregate($this->frames(), ['--json' => true, '--current' => true], $current),
            true
        );

        $this->assertSame(13500, $reports[0]['time']);
    }

    /**
     * @return array<Frame>
     */
    private function frames(): array
    {
        return [
            $this->frame('2026-01-05 09:00:00', '2026-01-05 11:00:00', $this->remote, 'Work on ABC-1'),
            $this->frame('2026-01-05 13:00:00', '2026-01-05 13:45:00', $this->remote, 'Review ABC-1'),
            $this->frame('2026-01-05 14:00:00', '2026-01-05 15:00:00', $this->local, 'Reading'),
            $this->frame('2026-01-06 09:00:00', '2026-01-06 09:30:00', $this->remote, 'Work on ABC-1'),
        ];
    }

    private function frame(string $start, string $stop, Activity $activity, string $description): Frame
    {
        return TestEntityFactory::createFrame(
            startTime: Carbon::parse($start),
            stopTime: Carbon::parse($stop),
            activity: $activity,
            description: $description
        );
    }

    /**
     * @param array<Frame> $frames
     * @param array<string, bool> $options
     */
    private function aggregate(array $frames, array $options = [], Frame|null $current = null): string
    {
        $timezone = $_SERVER['TZ'];
        $_SERVER['TZ'] = date_default_timezone_get();
        try {
            $frameRepository = $this->createStub(FrameRepositoryInterface::class);
            $frameRepository->method('filter')->willReturn($frames);
            $frameRepository->method('getCurrent')->willReturn($current);
            $projectRepository = $this->createStub(ProjectRepositoryInterface::class);
            $projectRepository->method('get')->willReturn(
                TestEntityFactory::createProject(EntityKey::zebra(100), 'Website')
            );

            $tester = $this->setupCommandTester(new AggregateCommand(
                $frameRepository,
                new ReportService($projectRepository, new TimezoneFormatter()),
                new TimezoneFormatter(),
                $projectRepository
            ));
            $this->assertSame(0, $tester->execute(self::RANGE + $options + ['--no-pager' => true]));

            return $tester->getDisplay();
        } finally {
            $_SERVER['TZ'] = $timezone;
        }
    }
}
