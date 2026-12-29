<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Track;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Tcrawf\Zebra\Activity\Activity;
use Tcrawf\Zebra\Config\ConfigFileStorageInterface;
use Tcrawf\Zebra\Exception\ActivityNotAvailableException;
use Tcrawf\Zebra\Exception\FrameAlreadyStartedException;
use Tcrawf\Zebra\Exception\FrameOverlapException;
use Tcrawf\Zebra\Exception\InvalidTimeException;
use Tcrawf\Zebra\Exception\NoFrameStartedException;
use Tcrawf\Zebra\Frame\FrameFactory;
use Tcrawf\Zebra\Frame\FrameInterface;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Project\ProjectInterface;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Project\ProjectStatus;
use Tcrawf\Zebra\Role\RoleInterface;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;
use Tcrawf\Zebra\User\UserRepositoryInterface;

/**
 * Service class for tracking time frames.
 * Provides Watson-like functionality for starting, stopping, adding, and canceling frames.
 */
readonly class Track implements TrackInterface
{
    /**
     * Initialize the Track service with required dependencies.
     *
     * @param FrameRepositoryInterface $frameRepository Repository for frame storage operations
     * @param ConfigFileStorageInterface $config Configuration storage
     * @param ProjectRepositoryInterface $projectRepository Repository for project/activity lookup
     * @param UserRepositoryInterface $userRepository Repository for user and role information
     * @param TimezoneFormatter $timezoneFormatter Timezone formatting service
     */
    public function __construct(
        private FrameRepositoryInterface $frameRepository,
        /** @phpstan-ignore-next-line property.onlyWritten */
        private ConfigFileStorageInterface $config,
        private ProjectRepositoryInterface $projectRepository,
        private UserRepositoryInterface $userRepository,
        private TimezoneFormatter $timezoneFormatter
    ) {
    }

    /**
     * Start tracking a new frame.
     *
     * @param Activity $activity The activity to track
     * @param string|null $description Optional description for the frame
     * @param CarbonInterface|null $startAt Optional start time (defaults to current time)
     * @param bool $gap If false, start time will be set to the previous frame's stop time
     * @param bool $isIndividual If true, frame is an individual action and doesn't require a role
     * @param RoleInterface|null $role Optional role (defaults to user's default role if not individual)
     * @param bool $stopCurrent If true, a running frame is stopped at the start time of the new frame.
     *   Nothing is stopped if the new frame cannot be started.
     * @return FrameInterface The started frame
     * @throws FrameAlreadyStartedException If a frame is already started
     * @throws InvalidTimeException If start time is invalid (in future, before previous frame ends)
     * @throws ActivityNotAvailableException If the activity was deleted or its project is not active
     */
    public function start(
        Activity $activity,
        ?string $description = null,
        ?CarbonInterface $startAt = null,
        bool $gap = true,
        bool $isIndividual = false,
        ?RoleInterface $role = null,
        bool $stopCurrent = false
    ): FrameInterface {
        // Check if frame is already started
        $currentFrame = $this->frameRepository->getCurrent();
        if ($currentFrame !== null && !$stopCurrent) {
            throw FrameAlreadyStartedException::with($currentFrame);
        }

        // Determine start time
        $now = Carbon::now()->utc();
        $startTime = $startAt !== null ? $startAt->utc() : $now;
        $lastFrame = $this->getLastFrame();

        // Handle no-gap logic. A running frame is stopped at the start time, so there is no gap in this case.
        if (!$gap && $currentFrame === null && $lastFrame?->stopTime !== null) {
            $startTime = $lastFrame->stopTime;
        }

        // Validate start time isn't in the future
        if ($startTime->gt($now)) {
            $startTimeLocal = $this->timezoneFormatter->toLocal($startTime);
            $nowLocal = $this->timezoneFormatter->toLocal($now);
            throw new InvalidTimeException(
                'Cannot start a frame in the future. ' .
                "Start time: {$startTimeLocal->toIso8601String()}, " .
                "Current time: {$nowLocal->toIso8601String()}"
            );
        }

        // Validate start time isn't before previous frame ends
        if ($lastFrame?->stopTime !== null && $startTime->lt($lastFrame->stopTime)) {
            $startTimeLocal = $this->timezoneFormatter->toLocal($startTime);
            $lastFrameStopLocal = $this->timezoneFormatter->toLocal($lastFrame->stopTime);
            throw new InvalidTimeException(
                'Cannot start a frame before the previous frame ends. ' .
                "Start time: {$startTimeLocal->toIso8601String()}, " .
                "Previous frame stop time: {$lastFrameStopLocal->toIso8601String()}"
            );
        }

        if ($currentFrame !== null) {
            $this->assertCanStop($currentFrame, $startTime);
        }

        $project = $this->getProjectOfActivity($activity);
        if ($project->status !== ProjectStatus::Active->value) {
            throw new ActivityNotAvailableException(sprintf(
                'Cannot track time on activity "%s": its project "%s" is not active. Choose another activity.',
                $activity->name,
                $project->name
            ));
        }

        // Create frame
        $frame = FrameFactory::create(
            $startTime,
            null, // No stop time (active frame)
            $activity,
            $isIndividual,
            $this->getRoleForNewFrame($activity, $isIndividual, $role),
            $description ?? '',
            null,
            $this->frameRepository->allocateUnusedFrameUuid()
        );

        // Everything is validated, so a failed start cannot leave the user without a running frame
        if ($currentFrame !== null) {
            $this->frameRepository->completeCurrent($startTime);
        }

        // Save as current frame
        $this->frameRepository->saveCurrent($frame);

        return $frame;
    }

    /**
     * Stop the current frame.
     *
     * @param CarbonInterface|null $stopAt Optional stop time (defaults to current time)
     * @return FrameInterface The completed frame
     * @throws NoFrameStartedException If no frame is started
     * @throws InvalidTimeException If stop time is invalid (in future, not after start time)
     */
    public function stop(?CarbonInterface $stopAt = null): FrameInterface
    {
        // Check if frame is started
        $currentFrame = $this->frameRepository->getCurrent();
        if ($currentFrame === null) {
            throw new NoFrameStartedException('No frame is started. Start a frame before stopping.');
        }

        // Determine stop time
        $now = Carbon::now()->utc();
        $stopTime = $stopAt !== null ? $stopAt->utc() : $now;

        // Validate stop time isn't in the future
        if ($stopTime->gt($now)) {
            $stopTimeLocal = $this->timezoneFormatter->toLocal($stopTime);
            $nowLocal = $this->timezoneFormatter->toLocal($now);
            throw new InvalidTimeException(
                'Cannot stop a frame in the future. ' .
                "Stop time: {$stopTimeLocal->toIso8601String()}, " .
                "Current time: {$nowLocal->toIso8601String()}"
            );
        }

        $this->assertCanStop($currentFrame, $stopTime);

        // Complete the current frame
        return $this->frameRepository->completeCurrent($stopTime);
    }

    /**
     * Add a completed frame (with both start and stop times).
     *
     * @param Activity $activity The activity to track
     * @param CarbonInterface $fromDate The start time
     * @param CarbonInterface $toDate The stop time
     * @param string|null $description Optional description for the frame
     * @param bool $isIndividual If true, frame is an individual action and doesn't require a role
     * @param RoleInterface|null $role Optional role (defaults to user's default role if not individual)
     * @param bool $allowOverlap If true, the frame may cover the same time as another frame
     * @return FrameInterface The added frame
     * @throws InvalidTimeException If date range is invalid (fromDate >= toDate, or in the future)
     * @throws FrameOverlapException If another frame covers part of the same time
     * @throws ActivityNotAvailableException If the activity was deleted
     */
    public function add(
        Activity $activity,
        CarbonInterface $fromDate,
        CarbonInterface $toDate,
        ?string $description = null,
        bool $isIndividual = false,
        ?RoleInterface $role = null,
        bool $allowOverlap = false
    ): FrameInterface {
        // Normalize to UTC
        $fromTime = $fromDate->utc();
        $toTime = $toDate->utc();

        $fromTimeLocal = $this->timezoneFormatter->toLocal($fromTime);
        $toTimeLocal = $this->timezoneFormatter->toLocal($toTime);

        // Validate date range
        if ($fromTime->gt($toTime)) {
            throw new InvalidTimeException(
                'Cannot add a frame where start time is after stop time. ' .
                "Start time: {$fromTimeLocal->toIso8601String()}, " .
                "Stop time: {$toTimeLocal->toIso8601String()}"
            );
        }

        if ($fromTime->getTimestamp() === $toTime->getTimestamp()) {
            throw new InvalidTimeException(
                'Cannot add a frame without duration. ' .
                "Start and stop time are both {$fromTimeLocal->toIso8601String()}."
            );
        }

        $now = Carbon::now()->utc();
        if ($toTime->gt($now)) {
            $nowLocal = $this->timezoneFormatter->toLocal($now);
            throw new InvalidTimeException(
                'Cannot add a frame that ends in the future. ' .
                "Stop time: {$toTimeLocal->toIso8601String()}, " .
                "Current time: {$nowLocal->toIso8601String()}"
            );
        }

        $this->getProjectOfActivity($activity);

        // Create frame
        $frame = FrameFactory::create(
            $fromTime,
            $toTime,
            $activity,
            $isIndividual,
            $this->getRoleForNewFrame($activity, $isIndividual, $role),
            $description ?? '',
            null,
            $this->frameRepository->allocateUnusedFrameUuid()
        );

        $overlappingFrame = $allowOverlap ? null : $this->frameRepository->findOverlapping($frame);
        if ($overlappingFrame !== null) {
            throw FrameOverlapException::with($overlappingFrame);
        }

        // Save frame
        $this->frameRepository->save($frame);

        return $frame;
    }

    /**
     * Cancel the current frame without saving it.
     *
     * @return FrameInterface The cancelled frame
     * @throws NoFrameStartedException If no frame is started
     */
    public function cancel(): FrameInterface
    {
        // Check if frame is started
        $currentFrame = $this->frameRepository->getCurrent();
        if ($currentFrame === null) {
            throw new NoFrameStartedException('No frame is started. Start a frame before canceling.');
        }

        // Clear the current frame
        $this->frameRepository->clearCurrent();

        return $currentFrame;
    }

    /**
     * Check if a frame is currently started.
     *
     * @return bool True if a frame is started, false otherwise
     */
    public function isStarted(): bool
    {
        return $this->frameRepository->getCurrent() !== null;
    }

    /**
     * Get the current frame, if one exists.
     *
     * @return FrameInterface|null The current frame, or null if none exists
     */
    public function getCurrent(): ?FrameInterface
    {
        return $this->frameRepository->getCurrent();
    }

    /**
     * Get the last (most recent) completed frame.
     * Frames are sorted by start time, descending.
     * Frames that end in the future are excluded.
     *
     * @return FrameInterface|null The last frame, or null if none exists
     */
    private function getLastFrame(): ?FrameInterface
    {
        $allFrames = $this->frameRepository->all();

        if (empty($allFrames)) {
            return null;
        }

        // Filter out frames that end in the future
        $now = Carbon::now()->utc();
        $validFrames = array_filter($allFrames, static function (FrameInterface $frame) use ($now): bool {
            // Only include frames that have a stop time and it's not in the future
            return $frame->stopTime !== null && !$frame->stopTime->gt($now);
        });

        if (empty($validFrames)) {
            return null;
        }

        // Sort frames by start time, descending (most recent first)
        usort($validFrames, static function (FrameInterface $a, FrameInterface $b): int {
            return $b->startTime->timestamp <=> $a->startTime->timestamp;
        });

        return $validFrames[0];
    }

    /**
     * @throws InvalidTimeException If the frame would have no or a negative duration
     */
    private function assertCanStop(FrameInterface $currentFrame, CarbonInterface $stopTime): void
    {
        $startTime = $currentFrame->startTime;
        if ($stopTime->getTimestamp() === $startTime->getTimestamp()) {
            throw new InvalidTimeException(
                'Cannot stop a frame at the time it starts, because it would have no duration. ' .
                'Discard it with "zebra cancel", or give another time with --at. ' .
                "Start time: {$this->timezoneFormatter->toLocal($startTime)->toIso8601String()}"
            );
        }

        if ($stopTime->lt($startTime)) {
            $stopTimeLocal = $this->timezoneFormatter->toLocal($stopTime);
            $startTimeLocal = $this->timezoneFormatter->toLocal($startTime);
            throw new InvalidTimeException(
                'Cannot stop a frame before it starts. ' .
                "Stop time: {$stopTimeLocal->toIso8601String()}, " .
                "Start time: {$startTimeLocal->toIso8601String()}"
            );
        }
    }

    /**
     * Get the project of an activity.
     * Frames show a placeholder for a deleted activity, but new time must not be tracked on it.
     *
     * @throws ActivityNotAvailableException
     */
    private function getProjectOfActivity(Activity $activity): ProjectInterface
    {
        $project = $this->projectRepository->getByActivityId($activity->entityKey);
        if ($project === null) {
            throw new ActivityNotAvailableException(sprintf(
                'The activity with ID %s no longer exists. Choose another activity.',
                $activity->entityKey->toString()
            ));
        }

        return $project;
    }

    /**
     * Get the provided role or the default role of the user. Individual frames have no role.
     */
    private function getRoleForNewFrame(Activity $activity, bool $isIndividual, ?RoleInterface $role): ?RoleInterface
    {
        if ($isIndividual) {
            return null;
        }

        $role ??= $this->userRepository->getCurrentUserDefaultRole();
        if ($role === null) {
            throw new \RuntimeException(
                ($activity->roleRequired
                    ? 'Activity requires a role. Either provide a role with --role option or mark the frame as ' .
                        'individual with --individual flag. '
                    : '') .
                'No default role found. Please configure user.defaultRole.id in config.json.'
            );
        }

        return $role;
    }
}
