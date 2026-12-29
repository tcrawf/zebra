<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use Symfony\Component\Console\Command\Command;
use Tcrawf\Zebra\Tests\Helper\TimesheetSyncTestCase;

class TimesheetPullCommandTest extends TimesheetSyncTestCase
{
    public function testPullWithNoTimesheets(): void
    {
        $this->api->setEntry(555, ['date' => '2026-03-09']);
        $output = $this->pull([], []);

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertStringContainsString('No remote timesheets found for 2026-03-10', $output);
        $this->assertSame([], $this->timesheets->all());
    }

    public function testPullWithDateOption(): void
    {
        $this->api->setEntry(555, ['date' => '2024-01-15']);
        $this->api->setEntry(556, ['date' => '2024-01-16']);
        $this->pull(['--date' => '2024-01-15'], ['Confirm all']);

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertNotNull($this->timesheets->getByZebraId(555));
        $this->assertNull($this->timesheets->getByZebraId(556));
    }

    public function testPullWithYesterdayOption(): void
    {
        $this->api->setEntry(555, ['date' => '2026-03-09']);
        $this->pull(['--yesterday' => true], ['Confirm all']);

        $this->assertNotNull($this->timesheets->getByZebraId(555));
    }

    public function testPullWithInvalidDate(): void
    {
        $this->assertStringContainsString('Invalid date format', $this->pull(['--date' => 'invalid-date']));
        $this->assertSame(Command::FAILURE, $this->status);
    }

    public function testPullWithImpossibleDate(): void
    {
        $output = $this->pull(['--date' => '2025-02-30']);
        $this->assertStringContainsString('The date 2025-02-30 does not exist', $output);
        $this->assertSame(Command::FAILURE, $this->status);
        $this->assertSame([], $this->api->requests);
    }

    public function testPullWithBothDateAndYesterdayOptions(): void
    {
        $output = $this->pull(['--date' => '2024-01-15', '--yesterday' => true]);
        $this->assertStringContainsString('Cannot specify both --date and --yesterday', $output);
        $this->assertSame(Command::FAILURE, $this->status);
    }

    public function testPullWithConfirmAll(): void
    {
        $this->api->setEntry(555, ['description' => 'One']);
        $this->api->setEntry(556, ['description' => 'Two', 'time' => 2.5]);
        $output = $this->pull([], ['Confirm all']);

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertStringContainsString('Timesheets to be pulled', $output);
        $this->assertStringContainsString('Pulled 2 timesheet(s)', $output);
        $this->assertSame('One', $this->timesheets->getByZebraId(555)?->description);
        $this->assertSame(2.5, $this->timesheets->getByZebraId(556)?->time);
    }

    public function testPullWithConfirmEach(): void
    {
        $this->api->setEntry(555);
        $this->api->setEntry(556);
        $output = $this->pull([], ['Confirm each', 'no', 'yes']);

        $this->assertStringContainsString('Skipped 1 timesheet(s)', $output);
        $this->assertNull($this->timesheets->getByZebraId(555));
        $this->assertNotNull($this->timesheets->getByZebraId(556));
    }

    public function testPullWithAbort(): void
    {
        $this->api->setEntry(555);
        $output = $this->pull([], ['Abort']);

        $this->assertSame(Command::SUCCESS, $this->status);
        $this->assertStringContainsString('Pull cancelled', $output);
        $this->assertSame([], $this->timesheets->all());
    }

    public function testPullKeepsWhatZebraDoesNotKnow(): void
    {
        $this->createSyncedTimesheet();
        $data = $this->getTimesheet()->toArray();
        $this->storeTimesheet(['frameUuids' => ['aaaaaaa1'], 'doNotSync' => true] + $data);
        $this->changeEntry(['time' => 2.0]);
        $this->pull();

        $timesheet = $this->getTimesheet();
        $this->assertSame(2.0, $timesheet->time);
        $this->assertSame(['aaaaaaa1'], $timesheet->frameUuids);
        $this->assertTrue($timesheet->doNotSync);
    }
}
