<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command\Trait;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\StreamOutput;
use Tcrawf\Zebra\Command\Trait\PagerTrait;

class PagerTraitTest extends TestCase
{
    private object $command;

    protected function setUp(): void
    {
        $this->command = new class {
            use PagerTrait;

            protected function getDefaultPagerBehavior(): bool
            {
                return true;
            }
        };
    }

    public function testShouldUsePagerWithPagerOption(): void
    {
        $definition = new InputDefinition([
            new InputOption('pager', null, InputOption::VALUE_NONE),
            new InputOption('no-pager', null, InputOption::VALUE_NONE),
        ]);

        $input = new ArrayInput(['--pager' => true], $definition);
        $result = $this->callPrivateMethod('shouldUsePager', [$input]);
        $this->assertTrue($result);
    }

    public function testShouldUsePagerWithNoPagerOption(): void
    {
        $definition = new InputDefinition([
            new InputOption('pager', null, InputOption::VALUE_NONE),
            new InputOption('no-pager', null, InputOption::VALUE_NONE),
        ]);

        $input = new ArrayInput(['--no-pager' => true], $definition);
        $result = $this->callPrivateMethod('shouldUsePager', [$input]);
        $this->assertFalse($result);
    }

    public function testShouldUsePagerDefaultsToTrue(): void
    {
        $definition = new InputDefinition([
            new InputOption('pager', null, InputOption::VALUE_NONE),
            new InputOption('no-pager', null, InputOption::VALUE_NONE),
        ]);

        $input = new ArrayInput([], $definition);
        $result = $this->callPrivateMethod('shouldUsePager', [$input]);
        $this->assertTrue($result);
    }

    public function testValidatePagerCommandWithAllowedPager(): void
    {
        $result = $this->callPrivateMethod('validatePagerCommand', ['less']);
        $this->assertEquals('less', $result);
    }

    public function testValidatePagerCommandWithShellMetacharacters(): void
    {
        $result = $this->callPrivateMethod('validatePagerCommand', ['less; rm -rf /']);
        $this->assertNull($result);
    }

    public function testValidatePagerCommandWithInvalidCommand(): void
    {
        $result = $this->callPrivateMethod('validatePagerCommand', ['invalid|command']);
        $this->assertNull($result);
    }

    public function testFilesAndPipesGetTheLiteralContentWithoutPager(): void
    {
        $output = new BufferedOutput();
        $content = str_repeat("line <info>x</info>\n", 500);
        $this->callPrivateMethod('displayViaPager', [$content, $output]);
        $this->assertSame($content . "\n", $output->fetch());

        $stream = fopen('php://memory', 'w+');
        $this->callPrivateMethod('displayViaPager', [$content, new StreamOutput($stream)]);
        rewind($stream);
        $this->assertSame($content . "\n", stream_get_contents($stream));
    }

    #[DataProvider('provideTerminalSizes')]
    public function testContentIsComparedWithTheHeightOfTheTerminal(int $lines, int $columns, bool $fits): void
    {
        $original = ['LINES' => getenv('LINES'), 'COLUMNS' => getenv('COLUMNS')];
        putenv("LINES={$lines}");
        putenv("COLUMNS={$columns}");
        try {
            $content = implode("\n", array_fill(0, 38, 'line'));
            $this->assertSame($fits, $this->callPrivateMethod('contentFitsOnOneScreen', [$content]));
        } finally {
            foreach ($original as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function provideTerminalSizes(): iterable
    {
        yield 'low and wide' => [20, 200, false];
        yield 'high and narrow' => [60, 20, true];
        yield 'one line is needed for the prompt' => [38, 80, false];
    }

    /**
     * Helper to call private methods for testing.
     */
    private function callPrivateMethod(string $methodName, array $args)
    {
        $reflection = new \ReflectionClass($this->command);
        $method = $reflection->getMethod($methodName);
        $method->setAccessible(true);
        return $method->invokeArgs($this->command, $args);
    }
}
