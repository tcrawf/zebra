<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Timesheet;

use InvalidArgumentException;

/**
 * Finds a local timesheet by its UUID, the beginning of its UUID, or its position.
 */
final class TimesheetResolver
{
    private const int MINIMUM_PREFIX_LENGTH = 4;

    public function __construct(
        private readonly LocalTimesheetRepositoryInterface $timesheetRepository
    ) {
    }

    /**
     * @param string $identifier UUID, at least four characters of it, or a position: 1 and -1 are the latest timesheet
     * @throws InvalidArgumentException If there is no such timesheet, or more than one
     */
    public function resolve(string $identifier): TimesheetInterface
    {
        $timesheets = null;
        if (preg_match('/^-?\d+$/D', $identifier) === 1) {
            $timesheets = $this->timesheetRepository->all();
            $position = abs((int) $identifier);
            if ($position >= 1 && $position <= count($timesheets)) {
                return $this->sortLatestFirst($timesheets)[$position - 1];
            }
        }

        $timesheet = $this->timesheetRepository->get($identifier);
        if ($timesheet !== null) {
            return $timesheet;
        }

        if (preg_match('/^[0-9a-f]+$/iD', $identifier) === 1) {
            if (strlen($identifier) < self::MINIMUM_PREFIX_LENGTH) {
                throw new InvalidArgumentException(sprintf(
                    "Timesheet '%s' not found. Use at least %d characters of the UUID.",
                    $identifier,
                    self::MINIMUM_PREFIX_LENGTH
                ));
            }

            $matches = array_values(array_filter(
                $timesheets ?? $this->timesheetRepository->all(),
                static fn(TimesheetInterface $timesheet): bool => stripos($timesheet->uuid, $identifier) === 0
            ));
            if (count($matches) > 1) {
                throw new InvalidArgumentException(sprintf(
                    "Ambiguous UUID '%s': matches %d timesheets. Please use a longer prefix.",
                    $identifier,
                    count($matches)
                ));
            }
            if ($matches !== []) {
                return $matches[0];
            }
        }

        throw new InvalidArgumentException("Timesheet '{$identifier}' not found");
    }

    /**
     * Within a day the order is the one of timesheet:list.
     *
     * @param array<TimesheetInterface> $timesheets
     * @return list<TimesheetInterface>
     */
    private function sortLatestFirst(array $timesheets): array
    {
        usort(
            $timesheets,
            static fn(TimesheetInterface $a, TimesheetInterface $b): int =>
                $b->getDateTimestamp() <=> $a->getDateTimestamp()
                ?: $b->time <=> $a->time
                ?: strcasecmp($a->activity->name, $b->activity->name)
        );

        return $timesheets;
    }
}
