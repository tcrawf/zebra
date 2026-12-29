<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Editor;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Editor\EditorException;
use Tcrawf\Zebra\Editor\ExternalEditor;

class ExternalEditorTest extends TestCase
{
    private string $directory;
    private string|false $visual;
    private string|false $editor;

    protected function setUp(): void
    {
        $this->visual = getenv('VISUAL');
        $this->editor = getenv('EDITOR');
        $this->directory = sys_get_temp_dir() . '/zebra external editor ' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        putenv($this->visual === false ? 'VISUAL' : 'VISUAL=' . $this->visual);
        putenv($this->editor === false ? 'EDITOR' : 'EDITOR=' . $this->editor);
        array_map(unlink(...), glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    public function testReturnsTheEditedContentAndRemovesTheFile(): void
    {
        $log = $this->directory . '/log';
        $script = $this->createScript(
            sprintf('stat -c %%a "$2" > "%1$s"; echo "$2" >> "%1$s"; echo "$1" > "$2"', $log)
        );

        $result = (new ExternalEditor())->edit('before', sprintf('"%s" "new text"', $script));

        $this->assertSame("new text\n", $result);
        [$mode, $file] = file($log, FILE_IGNORE_NEW_LINES);
        $this->assertSame('600', $mode);
        $this->assertStringEndsWith('.json', $file);
        $this->assertFileDoesNotExist($file);
    }

    public function testUsesVisualBeforeEditor(): void
    {
        putenv('VISUAL=' . escapeshellarg($this->createScript('echo visual > "$1"')));
        putenv('EDITOR=/bin/false');

        $this->assertSame("visual\n", (new ExternalEditor())->edit('before'));
    }

    public function testFailureOfTheEditorIsReported(): void
    {
        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('exit code 1');
        (new ExternalEditor())->edit('before', '/bin/false');
    }

    public function testMissingEditorIsReported(): void
    {
        $this->expectException(EditorException::class);
        (new ExternalEditor())->edit('before', '/nonexistent/editor');
    }

    public function testShellSyntaxIsNotExecuted(): void
    {
        $marker = $this->directory . '/marker';

        (new ExternalEditor())->edit('before', sprintf("/bin/true ; touch '%s' $(touch '%s')", $marker, $marker));

        $this->assertFileDoesNotExist($marker);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('commandProvider')]
    public function testParseCommand(string $setting, array $expected): void
    {
        $this->assertSame($expected, (new ExternalEditor())->parseCommand($setting));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function commandProvider(): array
    {
        return [
            'name' => ['vim', ['vim']],
            'argument' => ['code --wait', ['code', '--wait']],
            'quoted path' => ['"/opt/My Editor/bin" -w', ['/opt/My Editor/bin', '-w']],
            'escaped space' => ['/opt/My\ Editor/bin', ['/opt/My Editor/bin']],
            'empty argument' => ["emacsclient -c -a ''", ['emacsclient', '-c', '-a', '']],
            'surrounding space' => ['  nano ', ['nano']],
        ];
    }

    #[DataProvider('invalidCommandProvider')]
    public function testParseCommandRejectsInvalidSettings(string $setting): void
    {
        $this->expectException(EditorException::class);
        (new ExternalEditor())->parseCommand($setting);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidCommandProvider(): array
    {
        return [
            'relative path' => ['../bin/vim'],
            'only spaces' => ['  '],
            'null byte' => ["vim\0"],
        ];
    }

    private function createScript(string $body): string
    {
        $path = $this->directory . '/script.sh';
        file_put_contents($path, "#!/bin/sh\n" . $body . "\n");
        chmod($path, 0755);

        return $path;
    }
}
