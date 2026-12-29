<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Client\ConnectionCheckInterface;
use Tcrawf\Zebra\Command\SetupCommand;
use Tcrawf\Zebra\Config\ConfigFileStorageInterface;
use Tcrawf\Zebra\Config\EnvFile;
use Tcrawf\Zebra\Process\ZebraLauncherInterface;

class SetupCommandTest extends TestCase
{
    private const string URL = 'https://zebra.example.com';

    private EnvFile $envFile;

    /** @var list<array{string, string}> */
    private array $checked = [];

    /** @var list<list<string>> */
    private array $launched = [];

    protected function setUp(): void
    {
        $this->envFile = new EnvFile(sys_get_temp_dir() . '/zebra-setup-' . bin2hex(random_bytes(6)));
    }

    protected function tearDown(): void
    {
        if (is_file($this->envFile->path)) {
            unlink($this->envFile->path);
        }
    }

    public function testSettingsAreTestedAndSaved(): void
    {
        $tester = $this->runSetup([self::URL . '/some/page?x=1', 'secret', '', 'yes', 'yes']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame([[self::URL, 'secret']], $this->checked);
        $this->assertSame(self::URL, $this->envFile->get('ZEBRA_BASE_URI'));
        $this->assertSame('secret', $this->envFile->get('ZEBRA_TOKEN'));
        $this->assertSame('Europe/Zurich', $this->envFile->get('TZ'));
        $this->assertSame([['user', '--init'], ['refresh']], $this->launched);
        $this->assertStringNotContainsString('secret', $tester->getDisplay());
    }

    public function testEnterKeepsSavedValues(): void
    {
        $this->envFile->set(['ZEBRA_BASE_URI' => self::URL, 'ZEBRA_TOKEN' => 'saved', 'TZ' => 'UTC']);

        $tester = $this->runSetup(['', '', 'no', 'no']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame([[self::URL, 'saved']], $this->checked);
        $this->assertSame('UTC', $this->envFile->get('TZ'));
        $this->assertSame([], $this->launched);
        $this->assertStringNotContainsString('saved]', $tester->getDisplay());
    }

    public function testSavedTokenIsNotSentToAnotherServer(): void
    {
        $this->envFile->set(['ZEBRA_BASE_URI' => self::URL, 'ZEBRA_TOKEN' => 'saved', 'TZ' => 'UTC']);

        $tester = $this->runSetup(['https://other.example.com', '', 'other-token', 'no', 'no']);

        $this->assertStringContainsString('The token is required', $tester->getDisplay());
        $this->assertSame([['https://other.example.com', 'other-token']], $this->checked);
    }

    public function testValuesCanBeCorrected(): void
    {
        $tester = $this->runSetup([self::URL, 'wrong', 'yes', '', 'right', 'UTC', 'no', 'no'], ['wrong']);

        $this->assertStringContainsString('Zebra rejected the token', $tester->getDisplay());
        $this->assertSame('right', $this->envFile->get('ZEBRA_TOKEN'));
        $this->assertSame('UTC', $this->envFile->get('TZ'));
    }

    public function testNothingIsSavedIfTheUserGivesUp(): void
    {
        $tester = $this->runSetup([self::URL, 'wrong', 'no', 'no'], ['wrong']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertFileDoesNotExist($this->envFile->path);
    }

    public function testValuesCanBeSavedWithoutConnection(): void
    {
        $this->runSetup([self::URL, 'wrong', 'no', 'yes', '', 'no', 'no'], ['wrong']);

        $this->assertSame('wrong', $this->envFile->get('ZEBRA_TOKEN'));
    }

    public function testAbortedInputSavesNothing(): void
    {
        $tester = $this->runSetup([self::URL]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('aborted', $tester->getDisplay());
        $this->assertFileDoesNotExist($this->envFile->path);
    }

    public function testScriptsGetAnExplanation(): void
    {
        $tester = $this->createTester([]);

        $this->assertSame(Command::FAILURE, $tester->execute([], ['interactive' => false]));
        $this->assertStringContainsString('ZEBRA_BASE_URI and ZEBRA_TOKEN', $tester->getDisplay());
    }

    #[DataProvider('invalidUrls')]
    public function testInvalidUrlIsAskedAgain(string $url, string $message): void
    {
        $tester = $this->runSetup([$url, 'http://localhost:8080', 'token', '', 'no', 'no']);

        $this->assertStringContainsString($message, $tester->getDisplay());
        $this->assertSame([['http://localhost:8080', 'token']], $this->checked);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidUrls(): iterable
    {
        yield 'empty' => ['', 'This is not a URL'];
        yield 'no scheme' => ['zebra.example.com', 'This is not a URL'];
        yield 'not encrypted' => ['http://zebra.example.com', 'must start with https://'];
        yield 'other scheme' => ['ftp://zebra.example.com', 'must start with https://'];
    }

    /**
     * @param list<string> $inputs
     * @param list<string> $wrongTokens
     */
    private function runSetup(array $inputs, array $wrongTokens = []): CommandTester
    {
        $tester = $this->createTester($wrongTokens);
        $tester->setInputs($inputs);
        $tester->execute([]);

        return $tester;
    }

    /**
     * @param list<string> $wrongTokens
     */
    private function createTester(array $wrongTokens): CommandTester
    {
        $check = $this->createStub(ConnectionCheckInterface::class);
        $check->method('check')->willReturnCallback(function (string $url, string $token) use ($wrongTokens): void {
            $this->checked[] = [$url, $token];
            if (in_array($token, $wrongTokens, true)) {
                throw new \RuntimeException('Zebra rejected the token (HTTP 401).');
            }
        });
        $launcher = $this->createStub(ZebraLauncherInterface::class);
        $launcher->method('run')->willReturnCallback(function (string $path, array $arguments): int {
            $this->launched[] = $arguments;
            return 0;
        });
        $command = new SetupCommand(
            $check,
            $launcher,
            $this->createStub(ConfigFileStorageInterface::class),
            $this->envFile
        );
        (new Application())->addCommand($command);

        return new CommandTester($command);
    }
}
