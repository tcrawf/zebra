<?php

/**
 * Checks that a running standalone executable can replace itself, which depends on the operating system.
 *
 * Runs in CI, not in PHPUnit: the script is appended to the PHP runtime (micro.sfx) like the PHAR of a release.
 *
 * Usage: <this executable> <zebra.phar> <new standalone zebra>
 * Afterwards, this executable must be identical to the new one.
 */

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Tcrawf\Zebra\Update\Release;
use Tcrawf\Zebra\Update\SelfUpdater;
use Tcrawf\Zebra\Version;

[$self, $phar, $newExecutable] = [micro_get_self_filename(), realpath($argv[1]), realpath($argv[2])];
require 'phar://' . str_replace('\\', '/', $phar) . '/vendor/autoload.php';

$client = new Client(['handler' => HandlerStack::create(new MockHandler([
    new Response(200, [], Utils::streamFor(fopen($newExecutable, 'rb'))),
]))]);
$release = new Release(
    Version::getVersion(),
    'x',
    'https://github.com/tcrawf/zebra/releases/download/test/zebra',
    hash_file('sha256', $newExecutable)
);

(new SelfUpdater($client))->update($release, $self);

// phpmicro hides the runtime when a program reads its own file, so the caller has to compare the files
echo "The update is finished.\n";
