<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Timesheet;

use Tcrawf\Zebra\Uuid\UuidInterface;

/**
 * Interface for local timesheet repository.
 * Defines the contract for CRUD operations on local timesheets.
 */
interface LocalTimesheetRepositoryInterface extends TimesheetRepositoryReadInterface
{
    /**
     * Save a timesheet to storage.
     *
     * @param TimesheetInterface $timesheet
     * @return void
     */
    public function save(TimesheetInterface $timesheet): void;

    /**
     * Get an ID for a new timesheet that no stored timesheet uses.
     * Saving under an ID that exists already would overwrite the stored timesheet.
     *
     * @return UuidInterface
     */
    public function allocateUnusedUuid(): UuidInterface;

    /**
     * Update an existing timesheet.
     *
     * @param TimesheetInterface $timesheet
     * @return void
     */
    public function update(TimesheetInterface $timesheet): void;

    /**
     * Remove a timesheet by UUID.
     *
     * @param string $uuid
     * @return void
     */
    public function remove(string $uuid): void;
}
