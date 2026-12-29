<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Exception;

/**
 * Exception thrown when time cannot be tracked on an activity, because it was deleted or its project is closed.
 */
class ActivityNotAvailableException extends TrackException
{
}
