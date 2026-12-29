<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Command\ConfigCommand;
use Tcrawf\Zebra\Config\ConfigFileStorageInterface;
use Tcrawf\Zebra\Editor\EditorException;
use Tcrawf\Zebra\Editor\ExternalEditor;
use Tcrawf\Zebra\Tests\Helper\HomeEnvironmentTrait;
use org\bovigo\vfs\vfsStream;
use org\bovigo\vfs\vfsStreamDirectory;

class ConfigCommandTest extends TestCase
{
    use HomeEnvironmentTrait;

    private ConfigFileStorageInterface&MockObject $configStorage;
    private ConfigCommand $command;
    private CommandTester $commandTester;
    private vfsStreamDirectory $root;
    private string $testHomeDir;

    protected function setUp(): void
    {
        $this->root = vfsStream::setup('test');
        $this->testHomeDir = $this->root->url();
        $this->setupHomeEnvironment($this->testHomeDir);

        $this->configStorage = $this->createMock(ConfigFileStorageInterface::class);

        $this->command = new ConfigCommand($this->configStorage);

        $application = new Application();
        $application->add($this->command);
        $this->commandTester = new CommandTester($this->command);
    }

    protected function tearDown(): void
    {
        $this->restoreHomeEnvironment();
    }

    public function testCommandName(): void
    {
        $this->assertEquals('config', $this->command->getName());
    }

    public function testCommandDescription(): void
    {
        $this->assertNotEmpty($this->command->getDescription());
    }

