<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Config\EnvFile;
use Tcrawf\Zebra\Config\EnvironmentSource;
use Tcrawf\Zebra\FileStorage\HomeDirectoryTrait;
use Tcrawf\Zebra\Process\WindowsUserPath;
use Tcrawf\Zebra\Process\ZebraLauncher;
use Tcrawf\Zebra\Process\ZebraLauncherInterface;
use Tcrawf\Zebra\Update\Distribution;
use Tcrawf\Zebra\Update\FileReplacer;
use Tcrawf\Zebra\Version;

class InstallCommand extends Command
{
    use HomeDirectoryTrait;

    private readonly string $runningFile;

    /**
     * @param ZebraLauncherInterface $launcher
     * @param string|null $runningFile Path of the running PHAR or standalone executable ('' if it runs from source)
     */
    public function __construct(
        private readonly ZebraLauncherInterface $launcher = new ZebraLauncher(),
        ?string $runningFile = null
    ) {
        $this->runningFile = $runningFile ?? \Phar::running(false);
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('install')
            ->setDescription('Install zebra for the current user');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // A downloaded PHAR or standalone executable installs itself, the source has to be built first
        $isDownloaded = $this->runningFile !== '';
        $isStandalone = $isDownloaded && Distribution::detect()->isStandalone;

        try {
            if ($isDownloaded) {
                $sourcePath = $this->runningFile;
            } else {
                $io->info('Building zebra phar...');
                if (!$this->buildPhar($io)) {
                    $io->error('Could not build zebra phar. Make sure you have built it with: composer run build');
                    return Command::FAILURE;
                }

                $sourcePath = $this->getSourcePhar();
                if ($sourcePath === null) {
                    $io->error('Could not locate zebra phar.');
                    return Command::FAILURE;
                }
            }

            $installDir = $this->getInstallDirectory();
            $targetPath = $installDir . DIRECTORY_SEPARATOR . 'zebra'
                . ($isStandalone && PHP_OS_FAMILY === 'Windows' ? '.exe' : '');

            // Create install directory if it doesn't exist
            if (!is_dir($installDir)) {
                if (!mkdir($installDir, 0755, true) && !is_dir($installDir)) {
                    $io->error(sprintf('Failed to create install directory: %s', $installDir));
                    return Command::FAILURE;
                }
            }

            // Check if we can write to the directory
            if (!is_writable($installDir)) {
                $io->error(sprintf('Install directory is not writable: %s', $installDir));
                return Command::FAILURE;
            }

            if (file_exists($targetPath) && realpath($targetPath) === realpath($sourcePath)) {
                $io->info(sprintf('This zebra is already installed: %s', $targetPath));
            } else {
                if (file_exists($targetPath) && !$this->confirmReplacement($targetPath, $io)) {
                    $io->writeln('Nothing was changed.');
                    return Command::FAILURE;
                }

                $this->installFile($sourcePath, $targetPath, $isStandalone);
                $io->success(sprintf('Zebra installed successfully to: %s', $targetPath));
                if ($isDownloaded) {
                    $io->writeln('You can delete the downloaded file: ' . PlainText::format($sourcePath));
                }
            }

            $nextTerminalHint = null;
            if ($this->isInPath($installDir)) {
                $io->info('Install directory is already in your PATH.');
            } elseif (
                $io->confirm(sprintf('Add %s to your PATH, so that you can use zebra from anywhere?', $installDir))
                && $this->addToPath($installDir)
            ) {
                $io->success('The install directory has been added to your PATH.');
                $nextTerminalHint = 'Open a new terminal to use zebra, this one does not know the new PATH yet.';
            } else {
                $this->showPathInstructions($installDir, $io);
            }

            // Set up bash autocompletion on Unix systems
            if (PHP_OS_FAMILY !== 'Windows') {
                $this->setupAutocompletion($targetPath, $targetPath, $installDir, $io, $isDownloaded);
            }

            $this->offerSetup($targetPath, $io);

            // As last message, otherwise the setup moves it out of sight
            if ($nextTerminalHint !== null) {
                $io->note($nextTerminalHint);
            }

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error(sprintf('Installation failed: %s', PlainText::removeControlSequences($e->getMessage())));
            return Command::FAILURE;
        }
    }

