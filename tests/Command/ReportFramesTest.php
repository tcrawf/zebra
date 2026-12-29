<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Command\AggregateCommand;
use Tcrawf\Zebra\Command\Autocompletion\ProjectAutocompletion;
use Tcrawf\Zebra\Command\LogCommand;
use Tcrawf\Zebra\Command\ReportCommand;
use Tcrawf\Zebra\Report\ReportService;
use Tcrawf\Zebra\Tests\Helper\RealRepositoriesTrait;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;

/**
 * Checks log, report and aggregate with real repositories.
 */
class ReportFramesTest extends TestCase
{
    use RealRepositoriesTrait;

    private const array PROJECTS = [
        '101' => ['id' => 101, 'name' => 'Website', 'status' => 1, 'activities' => [
            ['id' => 201, 'name' => 'Coding'],
        ]],
        '102' => ['id' => 102, 'name' => 'Closed', 'status' => 0, 'activities' => [
            ['id' => 202, 'name' => '=1+1'],
        ]],
    ];

    private string $localProject;

    protected function setUp(): void
    {
        $this->setUpRepositories(self::PROJECTS);
        $project = $this->projects->create('Übung', '');
        $this->localProject = $project->entityKey->toString();
        $activity = $this->activities->create('Learning', '', $project->entityKey);

        $this->storeFrames(
            $this->rawFrame('aaaaaaa1', '08:00', '09:00', 201, 'AB-1 web'),
            $this->rawFrame('aaaaaaa2', '09:00', '09:30', 202, 'AB-2 closed'),
            $this->rawFrame('aaaaaaa3', '09:30', '09:45', $activity->entityKey->toString(), 'AB-3 local')
        );
    }