    public function testShowSynopsisWhenNoKeyProvided(): void
    {
        $this->commandTester->execute([]);

        $this->assertEquals(0, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('config', $output);
    }

    public function testGetStringValue(): void
    {
        $this->configStorage
            ->expects($this->once())
            ->method('get')
            ->with('test.key')
            ->willReturn('test-value');

        $this->commandTester->execute(['key' => 'test.key']);

        $this->assertEquals(0, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('test-value', trim($output));
    }

    public function testGetArrayValue(): void
    {
        $arrayValue = ['key1' => 'value1', 'key2' => 'value2'];
        $this->configStorage
            ->expects($this->once())
            ->method('get')
            ->with('test.array')
            ->willReturn($arrayValue);

        $this->commandTester->execute(['key' => 'test.array']);

        $this->assertEquals(0, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $decoded = json_decode($output, true);
        $this->assertEquals($arrayValue, $decoded);
    }

    public function testGetNonExistentKey(): void
    {
        $this->configStorage
            ->expects($this->once())
            ->method('get')
            ->with('nonexistent.key')
            ->willReturn(null);

        $this->commandTester->execute(['key' => 'nonexistent.key']);

        $this->assertEquals(0, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('not found', $output);
    }

    public function testSetStringValue(): void
    {
        $this->configStorage
            ->expects($this->once())
            ->method('set')
            ->with('test.key', 'new-value');

        $this->commandTester->execute([
            'key' => 'test.key',
            'value' => 'new-value',
        ]);

        $this->assertEquals(0, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString("set to 'new-value'", $output);
    }

    public function testSetJsonValue(): void
    {
        $jsonValue = '{"key1":"value1","key2":"value2"}';
        $decodedValue = ['key1' => 'value1', 'key2' => 'value2'];

        $this->configStorage
            ->expects($this->once())
            ->method('set')
            ->with('test.json', $decodedValue);

        $this->commandTester->execute([
            'key' => 'test.json',
            'value' => $jsonValue,
        ]);

        $this->assertEquals(0, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString("set to '{$jsonValue}'", $output);
    }

    public function testSetNumericValueAsString(): void
    {
        $this->configStorage
            ->expects($this->once())
            ->method('set')
            ->with('test.number', '123');

        $this->commandTester->execute([
            'key' => 'test.number',
            'value' => '123',
        ]);

        $this->assertEquals(0, $this->commandTester->getStatusCode());
    }

    public function testSetBooleanValueAsString(): void
    {
        $this->configStorage
            ->expects($this->once())
            ->method('set')
            ->with('test.bool', 'true');

        $this->commandTester->execute([
            'key' => 'test.bool',
            'value' => 'true',
        ]);

        $this->assertEquals(0, $this->commandTester->getStatusCode());
    }

    public function testSetInvalidJsonFallsBackToString(): void
    {
        $invalidJson = 'not valid json {';

        $this->configStorage
            ->expects($this->once())
            ->method('set')
            ->with('test.invalid', $invalidJson);

        $this->commandTester->execute([
            'key' => 'test.invalid',
            'value' => $invalidJson,
        ]);

        $this->assertEquals(0, $this->commandTester->getStatusCode());
    }

    public function testEditSavesValidConfiguration(): void
    {
        $this->configStorage->method('read')->willReturn(['user' => ['id' => 1]]);
        $this->configStorage->expects($this->once())->method('write')->with(['user' => ['id' => 2]]);

        $tester = $this->createEditTester(['{"user": {"id": 2}}']);

        $this->assertSame(0, $tester->execute(['--edit' => true]));
    }

    public function testEditWithoutChangeSavesNothing(): void
    {
        $this->configStorage->method('read')->willReturn([]);
        $this->configStorage->expects($this->never())->method('write');

        $tester = $this->createEditTester([null]);

        $this->assertSame(0, $tester->execute(['--edit' => true]));
        $this->assertStringContainsString('No changes made', $tester->getDisplay());
    }

    #[DataProvider('invalidConfigurationProvider')]
    public function testEditDoesNotSaveInvalidConfiguration(string $content): void
    {
        $this->configStorage->method('read')->willReturn(['user' => ['id' => 1]]);
        $this->configStorage->expects($this->never())->method('write');

        $tester = $this->createEditTester([$content]);
        $tester->setInputs(['no']);

        $this->assertSame(1, $tester->execute(['--edit' => true]));
        $this->assertStringContainsString('Nothing was saved', $tester->getDisplay());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidConfigurationProvider(): array
    {
        return [
            'invalid JSON' => ['{"user": '],
            'number' => ['123'],
            'list' => ['[1, 2]'],
            'empty file' => [''],
        ];
    }

    public function testEditContinuesWithTheEditedTextAfterAnError(): void
    {
        $this->configStorage->method('read')->willReturn([]);
        $this->configStorage->expects($this->once())->method('write')->with(['a' => 1]);

        $contents = [];
        $editor = $this->createStub(ExternalEditor::class);
        $editor->method('edit')->willReturnCallback(static function (string $content) use (&$contents): string {
            $contents[] = $content;
            return count($contents) === 1 ? '{"a": 1' : '{"a": 1}';
        });
        $tester = new CommandTester(new ConfigCommand($this->configStorage, $editor));
        $tester->setInputs(['yes']);

        $this->assertSame(0, $tester->execute(['--edit' => true]));
        $this->assertSame(['{}', '{"a": 1'], $contents);
    }

    public function testEditReportsEditorFailure(): void
    {
        $this->configStorage->method('read')->willReturn([]);
        $this->configStorage->expects($this->never())->method('write');
        $editor = $this->createStub(ExternalEditor::class);
        $editor->method('edit')->willThrowException(new EditorException('The editor failed.'));
        $tester = new CommandTester(new ConfigCommand($this->configStorage, $editor));

        $this->assertSame(1, $tester->execute(['--edit' => true]));
        $this->assertStringContainsString('The editor failed.', $tester->getDisplay());
    }

    /**
     * @param list<string|null> $results Edited content per call, null for no change
     */
    private function createEditTester(array $results): CommandTester
    {
        $editor = $this->createStub(ExternalEditor::class);
        $editor->method('edit')->willReturnCallback(
            static function (string $content) use (&$results): string {
                return array_shift($results) ?? $content;
            }
        );

        return new CommandTester(new ConfigCommand($this->configStorage, $editor));
    }
}
