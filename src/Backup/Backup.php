<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Backup;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;

/**
 * A file in the backups directory.
 */
final readonly class Backup
{
    private const string TIMESTAMP_FORMAT = 'Y-m-d_H-i-s';

    /**
     * @param CarbonInterface|null $createdAt Null if the name does not follow the pattern of zebra's own backups
     */
    private function __construct(
        public string $path,
        public string $name,
        public BackupType $type,
        public CarbonInterface|null $createdAt
    ) {
    }

    public static function nameFor(BackupType $type, CarbonInterface $createdAt): string
    {
        return sprintf('%s-%s-UTC.json', $type->value, $createdAt->copy()->utc()->format(self::TIMESTAMP_FORMAT));
    }

    /**
     * @return self|null Null if the name is not the name of a backup file
     */
    public static function fromPath(string $path): ?self
    {
        $name = basename($path);
        foreach (BackupType::cases() as $type) {
            if (!str_starts_with($name, $type->value . '-') || !str_ends_with($name, '.json')) {
                continue;
            }

            $createdAt = null;
            $rest = substr($name, strlen($type->value) + 1);
            if (preg_match('/^\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}(?=-UTC\.json$)/', $rest, $match)) {
                try {
                    $createdAt = Carbon::createFromFormat(self::TIMESTAMP_FORMAT, $match[0], 'UTC');
                } catch (InvalidFormatException) {
                    $createdAt = null;
                }
                // Reject dates that do not exist, PHP would move them to the next month
                if ($createdAt !== null && self::nameFor($type, $createdAt) !== $name) {
                    $createdAt = null;
                }
            }

            return new self($path, $name, $type, $createdAt);
        }

        return null;
    }

    public function describe(): string
    {
        return $this->createdAt === null
            ? $this->name
            : sprintf('%s (%s UTC)', $this->name, $this->createdAt->format('Y-m-d H:i:s'));
    }
}
