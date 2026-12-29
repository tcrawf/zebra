<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Frame;

use PHPUnit\Framework\Attributes\DataProvider;
use Tcrawf\Zebra\Exception\ActivityNotAvailableException;
use Tcrawf\Zebra\Exception\FrameOverlapException;
use Tcrawf\Zebra\Exception\FrameUuidCollisionException;
use Tcrawf\Zebra\Exception\InvalidTimeException;
use Tcrawf\Zebra\Frame\FrameFormatter;
use Tcrawf\Zebra\Tests\Helper\TrackingTestCase;

class TrackingRulesTest extends TrackingTestCase
{
    public function testFrameWithFormerRoleStaysReadableAndKeepsTheRole(): void
    {
        $frame = $this->addFrame('09:00', '10:00', roleId: 11);
        $this->setRoles([10 => 'Developer']);

        $loaded = $this->frames->get($frame->uuid);
        $this->assertSame(11, $loaded?->role?->id);
        $this->assertSame('Former role (ID: 11)', $loaded->role->name);
        $this->assertSame(11, $loaded->toArray()['roleId']);
    }

    public function testFormerRoleIsNotUsedAsLastRole(): void
    {
        $this->addFrame('08:00', '09:00', roleId: 10);
        $this->addFrame('09:00', '10:00', roleId: 11);
        $this->assertSame(11, $this->frames->getLastUsedRoleForActivity($this->activity(2001))?->id);

        $this->setRoles([10 => 'Developer']);
        $this->assertSame(10, $this->frames->getLastUsedRoleForActivity($this->activity(2001))?->id);

        $this->setRoles([12 => 'Designer']);
        $this->assertNull($this->frames->getLastUsedRoleForActivity($this->activity(2001)));
    }

