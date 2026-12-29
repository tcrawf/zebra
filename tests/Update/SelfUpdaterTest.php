<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Update;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Update\Distribution;
use Tcrawf\Zebra\Update\Release;
use Tcrawf\Zebra\Update\SelfUpdater;

class SelfUpdaterTest extends TestCase
{
    private const string DOWNLOAD_URL = 'https://github.com/tcrawf/zebra/releases/download/v9.9.9/zebra.phar';
    private const string NEW_PHAR = '<?php echo "zebra 9.9.9\n";';

    private string $directory;
    private string $pharPath;

    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/zebra-self-update-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->pharPath = $this->directory . '/zebra';
        file_put_contents($this->pharPath, 'old');
        chmod($this->pharPath, 0750);
    }

    protected function tearDown(): void
    {
        chmod($this->directory, 0755);
        foreach (array_diff(scandir($this->directory), ['.', '..']) as $file) {
            unlink($this->directory . '/' . $file);
        }
        rmdir($this->directory);
    }

    public function testLatestReleaseIsRead(): void
    {
        $hash = str_repeat('a', 64);
        $release = $this->updater($this->releaseResponse([
            ['name' => 'other.txt', 'browser_download_url' => 'https://example.com/other.txt'],
            ['name' => 'zebra.phar', 'browser_download_url' => self::DOWNLOAD_URL, 'digest' => 'sha256:' . $hash],
        ]))->getLatestRelease();

        $this->assertSame('9.9.9', $release->version);
        $this->assertSame('https://github.com/tcrawf/zebra/releases/tag/v9.9.9', $release->url);
        $this->assertSame(self::DOWNLOAD_URL, $release->downloadUrl);
        $this->assertSame($hash, $release->sha256);
    }

    public function testReleaseWithoutPhar(): void
    {
        $release = $this->updater($this->releaseResponse([]))->getLatestRelease();

        $this->assertNull($release->downloadUrl);
        $this->assertNull($release->sha256);
    }

    public function testZebraTokenIsNotSentToGitHub(): void
    {
        $originalToken = getenv('ZEBRA_TOKEN');
        putenv('ZEBRA_TOKEN=secret-token');
        try {
            $this->updater($this->releaseResponse([]))->getLatestRelease();
        } finally {
            putenv($originalToken === false ? 'ZEBRA_TOKEN' : 'ZEBRA_TOKEN=' . $originalToken);
        }

        $request = $this->history[0]['request'];
        $this->assertSame('api.github.com', $request->getUri()->getHost());
        $this->assertFalse($request->hasHeader('Authorization'));
        $this->assertStringNotContainsString('secret-token', (string) json_encode($request->getHeaders()));
        $this->assertSame(['https'], $this->history[0]['options']['allow_redirects']['protocols']);
    }

    #[DataProvider('failingLookups')]
    public function testLookupFailure(Response|ConnectException $answer, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        $this->updater($answer)->getLatestRelease();
    }

    /**
     * @return iterable<string, array{Response|ConnectException, string}>
     */
    public static function failingLookups(): iterable
    {
        yield 'offline' => [new ConnectException('No network', new Request('GET', 'https://x')), 'No network'];
        yield 'rate limit' => [new Response(403), 'try again later'];
        yield 'no release' => [new Response(404), 'not found on GitHub'];
        yield 'server error' => [new Response(500), 'HTTP 500'];
        yield 'not JSON' => [new Response(200, [], '<html>'), 'unexpected answer'];
        yield 'no tag' => [new Response(200, [], '{}'), 'unexpected answer'];
        yield 'odd tag' => [new Response(200, [], '{"tag_name":"v1.0.0/../x"}'), 'unexpected answer'];
    }

    public function testUpdateReplacesThePhar(): void
    {
        $this->updater(new Response(200, [], self::NEW_PHAR))->update($this->release(), $this->pharPath);

        $this->assertSame(self::NEW_PHAR, file_get_contents($this->pharPath));
        $this->assertSame(0750, fileperms($this->pharPath) & 0777);
        $this->assertOnlyPharInDirectory();
    }

    public function testUpdateKeepsSymlink(): void
    {
        $link = $this->directory . '/link';
        symlink($this->pharPath, $link);

        $this->updater(new Response(200, [], self::NEW_PHAR))->update($this->release(), $link);

        $this->assertTrue(is_link($link));
        $this->assertSame(self::NEW_PHAR, file_get_contents($this->pharPath));
    }

    #[DataProvider('failingUpdates')]
    public function testFailedUpdateKeepsTheOldPhar(
        Release $release,
        Response|ConnectException|null $answer,
        string $message
    ): void {
        try {
            $this->updater(...array_filter([$answer]))->update($release, $this->pharPath);
            $this->fail('Expected the update to fail');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }

        $this->assertSame('old', file_get_contents($this->pharPath));
        $this->assertOnlyPharInDirectory();
    }

    /**
     * @return iterable<string, array{Release, Response|ConnectException|null, string}>
     */
    public static function failingUpdates(): iterable
    {
        $hash = hash('sha256', self::NEW_PHAR);
        yield 'no PHAR' => [new Release('9.9.9', 'x'), null, 'has no zebra.phar'];
        yield 'no checksum' => [new Release('9.9.9', 'x', self::DOWNLOAD_URL), null, 'has no checksum'];
        yield 'foreign URL' => [
            new Release('9.9.9', 'x', 'https://example.com/zebra.phar', $hash),
            null,
            'does not belong',
        ];
        yield 'http URL' => [
            new Release('9.9.9', 'x', str_replace('https:', 'http:', self::DOWNLOAD_URL), $hash),
            null,
            'does not belong',
        ];
        yield 'connection lost' => [
            new Release('9.9.9', 'x', self::DOWNLOAD_URL, $hash),
            new ConnectException('Connection lost', new Request('GET', 'https://x')),
            'Connection lost',
        ];
        yield 'download missing' => [
            new Release('9.9.9', 'x', self::DOWNLOAD_URL, $hash),
            new Response(404, [], 'Not Found'),
            'HTTP 404',
        ];
        yield 'wrong checksum' => [
            new Release('9.9.9', 'x', self::DOWNLOAD_URL, $hash),
            new Response(200, [], self::NEW_PHAR . ' '),
            'checksum',
        ];

        $crashing = '<?php echo "zebra 9.9.9\n"; exit(1);';
        yield 'does not run' => [
            new Release('9.9.9', 'x', self::DOWNLOAD_URL, hash('sha256', $crashing)),
            new Response(200, [], $crashing),
            'does not run',
        ];

        $otherVersion = '<?php echo "zebra 9.9.8\n";';
        yield 'other version' => [
            new Release('9.9.9', 'x', self::DOWNLOAD_URL, hash('sha256', $otherVersion)),
            new Response(200, [], $otherVersion),
            'does not run',
        ];
    }

    public function testDirectoryNotWritable(): void
    {
        chmod($this->directory, 0555);
        if (is_writable($this->directory)) {
            $this->markTestSkipped('Running as a user that can write everywhere.');
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not writable');
        $this->updater()->update($this->release(), $this->pharPath);
    }

    public function testStandaloneExecutableIsLookedUpByPlatform(): void
    {
        $url = str_replace('zebra.phar', 'zebra-linux-x86_64', self::DOWNLOAD_URL);
        $release = $this->standaloneUpdater($this->releaseResponse([
            ['name' => 'zebra.phar', 'browser_download_url' => self::DOWNLOAD_URL],
            ['name' => 'zebra-linux-x86_64', 'browser_download_url' => $url],
        ]))->getLatestRelease();

        $this->assertSame($url, $release->downloadUrl);
    }

    public function testStandaloneExecutableIsStartedWithoutPhp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Needs a shell script as executable.');
        }
        $executable = "#!/bin/sh\necho 'zebra 9.9.9'\n";
        $release = new Release('9.9.9', 'x', self::DOWNLOAD_URL, hash('sha256', $executable));

        $this->standaloneUpdater(new Response(200, [], $executable))->update($release, $this->pharPath);

        $this->assertSame($executable, file_get_contents($this->pharPath));
        $this->assertSame(0750, fileperms($this->pharPath) & 0777);
        $this->assertOnlyPharInDirectory();
    }

    public function testStandaloneExecutableIsNotReplacedByPhar(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('has no zebra-linux-x86_64');
        $this->standaloneUpdater()->update(new Release('9.9.9', 'x'), $this->pharPath);
    }

    private function release(): Release
    {
        return new Release('9.9.9', 'x', self::DOWNLOAD_URL, hash('sha256', self::NEW_PHAR));
    }

    /**
     * @param array<int, array<string, string>> $assets
     */
    private function releaseResponse(array $assets): Response
    {
        return new Response(200, [], (string) json_encode(['tag_name' => 'v9.9.9', 'assets' => $assets]));
    }

    private function updater(Response|ConnectException ...$answers): SelfUpdater
    {
        return new SelfUpdater($this->client(...$answers));
    }

    private function standaloneUpdater(Response|ConnectException ...$answers): SelfUpdater
    {
        return new SelfUpdater($this->client(...$answers), Distribution::detect('micro', 'Linux', 'x86_64'));
    }

    private function client(Response|ConnectException ...$answers): Client
    {
        $stack = HandlerStack::create(new MockHandler(array_values($answers)));
        $stack->push(Middleware::history($this->history));

        return new Client(['handler' => $stack]);
    }

    private function assertOnlyPharInDirectory(): void
    {
        $this->assertSame(['zebra'], array_values(array_diff(scandir($this->directory), ['.', '..'])));
    }
}
