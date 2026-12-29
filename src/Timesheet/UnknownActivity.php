<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Timesheet;

use Tcrawf\Zebra\Activity\Activity;
use Tcrawf\Zebra\Activity\ActivityInterface;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\EntityKey\EntityKeyInterface;

/**
 * Placeholder for an activity that is missing in the project data. It keeps timesheets of that activity usable,
 * but no time can be booked on it.
 */
final class UnknownActivity
{
    /**
     * Frames use the same project ID for their placeholder.
     */
    private const int PROJECT_ID = 0;

    public static function create(EntityKeyInterface $activityKey): ActivityInterface
    {
        return new Activity(
            $activityKey,
            "Deleted Activity (ID: {$activityKey->toString()})",
            '',
            EntityKey::zebra(self::PROJECT_ID)
        );
    }

    public static function is(ActivityInterface $activity): bool
    {
        return $activity->projectEntityKey->id === self::PROJECT_ID;
    }
}
