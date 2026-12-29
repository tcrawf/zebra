<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Timesheet;

use InvalidArgumentException;

/**
 * Parses the hours of a timesheet that a user enters.
 */
final class TimesheetHours
{
    private const float MAXIMUM = 24.0;

    /**
     * @param mixed $value Text such as "1.5" or "1,5", or a number from JSON
     * @return float Positive multiple of 0.25, at most 24
     * @throws InvalidArgumentException
     */
    public static function parse(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            $hours = (float) $value;
        } elseif (is_string($value) && preg_match('/^-?\d+(?:[.,]\d+)?$/D', trim($value)) === 1) {
            $hours = (float) str_replace(',', '.', trim($value));
        } else {
            throw new InvalidArgumentException(sprintf(
                'Time must be a number of hours such as 1.5 or 1,5, got: %s',
                is_scalar($value) ? var_export($value, true) : get_debug_type($value)
            ));
        }

        if ($hours <= 0) {
            throw new InvalidArgumentException("Time must be positive, got: {$hours}");
        }
        if ($hours > self::MAXIMUM) {
            throw new InvalidArgumentException("Time must not be more than 24 hours, got: {$hours}");
        }
        if (abs($hours * 4 - round($hours * 4)) > 0.0001) {
            throw new InvalidArgumentException("Time must be a multiple of 0.25, got: {$hours}");
        }

        return round($hours * 4) / 4;
    }
}