    private function addToPath(string $installDir): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return WindowsUserPath::add(str_replace('/', '\\', $installDir));
        }

        $shellConfigPath = $this->getShellConfigFilePath();
        $line = $this->getPathLine($installDir);
        // It is already there if zebra was installed before in the same terminal
        if (is_file($shellConfigPath) && str_contains((string) file_get_contents($shellConfigPath), $line)) {
            return true;
        }

        return @file_put_contents($shellConfigPath, "\n# Zebra CLI\n{$line}\n", FILE_APPEND) !== false;
    }

    private function getPathLine(string $installDir): string
    {
        return sprintf('export PATH="$PATH:%s"', $installDir);
    }

    private function showPathInstructions(string $installDir, SymfonyStyle $io): void
    {
        $io->warning(sprintf('The install directory "%s" is not in your PATH.', $installDir));
        $io->writeln('To use zebra from anywhere, add it to your PATH:');
        $io->writeln('');
        if (PHP_OS_FAMILY === 'Windows') {
            $io->writeln('  Search for "environment variables" in the start menu.');
            $io->writeln('  Open "Edit environment variables for your account" and add the directory to "Path".');
            $io->writeln('  Then open a new terminal.');
        } else {
            $io->writeln(sprintf('  Add this line to %s:', $this->getShellConfigFile()));
            $io->writeln('    ' . $this->getPathLine($installDir));
        }
        $io->writeln('');
    }

    private function confirmReplacement(string $targetPath, SymfonyStyle $io): bool
    {
        $installedVersion = $this->launcher->getVersion($targetPath);
        if ($installedVersion === null) {
            $io->info('An existing installation of zebra will be overwritten.');
            return true;
        }

        $installedVersion = PlainText::removeControlSequences($installedVersion);
        if (version_compare($installedVersion, Version::getVersion(), '>')) {
            return $io->confirm(
                sprintf(
                    'The installed zebra %s is newer than this one (%s). Replace it anyway?',
                    $installedVersion,
                    Version::getVersion()
                ),
                false
            );
        }

        $io->info(sprintf('The installed zebra %s will be replaced.', $installedVersion));

        return true;
    }

    /**
     * Copy zebra and start the copy once before it replaces an installed version.
     *
     * @throws \RuntimeException If the installation fails. An installed version stays in place.
     */
    private function installFile(string $sourcePath, string $targetPath, bool $isStandalone): void
    {
        $newPath = dirname($targetPath) . DIRECTORY_SEPARATOR . '.zebra-install-' . bin2hex(random_bytes(8))
            . ($isStandalone && PHP_OS_FAMILY === 'Windows' ? '.exe' : '');

        try {
            $source = $isStandalone ? $this->openRunningExecutable() : @fopen($sourcePath, 'rb');
            $target = @fopen($newPath, 'xb');
            if ($source === false || $target === false) {
                throw new \RuntimeException(sprintf('Failed to copy zebra to: %s', $targetPath));
            }
            $isCopied = stream_copy_to_stream($source, $target) !== false;
            $isCopied = fclose($target) && $isCopied;
            fclose($source);

            if (!$isCopied || !chmod($newPath, 0755)) {
                throw new \RuntimeException(sprintf('Failed to copy zebra to: %s', $targetPath));
            }
            if ($this->launcher->getVersion($newPath) !== Version::getVersion()) {
                throw new \RuntimeException('The copy of zebra does not run, it was discarded.');
            }

            FileReplacer::replace($targetPath, $newPath, $isStandalone);
        } finally {
            if (is_file($newPath)) {
                unlink($newPath);
            }
        }
    }

    /**
     * With the normal file functions, a standalone executable only sees the PHAR in its own file, not the PHP runtime.
     *
     * @return resource|false
     * @phpstan-ignore return.unusedType (the function exists only in the PHP runtime of the executables)
     */
    private function openRunningExecutable()
    {
        $openSelf = 'micro_open_self';

        // @phpstan-ignore function.impossibleType
        return is_callable($openSelf) ? $openSelf() : false;
    }

    private function offerSetup(string $targetPath, SymfonyStyle $io): void
    {
        $envFile = EnvFile::ofInstalledZebra();
        foreach (['ZEBRA_BASE_URI', 'ZEBRA_TOKEN'] as $name) {
            if (!EnvironmentSource::isExternal($name) && $envFile->get($name) === null) {
                if (
                    $this->hasTerminal() && $io->confirm('Set up the connection to Zebra now?')
                ) {
                    // In the installed zebra, because the source uses another .env file
                    $this->launcher->run($targetPath, ['setup']);
                } else {
                    $io->writeln('Next step, set up the connection to Zebra: <info>zebra setup</info>');
                }
                return;
            }
        }
    }

    private function hasTerminal(): bool
    {
        return defined('STDIN') && is_resource(STDIN) && stream_isatty(STDIN);
    }

    /**
     * Get the source phar file path.
     *
     * @return string|null
     */
    private function getSourcePhar(): ?string
    {
        // Try to find build/zebra relative to project root
        // Start from vendor/autoload.php location and go up
        $autoloadPath = $this->findAutoloadPath();
        if ($autoloadPath === null) {
            return null;
        }

        // Go up from vendor/autoload.php to project root
        $projectRoot = dirname($autoloadPath, 2);
        $buildPath = $projectRoot . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'zebra';

        if (file_exists($buildPath)) {
            return $buildPath;
        }

        return null;
    }

    /**
     * Find the composer executable.
     *
     * @return string|null
     */
    private function findComposer(): ?string
    {
        // Check common locations
        $possiblePaths = [
            'composer', // In PATH
            '/usr/local/bin/composer',
            '/usr/bin/composer',
            getcwd() . DIRECTORY_SEPARATOR . 'composer.phar',
        ];

        foreach ($possiblePaths as $path) {
            if ($path === 'composer') {
                // Check if composer is in PATH
                $whichOutput = [];
                $whichReturnCode = 0;
                exec('which composer 2>/dev/null', $whichOutput, $whichReturnCode);
                if ($whichReturnCode === 0 && !empty($whichOutput)) {
                    $foundPath = trim($whichOutput[0]);
                    if ($foundPath !== '' && file_exists($foundPath)) {
                        return $foundPath;
                    }
                }
            } else {
                if (file_exists($path) && is_executable($path)) {
                    return $path;
                }
            }
        }

        return null;
    }

    /**
     * Build the zebra phar file.
     *
     * @param SymfonyStyle $io
     * @return bool True if build was successful, false otherwise
     */
    private function buildPhar(SymfonyStyle $io): bool
    {
        // Find project root
        $autoloadPath = $this->findAutoloadPath();
        if ($autoloadPath === null) {
            return false;
        }

        $projectRoot = dirname($autoloadPath, 2);
        $composerJson = $projectRoot . DIRECTORY_SEPARATOR . 'composer.json';

        if (!file_exists($composerJson)) {
            return false;
        }

        // Try to run composer run build
        $originalDir = getcwd();
        if ($originalDir === false) {
            return false;
        }

        try {
            if (!chdir($projectRoot)) {
                return false;
            }

            // Ensure build directory exists
            $buildDir = $projectRoot . DIRECTORY_SEPARATOR . 'build';
            if (!is_dir($buildDir)) {
                if (!mkdir($buildDir, 0755, true) && !is_dir($buildDir)) {
                    $io->error('Could not create build directory.');
                    return false;
                }
            }

            // Find composer executable
            $composerPath = $this->findComposer();
            if ($composerPath === null) {
                $io->error('Could not find composer executable.');
                return false;
            }

            $io->writeln('Running: composer run build');
            $command = escapeshellarg($composerPath) . ' run build 2>&1';
            $output = [];
            $returnCode = 0;
            exec($command, $output, $returnCode);

            // Show output to user
            foreach ($output as $line) {
                $io->writeln(PlainText::format($line));
            }

            if ($returnCode !== 0) {
                $io->error('Build failed. Please check the output above.');
                return false;
            }

            // Verify the phar was created
            $buildPath = $projectRoot . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'zebra';
            if (!file_exists($buildPath)) {
                $io->error('Build completed but phar file was not found.');
                return false;
            }

            $io->success('Build completed successfully.');
            return true;
        } finally {
            chdir($originalDir);
        }
    }

    /**
     * Find the vendor/autoload.php path.
     *
     * @return string|null
     */
    private function findAutoloadPath(): ?string
    {
        // Try common locations
        $possiblePaths = [
            __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '..'
                . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php',
            dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php',
        ];

        foreach ($possiblePaths as $path) {
            if (file_exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Get the install directory for the current platform.
     *
     * @return string
     * @throws \RuntimeException If unable to determine home directory
     */
    private function getInstallDirectory(): string
    {
        $homeDir = $this->getHomeDirectory();

        if (PHP_OS_FAMILY === 'Windows') {
            return $homeDir . DIRECTORY_SEPARATOR . 'bin';
        }

        // Unix (Linux/macOS)
        return $homeDir . DIRECTORY_SEPARATOR . '.local' . DIRECTORY_SEPARATOR . 'bin';
    }


    /**
     * Check if the given directory is in PATH.
     *
     * @param string $directory
     * @return bool
     */
    private function isInPath(string $directory): bool
    {
        $path = getenv('PATH');
        if ($path === false) {
            return false;
        }

        // Normalize directory path for comparison
        $normalizedDir = realpath($directory);
        if ($normalizedDir === false) {
            $normalizedDir = $directory;
        }

        // Split PATH by platform-specific separator
        $separator = PHP_OS_FAMILY === 'Windows' ? ';' : ':';
        $pathDirs = explode($separator, $path);

        foreach ($pathDirs as $pathDir) {
            $normalizedPathDir = realpath($pathDir);
            if ($normalizedPathDir === false) {
                $normalizedPathDir = $pathDir;
            }

            // Compare normalized paths
            if ($normalizedDir === $normalizedPathDir) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the shell config file path for Unix systems.
     *
     * @return string
     */
    private function getShellConfigFile(): string
    {
        $shell = getenv('SHELL');
        if ($shell === false) {
            return '~/.bashrc';
        }

        return str_contains($shell, 'zsh') ? '~/.zshrc' : '~/.bashrc';
    }

    /**
     * Get the absolute path to the shell config file.
     *
     * @return string
     */
    private function getShellConfigFilePath(): string
    {
        return $this->getHomeDirectory() . DIRECTORY_SEPARATOR . basename($this->getShellConfigFile());
    }

    /**
     * Set up bash/zsh autocompletion for zebra.
     *
     * @param string $sourceZebra Path to the source zebra executable (used to generate completion)
     * @param string $installedZebra Path to the installed zebra executable (for display in messages)
     * @param string $installDir Directory where zebra is installed
     * @param SymfonyStyle $io
     * @param bool $askFirst Whether to ask before the shell configuration is changed
     * @return void
     */
    private function setupAutocompletion(
        string $sourceZebra,
        string $installedZebra,
        string $installDir,
        SymfonyStyle $io,
        bool $askFirst = false
    ): void {
        $homeDir = $this->getHomeDirectory();
        $completionScriptPath = $installDir . DIRECTORY_SEPARATOR . 'zebra_completion.sh';
        $shellConfigPath = $this->getShellConfigFilePath();
        $shell = str_ends_with($shellConfigPath, '.zshrc') ? 'zsh' : 'bash';
        $shellName = ucfirst($shell);

        // Generate completion script by executing the source zebra command
        try {
            // Use the source zebra (phar or bin/zebra) to generate the completion script
            $command = escapeshellarg($sourceZebra) . ' completion ' . $shell;

            // Use proc_open with timeout to avoid hanging
            $descriptorspec = [
                0 => ['pipe', 'r'], // stdin
                1 => ['pipe', 'w'], // stdout
                2 => ['pipe', 'w'], // stderr
            ];

            $process = @proc_open($command, $descriptorspec, $pipes);
            if (!is_resource($process)) {
                $io->warning('Could not execute command to generate completion script. Skipping autocompletion setup.');
                return;
            }

            // Close stdin immediately (command shouldn't need input)
            fclose($pipes[0]);

            // Set streams to non-blocking mode for timeout handling
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            // Read output with timeout
            $completionScript = '';
            $stderr = '';
            $timeout = 5; // seconds
            $startTime = time();

            // Read from pipes until process completes or timeout
            while (true) {
                // Check for timeout
                if (time() - $startTime > $timeout) {
                    proc_terminate($process);
                    proc_close($process);
                    $io->warning('Timeout generating completion script. Skipping autocompletion setup.');
                    return;
                }

                // Read available data (non-blocking)
                $read = stream_get_contents($pipes[1]);
                if ($read !== false && $read !== '') {
                    $completionScript .= $read;
                }

                $read = stream_get_contents($pipes[2]);
                if ($read !== false && $read !== '') {
                    $stderr .= $read;
                }

                // Check if process is still running
                $status = proc_get_status($process);
                if (!$status['running']) {
                    // Process finished, read any remaining output
                    $remaining = stream_get_contents($pipes[1]);
                    if ($remaining !== false) {
                        $completionScript .= $remaining;
                    }
                    $remaining = stream_get_contents($pipes[2]);
                    if ($remaining !== false) {
                        $stderr .= $remaining;
                    }
                    break;
                }

                // Small delay to avoid busy waiting
                usleep(100000); // 0.1 seconds
            }

            // Close pipes
            fclose($pipes[1]);
            fclose($pipes[2]);

            // Get exit code
            $exitCode = proc_close($process);

            if ($exitCode !== 0 || trim($completionScript) === '') {
                $io->warning('Could not generate completion script. Skipping autocompletion setup.');
                if (!empty($stderr)) {
                    $io->writeln('Error: ' . PlainText::format(trim($stderr)));
                }
                return;
            }

            // Write completion script to file
            if (file_put_contents($completionScriptPath, $completionScript) === false) {
                $io->warning('Could not write completion script. Skipping autocompletion setup.');
                return;
            }

            // Make completion script readable
            chmod($completionScriptPath, 0644);

            // Create display path for shell config (use ~ format)
            $completionScriptDisplay = str_replace($homeDir, '~', $completionScriptPath);

            // Check if already sourced in shell config
            if (
                $this->isCompletionSourced(
                    $shellConfigPath,
                    $completionScriptPath,
                    $completionScriptDisplay
                )
            ) {
                $io->info(sprintf('%s autocompletion is already set up.', $shellName));
                return;
            }

            $shellConfigDisplay = str_replace($homeDir, '~', $shellConfigPath);
            if ($askFirst && !$io->confirm(sprintf('Add autocompletion to %s?', $shellConfigDisplay))) {
                $io->writeln(sprintf('You can add this line yourself: source %s', $completionScriptDisplay));
                return;
            }

            // Append source line to shell config. Zsh only knows completions after compinit.
            $prepare = $shell === 'zsh' ? "(( \$+functions[compdef] )) || { autoload -Uz compinit && compinit }\n" : '';
            $sourceLine = "\n# Zebra CLI autocompletion\n{$prepare}source {$completionScriptDisplay}\n";
            if (file_put_contents($shellConfigPath, $sourceLine, FILE_APPEND) === false) {
                $io->warning('Could not update shell config file. You can manually add this line:');
                $io->writeln(sprintf('    source %s', $completionScriptDisplay));
                return;
            }

            $io->success(sprintf('%s autocompletion has been set up in %s', $shellName, $shellConfigDisplay));
            $io->writeln('Reload your shell configuration with: source ' . $shellConfigDisplay);
        } catch (\Exception $e) {
            $io->warning(
                sprintf('Could not set up autocompletion: %s', PlainText::removeControlSequences($e->getMessage()))
            );
            $io->writeln('You can manually set it up by running:');
            $completionScriptDisplay = str_replace($homeDir, '~', $completionScriptPath);
            $io->writeln(sprintf('    %s completion %s > %s', $installedZebra, $shell, $completionScriptDisplay));
            $io->writeln(sprintf('    echo "source %s" >> %s', $completionScriptDisplay, $shellConfigPath));
        }
    }

    /**
     * Check if the completion script is already sourced in the shell config file.
     *
     * @param string $shellConfigPath Path to shell config file
     * @param string $completionScriptPath Absolute path to completion script
     * @param string $completionScriptDisplay Display path (with ~) to completion script
     * @return bool
     */
    private function isCompletionSourced(
        string $shellConfigPath,
        string $completionScriptPath,
        string $completionScriptDisplay
    ): bool {
        if (!file_exists($shellConfigPath)) {
            return false;
        }

        $content = file_get_contents($shellConfigPath);
        if ($content === false) {
            return false;
        }

        // Escape special regex characters in paths
        $escapedDisplayPath = preg_quote($completionScriptDisplay, '/');
        $escapedAbsolutePath = preg_quote($completionScriptPath, '/');

        // Check for various forms of the source line
        $patterns = [
            // Check for display path (~/.local/bin/zebra_completion.sh)
            '/source\s+' . $escapedDisplayPath . '/',
            // Check for absolute path
            '/source\s+' . $escapedAbsolutePath . '/',
            // Check for any zebra_completion.sh reference
            '/source\s+.*zebra_completion\.sh/',
            // Check for . (dot) sourcing
            '/\.\s+' . $escapedDisplayPath . '/',
            '/\.\s+' . $escapedAbsolutePath . '/',
            '/\.\s+.*zebra_completion\.sh/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $content)) {
                return true;
            }
        }

        return false;
    }
}
