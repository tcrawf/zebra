<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command\Trait;

use Tcrawf\Zebra\Frame\FrameInterface;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;

/**
 * Trait for finding the frame that the user means.
 */
trait FrameResolutionTrait
{
    /**
     * Find a completed frame by UUID or index, or the running frame by UUID.
     *
     * @param string|null $identifier UUID, index (-1 or 1 for the last completed frame, -2 for the one before),
     *   or null for the running frame or, if there is none, the last completed one
     * @return FrameInterface|null
     */
    private function resolveFrame(?string $identifier): ?FrameInterface
    {
        $frames = $this->getFrameRepository();

        if ($identifier === null) {
            $currentFrame = $frames->getCurrent();
            if ($currentFrame !== null) {
                return $currentFrame;
            }
            $identifier = '-1';
        }

        // A UUID has eight characters, which can all be digits
        if (preg_match('/^-?\d+$/', $identifier) !== 1 || strlen($identifier) === 8) {
            $currentFrame = $frames->getCurrent();

            return $frames->get($identifier) ?? ($currentFrame?->uuid === $identifier ? $currentFrame : null);
        }

        $completedFrames = array_values(array_filter(
            $frames->all(),
            static fn(FrameInterface $frame): bool => !$frame->isActive()
        ));
        usort(
            $completedFrames,
            static fn(FrameInterface $a, FrameInterface $b): int
                => $b->getStartTimestamp() <=> $a->getStartTimestamp()
        );

        return $completedFrames[abs((int) $identifier) - 1] ?? null;
    }

    abstract protected function getFrameRepository(): FrameRepositoryInterface;
}
