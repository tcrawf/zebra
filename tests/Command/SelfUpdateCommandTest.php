<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Command\SelfUpdateCommand;
use Tcrawf\Zebra\Update\Release;
use Tcrawf\Zebra\Update\SelfUpdaterInterface;
use Tcrawf\Zebra\Version;

class SelfUpdateCommandTest extends TestCase
{
    private const string PHAR = '/opt/zebra';

    public function testUpdatesToNewerRelease(): void
    {
        $release = new Release('999.0.0', 'https://example.com/release');
        $updater = $this->createMock(SelfUpdaterInterface::class);
        $updater->method('getLatestRelease')->willReturn($release);
        $updater->expects($this->once())->method('update')->with($release, self::PHAR);

        $tester = new CommandTester(new SelfUpdateCommand($updater, self::PHAR));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('Updated zebra to 999.0.0', $tester->getDisplay());
    }

    public function testNothingToDoForSameOrOlderRelease(): void
    {
        foreach ([Version::getVersion(), '0.0.1'] as $version) {
            $updater = $this->createMock(SelfUpdaterInterface::class);
            $updater->method('getLatestRelease')->willReturn(new Release($version, 'x'));
            $updater->expects($this->never())->method('update');

            $tester = new CommandTester(new SelfUpdateCommand($updater, self::PHAR));

            $this->assertSame(Command::SUCCESS, $tester->execute([]));
            $this->assertStringContainsString('up to date', $tester->getDisplay());
        }
    }

    public function testCheckDoesNotUpdateAndWorksFromSource(): void
    {
        $updater = $this->createMock(SelfUpdaterInterface::class);
        $updater->method('getLatestRelease')->willReturn(new Release('999.0.0', 'x'));
        $updater->expects($this->never())->method('update');

        $tester = new CommandTester(new SelfUpdateCommand($updater, ''));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--check' => true]));
        $this->assertStringContainsString('zebra 999.0.0 is available', $tester->getDisplay());
    }

    public function testRunningFromSourceIsRefused(): void
    {
        $updater = $this->createMock(SelfUpdaterInterface::class);
        $updater->expects($this->never())->method('getLatestRelease');

        $tester = new CommandTester(new SelfUpdateCommand($updater));

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('./bin/zebra install', $tester->getDisplay());
    }

    public function testFailureIsReported(): void
    {
        $updater = $this->createMock(SelfUpdaterInterface::class);
        $updater->method('getLatestRelease')->willReturn(new Release('999.0.0', 'x'));
        $updater->method('update')->willThrowException(new \RuntimeException('Bad <info>checksum</info>'));

        $tester = new CommandTester(new SelfUpdateCommand($updater, self::PHAR));

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('Bad <info>checksum</info>', $tester->getDisplay());
    }
}
