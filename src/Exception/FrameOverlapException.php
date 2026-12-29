<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Exception;

use Tcrawf\Zebra\Frame\FrameFormatter;
use Tcrawf\Zebra\Frame\FrameInterface;

/**
 * Exception thrown when the time of a frame is already covered by another frame, so that it would be billed twice.
 */
class FrameOverlapException extends TrackException
{
    public static function with(FrameInterface $other): self
    {
        return new self(sprintf('The time overlaps with %s.', FrameFormatter::summarize($other)));
    }
}