    protected function tearDown(): void
    {
        $this->tearDownRepositories();
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string> $expected
     */
    #[DataProvider('provideFilters')]
    public function testAllCommandsApplyTheSameFilters(array $filter, array $expected): void
    {
        $this->assertSame($expected, $this->getIssueKeys('log', $filter));
        $this->assertSame($expected, $this->getIssueKeys('aggregate', $filter));
        $this->assertSame($expected, $this->getIssueKeys('report', $filter));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string>}>
     */
    public static function provideFilters(): iterable
    {
        yield 'name' => [['--project' => ['website']], ['AB-1']];
        yield 'closed project' => [['--project' => ['closed']], ['AB-2']];
        yield 'umlaut in the other case' => [['--project' => ['übung']], ['AB-3']];
        yield 'Zebra and local project' => [['--project' => ['101', 'übung']], ['AB-1', 'AB-3']];
        yield 'ignored local project' => [['--ignore-project' => ['übung']], ['AB-1', 'AB-2']];
        yield 'ignored Zebra and local project' => [['--ignore-project' => ['101', 'übung']], ['AB-2']];
        yield 'issue key' => [['--issue-key' => ['AB-2']], ['AB-2']];
    }

    #[DataProvider('provideCommands')]
    public function testUnknownProjectIsAnError(string $name): void
    {
        foreach (['--project', '--ignore-project'] as $option) {
            $tester = $this->runCommand($name, [$option => ['101', 'typo'], '--csv' => true], 1);
            $this->assertSame('', $tester->getDisplay());
            $this->assertStringContainsString('"typo" matches no project', $tester->getErrorOutput());
        }
    }

    #[DataProvider('provideCommands')]
    public function testApiErrorIsNotAnEmptyResult(string $name): void
    {
        $frame = $this->frameStorage->read()['aaaaaaa1'];
        $this->tearDownRepositories();
        $this->setUpRepositories([]);
        $this->storeFrames($frame);

        $tester = $this->runCommand($name, ['--project' => ['101']], 1);

        $this->assertStringContainsString('Failed to fetch projects', $tester->getErrorOutput());
    }

    #[DataProvider('provideCommands')]
    public function testUnreadableFramesAreReportedOnStderr(string $name): void
    {
        $this->storeFrames(
            $this->rawFrame('bbbbbbb1', '08:00', '09:00', 201, 'AB-1', ['roleId' => '5']),
            $this->rawFrame('bbbbbbb2', '08:00', '09:00', 201, 'AB-2', ['roleId' => 'x']),
            $this->rawFrame('bbbbbbb3', '08:00', '09:00', 201, 'AB-3', ['start' => null]),
            $this->rawFrame('bbbbbbb4', '08:00', '09:00', 201, 'AB-4', ['activity' => null])
        );

        $tester = $this->runCommand($name, ['--json' => true]);

        $this->assertIsArray(json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('AB-1', $tester->getDisplay());
        $this->assertStringContainsString('3 frame(s) could not be read', $tester->getErrorOutput());
        $this->assertStringContainsString('bbbbbbb2, bbbbbbb3, bbbbbbb4', $tester->getErrorOutput());
        $this->assertSame(1, substr_count($tester->getErrorOutput(), 'Warning'));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function provideCommands(): iterable
    {
        yield ['log'];
        yield ['report'];
        yield ['aggregate'];
    }

    public function testRunningFrameCountsUntilNow(): void
    {
        $this->startFrame('10:30');

        $this->assertSame(6300 + 5400, $this->getJson('report', ['--current' => true])['time']);
        $this->assertSame(6300, $this->getJson('report')['time']);
        $this->assertSame('cccccccc', $this->getJson('report', ['--current' => true])['runningFrame']);
        $this->assertStringContainsString(
            'running frame cccccccc (started 10 Mar 2026 10:30)',
            $this->runCommand('report', ['--current' => true])->getDisplay()
        );

        $aggregate = $this->getJson('aggregate', ['--current' => true])[0];
        $this->assertSame(6300 + 5400, $aggregate['time']);
        $this->assertNull(array_column($aggregate['frames'], 'stop', 'uuid')['cccccccc']);
        $this->assertStringContainsString(
            '1h 30m (running)',
            $this->runCommand('aggregate', ['--current' => true])->getDisplay()
        );
        $log = $this->runCommand('log', ['--current' => true])->getDisplay();
        $this->assertStringContainsString('10:30 - --:--', $log);
    }

    public function testRunningFrameIsClippedToTheRange(): void
    {
        $this->startFrame('2026-03-09 23:00');

        $this->assertSame(6300 + 12 * 3600, $this->getJson('report', ['--current' => true])['time']);
        $yesterday = ['--from' => '2026-03-09', '--to' => '2026-03-09', '--current' => true];
        $this->assertSame(3600, $this->getJson('report', $yesterday)['time']);
        $this->assertSame([3600], array_column($this->getJson('aggregate', $yesterday), 'time'));
    }

    #[DataProvider('provideCommands')]
    public function testIssueFilterUsesTheIssueKeysThatAreShown(string $name): void
    {
        // Older versions cut off long numbers and stored names of standards as issue keys
        $this->storeFrames(
            $this->rawFrame('bbbbbbb1', '08:00', '09:00', 201, 'AB-1234567 long', ['issues' => ['AB-12345']]),
            $this->rawFrame('bbbbbbb2', '09:00', '11:00', 201, 'UTF-8 import', ['issues' => ['UTF-8']])
        );

        $rows = static fn(array $lines): int => count($lines) - 1;
        $this->assertGreaterThan(0, $rows($this->getLines($name, ['--issue-key' => ['AB-1234567']])));
        $this->assertSame(0, $rows($this->getLines($name, ['--issue-key' => ['AB-12345']])));
        $this->assertStringNotContainsString(
            'AB-1234567',
            $this->runCommand($name, ['--ignore-issue-key' => ['AB-1234567'], '--csv' => true])->getDisplay()
        );
        $this->assertGreaterThan(0, $rows($this->getLines($name, ['--ignore-issue-key' => ['AB-1234567', 'UTF-8']])));
    }

    #[DataProvider('provideCommands')]
    public function testDamagedRunningFrameIsReportedOnStderr(string $name): void
    {
        $this->currentFrameStorage->write(['uuid' => ['cccccccc']] + $this->rawFrame('cccccccc', '10:30', null, 201));

        $tester = $this->runCommand($name, ['--current' => true, '--csv' => true]);

        $this->assertStringContainsString('AB-1', $tester->getDisplay());
        $this->assertStringContainsString('1 frame(s) could not be read', $tester->getErrorOutput());
    }

    /**
     * @param array<string, mixed> $filter
     */
    #[DataProvider('provideFiltersWithoutRunningFrame')]
    public function testFiltersApplyToTheRunningFrame(array $filter): void
    {
        $this->startFrame('10:30');

        foreach (['log', 'report', 'aggregate'] as $name) {
            $this->assertNotContains('AB-9', $this->getIssueKeys($name, $filter + ['--current' => true]), $name);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideFiltersWithoutRunningFrame(): iterable
    {
        yield 'other day' => [['--from' => '2026-03-09', '--to' => '2026-03-09']];
        yield 'other project' => [['--project' => ['closed']]];
        yield 'ignored project' => [['--ignore-project' => ['101']]];
        yield 'other issue' => [['--issue-key' => ['AB-1']]];
        yield 'ignored issue' => [['--ignore-issue-key' => ['AB-9']]];
    }

    public function testStoredFrameWithoutStopIsNotRunning(): void
    {
        $this->startFrame('10:30');
        $this->storeFrames($this->rawFrame('bbbbbbb1', '2026-03-10 06:00', null, 201));

        $this->assertSame(5400, $this->getJson('report', ['--current' => true])['time']);
    }

    public function testFramesOfTheNeighbouringDaysAreNotPartOfTheDay(): void
    {
        $this->storeFrames(
            $this->rawFrame('bbbbbbb1', '2026-03-09 22:00', '2026-03-10 00:00', 201),
            $this->rawFrame('bbbbbbb2', '2026-03-10 23:59:59', '2026-03-11 01:00', 201),
            $this->rawFrame('bbbbbbb3', '2026-03-11 00:00', '2026-03-11 02:00', 201)
        );

        foreach ([['--day' => true], ['--from' => '2026-03-10 00:00', '--to' => '2026-03-11 00:00']] as $range) {
            $this->assertSame(['bbbbbbb2'], array_column($this->getJson('log', $range), 'id'));
        }
    }

    public function testAggregateCsvHasOneHeaderAndLocalTimes(): void
    {
        $this->storeFrames(
            $this->rawFrame('bbbbbbb1', '2026-03-09 08:00', '2026-03-09 09:00', 201, 'AB-1'),
            $this->rawFrame('bbbbbbb2', '08:00', '10:00', 202, 'AB-2')
        );

        $this->assertSame(
            [
                'from,to,issue_key,activity,time',
                '2026-03-09T00:00:00+01:00,2026-03-09T23:59:59+01:00,AB-1,Coding,3600',
                "2026-03-10T00:00:00+01:00,2026-03-10T23:59:59+01:00,AB-2,'=1+1,7200",
            ],
            $this->getLines('aggregate', ['--from' => '2026-03-09'])
        );
        $this->assertSame(
            ['from,to,issue_key,activity,time'],
            $this->getLines('aggregate', ['--from' => '2026-01-01', '--to' => '2026-01-02'])
        );
    }

    public function testReportCsvNamesTheLevelOfARow(): void
    {
        $range = '2026-03-10T00:00:00+01:00,2026-03-10T23:59:59+01:00';

        $this->assertSame(
            [
                'from,to,project,activity,issue_key,time,level',
                "{$range},Website,,,3600,project",
                "{$range},Website,Coding,,3600,activity",
                "{$range},Website,Coding,AB-1,3600,issue_key",
            ],
            $this->getLines('report', ['--project' => ['101']])
        );
        $timespan = $this->getJson('report')['timespan'];
        $this->assertSame('2026-03-10T00:00:00+01:00', $timespan['from']);
    }

    public function testAggregateJsonHasPlainFrames(): void
    {
        $report = $this->getJson('aggregate', ['--project' => ['101']])[0];

        $this->assertSame('2026-03-10T00:00:00+01:00', $report['timespan']['from']);
        $this->assertSame([[
            'uuid' => 'aaaaaaa1',
            'start' => '2026-03-10T08:00:00+01:00',
            'stop' => '2026-03-10T09:00:00+01:00',
            'issueKeys' => ['AB-1'],
            'isIndividual' => false,
            'roleId' => 5,
            'description' => 'AB-1 web',
            'activity' => ['entityKey' => ['source' => 'zebra', 'id' => '201'], 'name' => 'Coding', 'alias' => null],
            'project' => ['entityKey' => ['source' => 'zebra', 'id' => '101'], 'name' => 'Website'],
        ]], $report['frames']);
    }

    public function testAggregateRowsOfADeletedActivityShowTheirOwnTime(): void
    {
        $this->storeFrames(
            $this->rawFrame('bbbbbbb1', '08:00', '09:00', 'dddddddd'),
            $this->rawFrame('bbbbbbb2', '09:00', '11:00', 'dddddddd')
        );

        $rows = array_values(array_filter(
            explode("\n", $this->runCommand('aggregate')->getDisplay()),
            static fn(string $line) => str_contains($line, 'Deleted Activity')
        ));
        $minutes = 0;
        foreach ($rows as $row) {
            $this->assertSame(1, preg_match('/\| (\d)h 0m/', $row, $matches), $row);
            $minutes += 60 * (int) $matches[1];
        }

        $this->assertSame(180, $minutes);
    }

    public function testUserTextIsShownLiterally(): void
    {
        $description = "<fg=bogus>x <info>y</info> a\\<info>b \e[2J\e]0;title\x07end";
        $this->storeFrames($this->rawFrame('bbbbbbb1', '08:00', '09:00', 201, $description));

        foreach (['log', 'aggregate'] as $name) {
            $display = $this->runCommand($name)->getDisplay();
            $this->assertStringContainsString('<fg=bogus>x <info>y</info>', $display);
            $this->assertStringNotContainsString("\e", $display);
            $this->assertStringNotContainsString('title', $display);
        }
        $this->assertSame($description, $this->getJson('aggregate')[0]['frames'][0]['description']);
    }

    public function testReportWithPagerWritesToStdout(): void
    {
        $tester = $this->runCommand('report', ['--pager' => true]);

        $this->assertStringContainsString('Total: 1h 45m 0s', $tester->getDisplay());
        $this->assertSame('', $tester->getErrorOutput());
    }

    private function startFrame(string $start): void
    {
        $this->currentFrameStorage->write($this->rawFrame('cccccccc', $start, null, 201, 'AB-9 running'));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string>
     */
    private function getIssueKeys(string $name, array $options): array
    {
        preg_match_all('/AB-\d/', $this->runCommand($name, $options + ['--csv' => true])->getDisplay(), $matches);
        $keys = array_values(array_unique($matches[0]));
        sort($keys);

        return $keys;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string>
     */
    private function getLines(string $name, array $options): array
    {
        return explode("\n", rtrim($this->runCommand($name, $options + ['--csv' => true])->getDisplay(), "\n"));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<array-key, mixed>
     */
    private function getJson(string $name, array $options = []): array
    {
        $json = $this->runCommand($name, $options + ['--json' => true])->getDisplay();

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runCommand(string $name, array $options = [], int $expectedStatus = 0): CommandTester
    {
        $tester = new CommandTester($this->createCommand($name));
        $range = array_key_exists('--from', $options) ? [] : ['--day' => true];
        $status = $tester->execute($options + $range, ['capture_stderr_separately' => true]);
        $this->assertSame($expectedStatus, $status, $tester->getErrorOutput());

        return $tester;
    }

    private function createCommand(string $name): Command
    {
        $timezone = new TimezoneFormatter();
        $completion = new ProjectAutocompletion($this->projects);
        $service = new ReportService($this->projects, $timezone);

        return match ($name) {
            'log' => new LogCommand($this->frames, $timezone, $this->projects, $completion),
            'report' => new ReportCommand($this->frames, $service, $timezone, $this->projects),
            default => new AggregateCommand($this->frames, $service, $timezone, $this->projects),
        };
    }
}
