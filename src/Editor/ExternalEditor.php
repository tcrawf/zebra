<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Editor;

/**
 * Lets the user edit text in an external editor.
 */
class ExternalEditor
{
    /**
     * Open the content in the editor and return it as it was saved.
     *
     * @param string $content
     * @param string|null $editor Editor command, or null to use $VISUAL, $EDITOR or a common editor
     * @return string
     * @throws EditorException If the editor cannot be started or reports a failure
     */
    public function edit(string $content, ?string $editor = null): string
    {
        $isTerminal = defined('STDIN') && is_resource(STDIN) && stream_isatty(STDIN);
        $command = $this->getConfiguredCommand($editor);
        if ($command === null) {
            if (!$isTerminal) {
                throw new EditorException(
                    'An editor can only be opened in an interactive terminal. Set $EDITOR to use one without terminal.'
                );
            }
            $command = [$this->findDefaultEditor()];
        }

        $file = $this->createTemporaryFile($content);
        try {
            // An array is not interpreted by a shell. Without terminal, the editor must not wait for input.
            $process = @proc_open(
                [...$command, $file],
                [
                    $isTerminal ? STDIN : ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
                    defined('STDOUT') ? STDOUT : ['file', 'php://stdout', 'w'],
                    defined('STDERR') ? STDERR : ['file', 'php://stderr', 'w'],
                ],
                $pipes
            );
            if (!is_resource($process)) {
                throw new EditorException(sprintf('The editor "%s" could not be started.', $command[0]));
            }

            $exitCode = proc_close($process);
            if ($exitCode !== 0) {
                throw new EditorException(sprintf(
                    'The editor "%s" failed (exit code %d). Nothing was changed.',
                    $command[0],
                    $exitCode
                ));
            }

            $editedContent = @file_get_contents($file);
            if ($editedContent === false) {
                throw new EditorException('The edited file could not be read. Nothing was changed.');
            }

            return $editedContent;
        } finally {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    /**
     * Split an editor setting such as 'code --wait' into command and arguments.
     *
     * @param string $editor
     * @return non-empty-list<string>
     * @throws EditorException If the setting is not usable
     */
    public function parseCommand(string $editor): array
    {
        // Backslashes escape a character, except on Windows, where they separate directories
        $escaped = PHP_OS_FAMILY === 'Windows' ? '(?!)' : '\\\\(.)';
        preg_match_all('/(?:"[^"]*"|\'[^\']*\'|' . $escaped . '|[^\s"\'])+/', $editor, $matches);
        $command = array_map(
            static fn(string $part): string => (string) preg_replace_callback(
                '/"([^"]*)"|\'([^\']*)\'|' . $escaped . '/',
                static fn(array $match): string => end($match),
                $part
            ),
            $matches[0]
        );

        if (($command[0] ?? '') === '' || str_contains($editor, "\0")) {
            throw new EditorException(sprintf('The editor setting "%s" is not valid.', $editor));
        }

        $isPath = str_contains($command[0], '/') || str_contains($command[0], '\\');
        if ($isPath && preg_match('#^(/|[A-Za-z]:|\\\\\\\\)#', $command[0]) !== 1) {
            throw new EditorException(sprintf('The path of the editor "%s" must be absolute.', $command[0]));
        }

        return $command;
    }

    /**
     * @return non-empty-list<string>|null Null if no editor is configured
     */
    private function getConfiguredCommand(?string $editor): ?array
    {
        foreach ([$editor, getenv('VISUAL'), getenv('EDITOR')] as $setting) {
            if (is_string($setting) && trim($setting) !== '') {
                return $this->parseCommand($setting);
            }
        }

        return null;
    }

    private function findDefaultEditor(): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return 'notepad';
        }

        foreach (['vim', 'nano'] as $editor) {
            foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
                if ($directory !== '' && is_executable($directory . '/' . $editor)) {
                    return $editor;
                }
            }
        }

        return 'vi';
    }

    /**
     * Create a file that only the user can read. The .json extension enables syntax highlighting.
     */
    private function createTemporaryFile(string $content): string
    {
        $path = sprintf('%s/zebra_edit_%s.json', sys_get_temp_dir(), bin2hex(random_bytes(12)));
        $previousMask = umask(0077);
        try {
            // Mode x fails if the file exists already
            $handle = @fopen($path, 'x');
        } finally {
            umask($previousMask);
        }

        if ($handle === false) {
            throw new EditorException(sprintf('The temporary file %s could not be created.', $path));
        }

        $written = fwrite($handle, $content);
        fclose($handle);
        if ($written !== strlen($content)) {
            unlink($path);
            throw new EditorException(sprintf('The temporary file %s could not be written.', $path));
        }

        return $path;
    }
}
