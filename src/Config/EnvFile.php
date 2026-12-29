<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Config;

use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use Tcrawf\Zebra\FileStorage\HomeDirectory;

/**
 * Reads and changes settings in a .env file. All other lines stay as they are.
 */
final readonly class EnvFile
{
    public function __construct(public string $path)
    {
    }

    /**
     * The file that the running zebra uses.
     *
     * @throws \RuntimeException If the home directory is unknown
     */
    public static function ofRunningZebra(): self
    {
        return \Phar::running(false) !== '' ? self::ofInstalledZebra() : new self(dirname(__DIR__, 2) . '/.env');
    }

    /**
     * The file that an installed PHAR or standalone executable uses.
     *
     * @throws \RuntimeException If the home directory is unknown
     */
    public static function ofInstalledZebra(): self
    {
        return new self(HomeDirectory::get() . '/.config/zebra/.env');
    }

    /**
     * @return string|null Null if the setting is missing or empty, or if the file cannot be read
     */
    public function get(string $name): ?string
    {
        $content = is_file($this->path) ? @file_get_contents($this->path) : false;
        try {
            $value = $content === false ? null : (Dotenv::parse($content)[$name] ?? null);
        } catch (InvalidFileException) {
            return null;
        }

        return $value === '' ? null : $value;
    }

    /**
     * @param array<string, string> $settings
     * @throws \RuntimeException If the settings cannot be saved. The file is unchanged then.
     */
    public function set(array $settings): void
    {
        $content = '';
        if (file_exists($this->path)) {
            $content = @file_get_contents($this->path);
            if ($content === false) {
                throw new \RuntimeException(sprintf('Could not read %s', $this->path));
            }
        }

        $content = $this->replaceSettings($content, $settings);
        try {
            $saved = Dotenv::parse($content);
        } catch (InvalidFileException $e) {
            throw new \RuntimeException(
                sprintf('%s contains an invalid line, correct it first: %s', $this->path, $e->getMessage()),
                0,
                $e
            );
        }
        foreach ($settings as $name => $value) {
            if (($saved[$name] ?? null) !== $value) {
                throw new \RuntimeException(sprintf('The value of %s cannot be saved in %s', $name, $this->path));
            }
        }

        $this->write($content);
    }

    /**
     * @param array<string, string> $settings
     */
    private function replaceSettings(string $content, array $settings): string
    {
        $lines = $content === '' ? [] : preg_split('/\r\n|\n|\r/', rtrim($content, "\r\n"));
        $result = [];
        foreach ($lines === false ? [] : $lines as $line) {
            $isSetting = preg_match('/^\s*(?:export\s+)?(\w+)\s*=/', $line, $matches) === 1;
            if (!$isSetting || !array_key_exists($matches[1], $settings)) {
                $result[] = $line;
                continue;
            }
            // Later lines with the same name are dropped
            $result[$matches[1]] ??= $this->formatSetting($matches[1], $settings[$matches[1]]);
        }
        foreach ($settings as $name => $value) {
            $result[$name] ??= $this->formatSetting($name, $value);
        }

        return implode("\n", $result) . "\n";
    }

    private function formatSetting(string $name, string $value): string
    {
        // Nothing is interpreted between single quotes, so a value cannot contain one
        if (preg_match('/[\x00-\x1F\x7F\']/', $value) === 1) {
            throw new \RuntimeException(sprintf('The value of %s contains characters that are not allowed.', $name));
        }

        return sprintf("%s='%s'", $name, $value);
    }

    private function write(string $content): void
    {
        // Change the file itself, not a symlink that points to it
        $path = is_link($this->path) ? (realpath($this->path) ?: $this->path) : $this->path;
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Could not create the directory %s', $directory));
        }

        // The file contains the API token, so it is never readable for others, not even while it is written
        $temporaryPath = $directory . '/.env-' . bin2hex(random_bytes(8));
        $previousMask = umask(0077);
        try {
            if (
                @file_put_contents($temporaryPath, $content) !== strlen($content)
                || !@chmod($temporaryPath, 0600)
                || !@rename($temporaryPath, $path)
            ) {
                throw new \RuntimeException(sprintf('Could not write %s', $path));
            }
        } finally {
            umask($previousMask);
            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }
        }
    }
}