    #[DataProvider('overlapProvider')]
    public function testOverlappingTimeIsRefused(string $from, string $to, bool $isAllowed): void
    {
        $this->addFrame('09:00', '10:00');
        $this->startFrame('11:00');
        if (!$isAllowed) {
            $this->expectException(FrameOverlapException::class);
        }

        $frame = $this->track->add($this->activity(2002), $this->time($from), $this->time($to));
        $this->assertNotNull($this->frames->get($frame->uuid));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function overlapProvider(): array
    {
        return [
            'touches both' => ['10:00', '11:00', true],
            'ends at the start' => ['08:00', '09:00', true],
            'end of the frame' => ['09:59', '10:30', false],
            'start of the frame' => ['08:00', '09:01', false],
            'inside of the frame' => ['09:15', '09:30', false],
            'around the frame' => ['08:00', '10:30', false],
            'running frame' => ['11:30', '11:45', false],
        ];
    }

    public function testOverlapNamesTheOtherFrameAndCanBeForced(): void
    {
        $other = $this->addFrame('09:00', '10:00');
        try {
            $this->track->add($this->activity(2002), $this->time('09:30'), $this->time('10:30'));
            $this->fail('The overlap was not detected.');
        } catch (FrameOverlapException $e) {
            $this->assertStringContainsString($other->uuid . ' (2026-03-10 09:00 - 10:00, Coding)', $e->getMessage());
        }

        $this->track->add(
            $this->activity(2002),
            $this->time('09:30'),
            $this->time('10:30'),
            allowOverlap: true
        );
        $this->assertCount(2, $this->frames->all());
    }

    #[DataProvider('invalidAddProvider')]
    public function testAddRefusesInvalidTimes(string $from, string $to, string $message): void
    {
        $this->expectException(InvalidTimeException::class);
        $this->expectExceptionMessage($message);

        $this->track->add($this->activity(2001), $this->time($from), $this->time($to));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function invalidAddProvider(): array
    {
        return [
            'no duration' => ['10:00', '10:00', 'without duration'],
            'ends in the future' => ['11:00', '12:01', 'in the future'],
            'completely in the future' => ['2027-03-10 09:00', '2027-03-10 10:00', 'in the future'],
        ];
    }

    public function testStopRefusesFrameWithoutDuration(): void
    {
        $this->startFrame('12:00');
        try {
            $this->track->stop();
            $this->fail('The frame was stopped.');
        } catch (InvalidTimeException $e) {
            $this->assertStringContainsString('zebra cancel', $e->getMessage());
            $this->assertStringContainsString('--at', $e->getMessage());
        }

        $this->assertTrue($this->track->isStarted());
        $this->assertSame([], $this->frames->all());
    }

    public function testStopAfterLostClearOnlyClears(): void
    {
        $this->startFrame('09:00');
        $current = $this->currentFrameStorage->read();
        $this->track->stop($this->time('10:00'));
        $this->currentFrameStorage->write($current);

        $frame = $this->track->stop();

        $this->assertSame($this->time('10:00')->getTimestamp(), $frame->getStopTimestamp());
        $this->assertFalse($this->track->isStarted());
        $this->assertCount(1, $this->frames->all());
    }

    public function testStopDoesNotLoseAnotherFrameWithTheSameUuid(): void
    {
        $this->startFrame('09:00');
        $current = $this->currentFrameStorage->read();
        $this->track->stop($this->time('10:00'));
        $this->currentFrameStorage->write(['start' => $this->time('11:00')->getTimestamp()] + $current);

        try {
            $this->track->stop();
            $this->fail('The frame was replaced.');
        } catch (FrameUuidCollisionException) {
            $this->assertTrue($this->track->isStarted());
        }
    }

    public function testStartOnInactiveProjectIsRefused(): void
    {
        $activity = $this->activity(2001);
        $this->setInactiveProjects(100);

        $this->expectException(ActivityNotAvailableException::class);
        $this->expectExceptionMessage('its project "Website" is not active');
        $this->track->start($activity);
    }

    public function testDeletedActivityIsRefusedForNewFrames(): void
    {
        $frame = $this->addFrame('09:00', '10:00', activityId: 9999);
        $activity = $this->frames->get($frame->uuid)?->activity;
        $this->assertNotNull($activity);

        foreach (
            [
                fn() => $this->track->start($activity),
                fn() => $this->track->add($activity, $this->time('10:00'), $this->time('11:00')),
            ] as $track
        ) {
            try {
                $track();
                $this->fail('Time was tracked on a deleted activity.');
            } catch (ActivityNotAvailableException $e) {
                $this->assertStringContainsString('ID 9999 no longer exists', $e->getMessage());
            }
        }
    }

    public function testStartCanStopTheRunningFrame(): void
    {
        $running = $this->startFrame('09:00');

        $frame = $this->track->start($this->activity(2002), startAt: $this->time('11:00'), stopCurrent: true);

        $this->assertSame($frame->uuid, $this->track->getCurrent()?->uuid);
        $this->assertSame(
            $this->time('11:00')->getTimestamp(),
            $this->frames->get($running->uuid)?->getStopTimestamp()
        );
        $this->assertSame($this->time('11:00')->getTimestamp(), $frame->getStartTimestamp());
    }

    #[DataProvider('failedSwitchProvider')]
    public function testFailedStartDoesNotStopTheRunningFrame(string $startAt, int $activityId): void
    {
        $this->addFrame('07:00', '08:00');
        $running = $this->startFrame('09:00');
        $activity = $this->activity($activityId);
        $this->setInactiveProjects(200);

        try {
            $this->track->start($activity, startAt: $this->time($startAt), stopCurrent: true);
            $this->fail('The frame was started.');
        } catch (InvalidTimeException | ActivityNotAvailableException) {
            $this->assertSame($running->uuid, $this->track->getCurrent()?->uuid);
            $this->assertNull($this->frames->get($running->uuid));
        }
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function failedSwitchProvider(): array
    {
        return [
            'before the previous frame ends' => ['07:30', 2001],
            'before the running frame starts' => ['08:30', 2001],
            'when the running frame starts' => ['09:00', 2001],
            'in the future' => ['13:00', 2001],
            'inactive project' => ['11:00', 3001],
        ];
    }

    public function testFrameSummary(): void
    {
        $running = $this->startFrame('09:00');
        $this->assertSame(
            "frame {$running->uuid} (2026-03-10 09:00 - still running, Activity)",
            FrameFormatter::summarize($running)
        );

        $overMidnight = $this->addFrame('2026-03-09 23:00', '01:00');
        $this->assertStringContainsString(
            '(2026-03-09 23:00 - 2026-03-10 01:00, Activity)',
            FrameFormatter::summarize($overMidnight)
        );
    }
}
