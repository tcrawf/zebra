#!/usr/bin/env php
<?php

// Start of the PHAR, configured in box.json. Syntax for old PHP versions, so that the check of the PHP version runs.

// The runtime of the standalone executable only finds the PHAR in its own file if it was started with the exact path
// on the disk. On Windows, ZEBRA.EXE, c:\zebra.exe and C:\USERS~1\zebra.exe start it too: start it again correctly.
if (PHP_SAPI === 'micro' && DIRECTORY_SEPARATOR === '\\') {
    $isRestarted = getenv('ZEBRA_RESTARTED') !== false;
    putenv('ZEBRA_RESTARTED');
    if (!$isRestarted && strtr(micro_get_self_filename(), '\\', '/') !== strtr(__FILE__, '\\', '/')) {
        putenv('ZEBRA_RESTARTED=1');
        $process = proc_open(
            array_merge(array(__FILE__), array_slice($argv, 1)),
            array(STDIN, STDOUT, STDERR),
            $pipes
        );
        exit(is_resource($process) ? proc_close($process) : 1);
    }
    unset($isRestarted);
}

Phar::mapPhar('zebra');

require 'phar://zebra/.box/bin/check-requirements.php';

$_SERVER['SCRIPT_FILENAME'] = 'phar://zebra/bin/zebra';
require 'phar://zebra/bin/zebra';

__HALT_COMPILER(); ?>
