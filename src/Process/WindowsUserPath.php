<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Process;

/**
 * Changes the PATH variable of the current Windows user.
 */
final class WindowsUserPath
{
    // Not "setx" or only [Environment]::SetEnvironmentVariable(): they cut off long values or replace the variables in
    // the existing entries, e.g. %USERPROFILE%. Removing a variable that does not exist announces the change, so that
    // new terminals know it. The script contains no double quotes, because it is passed as an argument.
    private const string SCRIPT = <<<'POWERSHELL'
        $ErrorActionPreference = 'Stop';
        $directory = $env:ZEBRA_INSTALL_DIRECTORY;
        $key = [Microsoft.Win32.Registry]::CurrentUser.CreateSubKey('Environment');
        $path = [string] $key.GetValue('Path', '', [Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames);
        $entries = @($path -split ';' | Where-Object { $_ -ne '' });
        $known = @($entries | ForEach-Object { [Environment]::ExpandEnvironmentVariables($_).TrimEnd('\') });
        if ($known -notcontains $directory) {
            $newPath = ($entries + $directory) -join ';';
            $key.SetValue('Path', $newPath, [Microsoft.Win32.RegistryValueKind]::ExpandString);
            [Environment]::SetEnvironmentVariable('ZEBRA_INSTALL_DIRECTORY', $null, 'User');
        }
        POWERSHELL;

    /**
     * Add a directory for all new terminals. Does nothing if it is already there.
     *
     * @return bool False if the PATH could not be changed, e.g. because the company does not allow such scripts
     */
    public static function add(string $directory): bool
    {
        // With the full path, because Windows would also start a powershell.exe in the current directory
        $powerShell = getenv('SystemRoot') . '\System32\WindowsPowerShell\v1.0\powershell.exe';
        $script = (string) preg_replace('/\s+/', ' ', self::SCRIPT);
        $process = @proc_open(
            [$powerShell, '-NoProfile', '-NonInteractive', '-Command', $script],
            [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']],
            $pipes,
            null,
            ['ZEBRA_INSTALL_DIRECTORY' => rtrim($directory, '\\')] + getenv()
        );

        return is_resource($process) && proc_close($process) === 0;
    }
}
