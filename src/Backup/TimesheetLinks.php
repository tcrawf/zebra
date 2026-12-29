<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Backup;

/**
 * Keeps the links between local timesheets and their entries in Zebra when an older backup is restored.
 * Without its Zebra ID, a timesheet would be pushed as a new entry and be billed twice.
 */
final readonly class TimesheetLinks
{
    /** @var array<array-key, mixed> The timesheets of the backup, with the current Zebra IDs and sync flags */
    public array $restored;
    /** @var list<array<string, mixed>> Timesheets that exist in Zebra, but not in the backup */
    public array $onlyInZebra;
    /** @var list<array<string, mixed>> Timesheets without Zebra ID that are not in the current data */
    public array $unknown;

    /**
     * @param array<array-key, mixed> $backup
     * @param array<array-key, mixed> $current
     */
    public function __construct(array $backup, array $current)
    {
        $current = array_filter($current, is_array(...));

        foreach (array_keys($backup) as $uuid) {
            // A timesheet marked "do not sync" since the backup must not be pushed either
            foreach (['zebraId', 'doNotSync'] as $field) {
                if (isset($current[$uuid][$field])) {
                    $backup[$uuid][$field] = $current[$uuid][$field];
                }
            }
        }
        $this->restored = $backup;

        $zebraIds = array_filter(array_column($backup, 'zebraId'), is_int(...));
        $this->onlyInZebra = array_values(array_filter(
            $current,
            static fn(array $timesheet): bool => isset($timesheet['zebraId'])
                && !in_array($timesheet['zebraId'], $zebraIds, true)
        ));
        $this->unknown = array_values(array_filter(
            array_diff_key($backup, $current),
            static fn(array $timesheet): bool => !isset($timesheet['zebraId'])
                && ($timesheet['doNotSync'] ?? false) !== true
        ));
    }
}
