<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

/**
 * Makes "zebra edit -1" work. Symfony Console reads -1 as an option unless it follows "--".
 */
final class NegativeIndexArgument
{
    private const array COMMANDS = [
        'edit',
        'remove',
        'restart',
        'timesheet:edit',
        'timesheet:delete',
        'timesheet:push',
        'timesheet:pull',
    ];

    /**
     * Move a negative index to the end of the arguments, after "--".
     *
     * @param list<string> $argv Including the script name
     * @return list<string>
     */
    public static function normalize(array $argv): array
    {
        $commandName = null;
        foreach (array_slice($argv, 1) as $token) {
            if (!str_starts_with($token, '-')) {
                $commandName = $token;
                break;
            }
        }

        if (!in_array($commandName, self::COMMANDS, true) || in_array('--', $argv, true)) {
            return $argv;
        }

        $isIndex = static fn(string $token): bool => preg_match('/^-\d+$/', $token) === 1;
        $indexes = array_filter($argv, $isIndex);
        if ($indexes === []) {
            return $argv;
        }

        return [...array_filter($argv, static fn(string $token): bool => !$isIndex($token)), '--', ...$indexes];
    }
}
