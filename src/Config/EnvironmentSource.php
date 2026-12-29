<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Config;

/**
 * Knows which settings came from the environment of the user, and which ones from the .env file.
 */
final class EnvironmentSource
{
    /** Settings that zebra accepts from the .env file */
    public const array SETTINGS = ['ZEBRA_TOKEN', 'ZEBRA_BASE_URI', 'ZEBRA_SILENT_XDEBUG_WARNING', 'TZ'];

    /** @var list<string> */
    private static array $external = [];

    /**
     * Must be called before the .env file is loaded.
     */
    public static function remember(): void
    {
        self::$external = array_values(array_filter(
            self::SETTINGS,
            static fn(string $name): bool => getenv($name) !== false
        ));
    }

    /**
     * Whether the user has set the variable outside of the .env file. It then overrides the file.
     */
    public static function isExternal(string $name): bool
    {
        return in_array($name, self::$external, true);
    }

    /**
     * The environment for another zebra process, which reads its .env file itself.
     *
     * @return array<string, string>
     */
    public static function getForNewProcess(): array
    {
        return array_diff_key(getenv(), array_flip(array_diff(self::SETTINGS, self::$external)));
    }
}
