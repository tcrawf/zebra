<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Backup;

use Tcrawf\Zebra\Config\ConfigFileStorage;
use Tcrawf\Zebra\FileStorage\AbstractFileStorage;
use Tcrawf\Zebra\Frame\FrameFileStorage;
use Tcrawf\Zebra\Project\LocalProjectFileStorage;
use Tcrawf\Zebra\Task\TaskFileStorage;
use Tcrawf\Zebra\Timesheet\TimesheetFileStorage;

/**
 * The data files that are backed up. The value is the start of the backup file names.
 */
enum BackupType: string
{
    case Frames = 'frames';
    case Timesheets = 'timesheets';
    case LocalProjects = 'local-projects';
    case Tasks = 'tasks';
    case Config = 'config';
    case CurrentFrame = 'current-frame';

    public function label(): string
    {
        return match ($this) {
            self::LocalProjects => 'local projects',
            self::Config => 'configuration',
            self::CurrentFrame => 'current frame',
            default => $this->value,
        };
    }

    /**
     * The storage of the live data file.
     */
    public function storage(): AbstractFileStorage
    {
        return match ($this) {
            self::Frames => new FrameFileStorage('frames.json'),
            self::Timesheets => new TimesheetFileStorage('timesheets.json'),
            self::LocalProjects => new LocalProjectFileStorage('local-projects.json'),
            self::Tasks => new TaskFileStorage('tasks.json'),
            self::Config => new ConfigFileStorage(),
            self::CurrentFrame => new FrameFileStorage('current_frame.json'),
        };
    }

    /**
     * Decode the content of a data file and check its structure.
     *
     * @return array<array-key, mixed>
     * @throws BackupException If the content is damaged
     */
    public function decode(string $content): array
    {
        $data = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new BackupException(sprintf('Invalid JSON (%s)', $content === '' ? 'empty' : json_last_error_msg()));
        }

        // Zebra stores an empty object as an empty list
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new BackupException('Wrong structure, expected a JSON object');
        }

        // The configuration and the current frame are single objects, the other files contain one object per id
        if ($this !== self::Config && $this !== self::CurrentFrame) {
            foreach ($data as $id => $entry) {
                if (!is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                    throw new BackupException(sprintf('Wrong structure, the entry "%s" is not a JSON object', $id));
                }
            }
        }

        return $data;
    }
}
