<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Exception;

use Tcrawf\Zebra\Frame\FrameFormatter;
use Tcrawf\Zebra\Frame\FrameInterface;

/**
 * Exception thrown when attempting to start a frame when one is already started.
 */
class FrameAlreadyStartedException extends TrackException
{
    public static function with(FrameInterface $currentFrame): self
    {
        return new self(sprintf(
            'A frame is already started. Stop or cancel the current frame before starting a new one, ' .
            'or use --stop to stop it now. Current frame: UUID=%s, Start=%s, Activity=%s, Role=%s',
            $currentFrame->uuid,
            FrameFormatter::formatStart($currentFrame)->toIso8601String(),
            $currentFrame->activity->name,
            $currentFrame->isIndividual ? 'Individual' : ($currentFrame->role->name ?? 'No role')
        ));
    }
}
