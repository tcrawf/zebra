<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Config;

use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Config\EnvFile;

class EnvFileTest extends TestCase
{
    private string $directory;
    private EnvFile $file;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/zebra-env-' . bin2hex(random_bytes(6));
        $this->file = new EnvFile($this->directory . '/zebra/.env');
    }

    protected function tearDown(): void
    {
        foreach ([$this->directory . '/zebra', $this->directory] as $directory) {
            foreach (is_dir($directory) ? array_diff(scandir($directory), ['.', '..']) : [] as $name) {
                unlink($directory . '/' . $name);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testMissingFile(): void
    {
        $this->assertNull($this->file->get('ZEBRA_TOKEN'));
    }

    public function testFileIsCreatedForTheUserOnly(): void
    {
        $token = 'a$b"c#d\\e ${HOME}';
        $this->file->set(['ZEBRA_TOKEN' => $token]);

        $this->assertSame($token, $this->file->get('ZEBRA_TOKEN'));
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame(0600, fileperms($this->file->path) & 0777);
            $this->assertSame(0700, fileperms(dirname($this->file->path)) & 0777);
        }
        $this->assertSame(['.env'], array_values(array_diff(scandir(dirname($this->file->path)), ['.', '..'])));
    }

    public function testOtherLinesStay(): void
    {
        $this->write("# My settings\r\nTZ=UTC\nexport ZEBRA_TOKEN=old\n\nOTHER=\"x y\"\nZEBRA_TOKEN=older\n");
        chmod($this->file->path, 0644);

        $this->file->set(['ZEBRA_TOKEN' => 'new', 'ZEBRA_BASE_URI' => 'https://example.com']);

        $this->assertStringEqualsFile(
            $this->file->path,
            "# My settings\nTZ=UTC\nZEBRA_TOKEN='new'\n\nOTHER=\"x y\"\nZEBRA_BASE_URI='https://example.com'\n"
        );
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame(0600, fileperms($this->file->path) & 0777);
        }
    }

    public function testSymlinkStays(): void
    {
        $this->write('');
        rename($this->file->path, $this->directory . '/dotfile');
        symlink($this->directory . '/dotfile', $this->file->path);

        $this->file->set(['TZ' => 'UTC']);

        $this->assertTrue(is_link($this->file->path));
        $this->assertStringEqualsFile($this->directory . '/dotfile', "TZ='UTC'\n");
    }

    public function testInvalidFileIsNotChanged(): void
    {
        $this->write("this is not a setting\n");

        try {
            $this->file->set(['TZ' => 'UTC']);
            $this->fail('Expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('invalid line', $e->getMessage());
        }

        $this->assertStringEqualsFile($this->file->path, "this is not a setting\n");
    }

    public function testValueCannotAddLines(): void
    {
        foreach (["a\nTZ=UTC", "a'b"] as $value) {
            try {
                $this->file->set(['ZEBRA_TOKEN' => $value]);
                $this->fail('Expected an exception');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('not allowed', $e->getMessage());
            }
        }

        $this->assertFileDoesNotExist($this->file->path);
    }

    private function write(string $content): void
    {
        mkdir(dirname($this->file->path), 0700, true);
        file_put_contents($this->file->path, $content);
    }
}
