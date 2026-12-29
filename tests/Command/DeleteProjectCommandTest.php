<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Command\Autocompletion\LocalProjectAutocompletion;
use Tcrawf\Zebra\Command\DeleteProjectCommand;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\EntityKey\EntityKeyInterface;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Project\Project;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Tests\Helper\CommandTestTrait;
use Tcrawf\Zebra\Tests\Helper\TestEntityFactory;
use Tcrawf\Zebra\Uuid\Uuid;

class DeleteProjectCommandTest extends TestCase
{
    use CommandTestTrait;

    private const string UUID = 'abcdef12';

    private ProjectRepositoryInterface&MockObject $projects;
    private ActivityRepositoryInterface&MockObject $activities;
    private FrameRepositoryInterface&MockObject $frames;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->projects = $this->createMock(ProjectRepositoryInterface::class);
        $this->activities = $this->createMock(ActivityRepositoryInterface::class);
        $this->frames = $this->createMock(FrameRepositoryInterface::class);
        $this->tester = $this->setupCommandTester(new DeleteProjectCommand(
            $this->projects,
            $this->activities,
            $this->frames,
            $this->createStub(LocalProjectAutocompletion::class)
        ));
    }

    public function testRemoteProjectIsNeverDeleted(): void
    {
        $this->projects->method('getByNameLike')->willReturn([
            TestEntityFactory::createProject(EntityKey::zebra(100), 'Remote'),
        ]);
        $this->expectNothingDeleted();

        $this->assertSame(1, $this->tester->execute(['project' => 'Remote', '--force' => true]));
        $this->assertStringContainsString('not a local project', $this->tester->getDisplay());
    }

    public function testDeletesByUuid(): void
    {
        $project = $this->project(self::UUID, 'Mine');
        $this->projects->method('get')->willReturn($project);
        $this->expectDeletionOf($project);

        $this->assertSame(0, $this->tester->execute(['project' => self::UUID, '--force' => true]));
    }

    public function testExactNameWinsOverPartialMatches(): void
    {
        $exact = $this->project(self::UUID, 'Side');
        $this->projects->method('getByNameLike')->willReturn([$this->project('abcdef34', 'Side project'), $exact]);
        $this->expectDeletionOf($exact);

        $this->assertSame(0, $this->tester->execute(['project' => 'side', '--force' => true]));
    }

    public function testAmbiguousNameDeletesNothing(): void
    {
        $this->projects->method('getByNameLike')->willReturn([
            $this->project(self::UUID, 'Side one'),
            $this->project('abcdef34', 'Side two'),
        ]);
        $this->expectNothingDeleted();

        $this->assertSame(1, $this->tester->execute(['project' => 'side', '--force' => true]));
        $this->assertStringContainsString('Multiple local projects found', $this->tester->getDisplay());
    }

    public function testProjectWithActivitiesNeedsCascade(): void
    {
        $this->projects->method('getByNameLike')->willReturn([$this->project(self::UUID, 'Mine')]);
        $this->projects->method('hasActivities')->willReturn(true);
        $this->projects->method('getActivities')->willReturn([
            TestEntityFactory::createLocalActivity(name: 'Coding', alias: 'code'),
        ]);
        $this->expectNothingDeleted();

        $this->assertSame(1, $this->tester->execute(['project' => 'Mine', '--force' => true]));
        $this->assertStringContainsString('project has 1 activity(ies)', $this->tester->getDisplay());
        $this->assertStringContainsString('[alias: code]', $this->tester->getDisplay());
    }

    public function testDeclinedConfirmationDeletesNothing(): void
    {
        $this->projects->method('getByNameLike')->willReturn([$this->project(self::UUID, 'Mine')]);
        $this->expectNothingDeleted();
        $this->tester->setInputs(['no']);

        $this->assertSame(0, $this->tester->execute(['project' => 'Mine', '--cascade' => true]));
        $this->assertStringContainsString('cancelled', $this->tester->getDisplay());
    }

    public function testCascadeRemovesActivitiesAndFrames(): void
    {
        $activity = TestEntityFactory::createLocalActivity(Uuid::fromHex('abcdef34'), 'Coding', alias: 'code');
        $frame = TestEntityFactory::createFrame();
        $this->projects->method('getByNameLike')->willReturn([$this->project(self::UUID, 'Mine')]);
        $this->projects->expects($this->once())->method('forceDelete')->willReturnCallback(
            static fn(EntityKeyInterface $key, callable $deleteActivity) => $deleteActivity($activity)
        );
        $this->activities->expects($this->once())->method('forceDelete')->willReturnCallback(
            function (string $uuid, callable $deleteFrame) use ($frame): void {
                $this->assertSame('abcdef34', $uuid);
                $deleteFrame($frame);
            }
        );
        $this->frames->expects($this->once())->method('remove')->with($frame->uuid);

        $this->assertSame(0, $this->tester->execute([
            'project' => 'Mine',
            '--force' => true,
            '--cascade' => true,
        ]));

        $this->assertStringContainsString('Coding', $this->tester->getDisplay());
        $this->assertStringContainsString($frame->uuid, $this->tester->getDisplay());
    }

    public function testRepositoryErrorIsReported(): void
    {
        $this->projects->method('getByNameLike')->willReturn([$this->project(self::UUID, 'Mine')]);
        $this->projects->expects($this->once())->method('delete')
            ->willThrowException(new InvalidArgumentException('still in use'));
        $this->activities->expects($this->never())->method('forceDelete');
        $this->frames->expects($this->never())->method('remove');

        $this->assertSame(1, $this->tester->execute(['project' => 'Mine', '--force' => true]));
        $this->assertStringContainsString('still in use', $this->tester->getDisplay());
    }

    private function project(string $uuid, string $name): Project
    {
        return TestEntityFactory::createProject(EntityKey::local($uuid), $name);
    }

    private function expectDeletionOf(Project $project): void
    {
        $this->projects->expects($this->once())->method('delete')->with($project->entityKey);
        $this->activities->expects($this->never())->method('forceDelete');
        $this->frames->expects($this->never())->method('remove');
    }

    private function expectNothingDeleted(): void
    {
        $this->projects->expects($this->never())->method('delete');
        $this->projects->expects($this->never())->method('forceDelete');
        $this->activities->expects($this->never())->method('forceDelete');
        $this->frames->expects($this->never())->method('remove');
    }
}
