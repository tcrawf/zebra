<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Command\Autocompletion\LocalActivityAutocompletion;
use Tcrawf\Zebra\Command\DeleteActivityCommand;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Tests\Helper\CommandTestTrait;
use Tcrawf\Zebra\Tests\Helper\TestEntityFactory;
use Tcrawf\Zebra\Uuid\Uuid;

class DeleteActivityCommandTest extends TestCase
{
    use CommandTestTrait;

    private const string UUID = 'abcdef12';

    private ActivityRepositoryInterface&MockObject $activities;
    private FrameRepositoryInterface&MockObject $frames;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->activities = $this->createMock(ActivityRepositoryInterface::class);
        $this->frames = $this->createMock(FrameRepositoryInterface::class);
        $this->tester = $this->setupCommandTester(new DeleteActivityCommand(
            $this->activities,
            $this->createStub(ProjectRepositoryInterface::class),
            $this->frames,
            $this->createStub(LocalActivityAutocompletion::class)
        ));
    }

    public function testUnknownActivity(): void
    {
        $this->expectNothingDeleted();

        $this->assertSame(1, $this->tester->execute(['activity' => 'nope', '--force' => true]));
        $this->assertStringContainsString("'nope' not found", $this->tester->getDisplay());
    }

    public function testRemoteActivityIsNeverDeleted(): void
    {
        $this->activities->method('getByAlias')->willReturn(TestEntityFactory::createActivity());
        $this->expectNothingDeleted();

        $this->assertSame(1, $this->tester->execute([
            'activity' => 'code',
            '--force' => true,
            '--cascade' => true,
        ]));
        $this->assertStringContainsString('only local activities can be', $this->tester->getDisplay());
    }

    public function testActivityWithFramesNeedsCascade(): void
    {
        $this->resolveLocalActivity();
        $frame = TestEntityFactory::createFrame();
        $this->activities->method('hasFrames')->willReturn(true);
        $this->activities->method('getFrames')->willReturn([$frame]);
        $this->expectNothingDeleted();

        $this->assertSame(1, $this->tester->execute(['activity' => 'local', '--force' => true]));

        $this->assertStringContainsString('activity has 1 frame(s)', $this->tester->getDisplay());
        $this->assertStringContainsString($frame->uuid, $this->tester->getDisplay());
    }

    public function testDeclinedConfirmationDeletesNothing(): void
    {
        $this->resolveLocalActivity();
        $this->expectNothingDeleted();
        $this->tester->setInputs(['no']);

        $this->assertSame(0, $this->tester->execute(['activity' => 'local']));
        $this->assertStringContainsString('cancelled', $this->tester->getDisplay());
    }

    public function testConfirmedDeletion(): void
    {
        $this->resolveLocalActivity();
        $this->activities->expects($this->once())->method('delete')->with(self::UUID);
        $this->activities->expects($this->never())->method('forceDelete');
        $this->frames->expects($this->never())->method('remove');
        $this->tester->setInputs(['yes']);

        $this->assertSame(0, $this->tester->execute(['activity' => 'local']));
        $this->assertStringContainsString('deleted successfully', $this->tester->getDisplay());
    }

    public function testCascadeRemovesTheFramesOfTheActivity(): void
    {
        $this->resolveLocalActivity();
        $frame = TestEntityFactory::createFrame();
        $active = TestEntityFactory::createActiveFrame();
        $this->activities->expects($this->once())->method('forceDelete')->willReturnCallback(
            function (string $uuid, callable $deleteFrame) use ($frame, $active): void {
                $this->assertSame(self::UUID, $uuid);
                $deleteFrame($frame);
                $deleteFrame($active);
            }
        );
        $removed = [];
        $this->frames->expects($this->exactly(2))->method('remove')->willReturnCallback(
            static function (string $uuid) use (&$removed): void {
                $removed[] = $uuid;
            }
        );

        $this->assertSame(0, $this->tester->execute([
            'activity' => 'local',
            '--force' => true,
            '--cascade' => true,
        ]));

        $this->assertSame([$frame->uuid, $active->uuid], $removed);
        $this->assertStringContainsString('(active)', $this->tester->getDisplay());
    }

    public function testRepositoryErrorIsReported(): void
    {
        $this->resolveLocalActivity();
        $this->activities->expects($this->once())->method('delete')
            ->willThrowException(new InvalidArgumentException('still in use'));
        $this->frames->expects($this->never())->method('remove');

        $this->assertSame(1, $this->tester->execute(['activity' => 'local', '--force' => true]));
        $this->assertStringContainsString('still in use', $this->tester->getDisplay());
    }

    private function resolveLocalActivity(): void
    {
        $this->activities->method('getByAlias')->willReturn(
            TestEntityFactory::createLocalActivity(Uuid::fromHex(self::UUID))
        );
    }

    private function expectNothingDeleted(): void
    {
        $this->activities->expects($this->never())->method('delete');
        $this->activities->expects($this->never())->method('forceDelete');
        $this->frames->expects($this->never())->method('remove');
    }
}
