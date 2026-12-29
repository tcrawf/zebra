<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Frame;

use Carbon\CarbonInterface;

/**
 * Calculates how much of a frame lies within a period.
 */
final class FrameDuration
{
    /**
     * Get the seconds of a frame within a period, so that a frame that spans midnight counts on both days
     * with its respective share only.
     *
     * @param FrameInterface $frame
     * @param CarbonInterface $from Start of the period
     * @param CarbonInterface $to End of the period, 23:59:59.999999 counts as the full day
     * @return int|null Null if the frame is still active or outside of the period
     */
    public static function within(FrameInterface $frame, CarbonInterface $from, CarbonInterface $to): ?int
    {
        $duration = $frame->getDuration();
        if ($duration === null || $frame->stopTime === null) {
            return null;
        }

        $fromTimestamp = $from->getTimestamp();
        $toTimestamp = $to->getTimestamp() + ($to->microsecond > 0 ? 1 : 0);
        $startTimestamp = $frame->startTime->getTimestamp();
        $stopTimestamp = $frame->stopTime->getTimestamp();

        if ($startTimestamp >= $fromTimestamp && $stopTimestamp <= $toTimestamp) {
            return $duration;
        }

        $overlap = min($stopTimestamp, $toTimestamp) - max($startTimestamp, $fromTimestamp);

        return $overlap > 0 ? $overlap : null;
    }
}
