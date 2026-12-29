<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Timesheet;

/**
 * Finds the differences between a local timesheet and its entry in Zebra.
 */
final class TimesheetComparison
{
    public const string INDIVIDUAL = 'individual flag';

    /**
     * Fields that the response of Zebra did not contain are not compared, because their value is unknown.
     *
     * @return array<string, string> The value in Zebra by the name of the field
     */
    public static function getDifferences(TimesheetInterface $local, TimesheetInterface $remote): array
    {
        $differences = [];

        if ($local->activityKey->toString() !== $remote->activityKey->toString()) {
            $differences['activity'] = $remote->activity->name;
        }
        if ($local->date->format('Y-m-d') !== $remote->date->format('Y-m-d')) {
            $differences['date'] = $remote->date->format('Y-m-d');
        }
        if (abs($local->time - $remote->time) >= 0.001) {
            $differences['time'] = sprintf('%.2f hours', $remote->time);
        }
        if (self::normalize($local->description) !== self::normalize($remote->description)) {
            $differences['description'] = $remote->description;
        }

        $isKnown = static fn(string $field): bool => !in_array($field, $remote->missingFields, true);
        if (
            $isKnown('clientDescription')
            && self::normalize($local->clientDescription) !== self::normalize($remote->clientDescription)
        ) {
            $differences['client description'] = $remote->clientDescription ?? 'none';
        }
        if ($isKnown('role') && $local->roleId !== $remote->roleId) {
            $differences['role'] = $remote->role->name ?? 'none';
        }
        if ($isKnown('individualAction') && $local->individualAction !== $remote->individualAction) {
            $differences[self::INDIVIDUAL] = $remote->individualAction ? 'yes' : 'no';
        }

        return $differences;
    }

    /**
     * Different line breaks and surrounding white space are not a change by the user.
     */
    private static function normalize(?string $text): string
    {
        return trim(str_replace("\r\n", "\n", $text ?? ''));
    }
}
