<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Command\ActivitiesCommand;
use Tcrawf\Zebra\Command\Autocompletion\LocalActivityAutocompletion;
use Tcrawf\Zebra\Command\Autocompletion\LocalProjectAutocompletion;
use Tcrawf\Zebra\Command\DeleteActivityCommand;
use Tcrawf\Zebra\Command\DeleteProjectCommand;
use Tcrawf\Zebra\Command\ProjectsCommand;
use Tcrawf\Zebra\Tests\Helper\RealRepositoriesTrait;

/**
 * Checks the commands for local projects and activities with real repositories.
 */
class LocalProjectCommandsTest extends TestCase
{
    use RealRepositoriesTrait;

    private const string MARKUP = "<fg=bogus>Änderung</>\e[2J";

    protected function setUp(): void
    {
        $this->setUpRepositories(['101' => ['id' => 101, 'name' => 'Website', 'status' => 1]]);
    }

    protected function tearDown(): void
    {
        $this->tearDownRepositories();
    }

    public function testNamesAreFoundInTheOtherCase(): void
    {
        $this->projects->create('Änderung', '');
        $this->projects->create('Änderung Zwei', '');

        $edit = $this->runCommand(
            $this->projectsCommand(),
            ['--edit' => true, 'name' => 'änderung', '--description' => 'New']
        );
        $add = $this->runCommand(
            $this->activitiesCommand(),
            ['--add' => true, 'name' => 'Work', '--project' => 'änderung']
        );
        $delete = $this->runCommand($this->deleteProjectCommand(), ['project' => 'ÄNDERUNG ZWEI', '--force' => true]);

        $this->assertSame([0, 0, 0], [$edit->getStatusCode(), $add->getStatusCode(), $delete->getStatusCode()]);
        $projects = $this->projects->getByNameLike('ÄND');
        $this->assertCount(1, $projects);
        $this->assertSame('New', $projects[0]->description);
        $this->assertCount(1, $projects[0]->activities);
    }

    public function testNamesAreShownLiterally(): void
    {
        $project = $this->projects->create(self::MARKUP, self::MARKUP);
        $activity = $this->activities->create(self::MARKUP, self::MARKUP, $project->entityKey, '<info>a</info>');
        $projectId = $project->entityKey->toString();
        $activityId = $activity->entityKey->toString();

        $testers = [
            $this->runCommand($this->projectsCommand(), []),
            $this->runCommand($this->activitiesCommand(), []),
            $this->runCommand(
                $this->projectsCommand(),
                ['--edit' => true, 'name' => $projectId, '--description' => 'x']
            ),
            $this->runCommand(
                $this->activitiesCommand(),
                ['--edit' => true, 'name' => $activityId, '--description' => 'x']
            ),
            $this->runCommand($this->deleteProjectCommand(), ['project' => $projectId]),
            $this->runCommand($this->deleteActivityCommand(), ['activity' => $activityId, '--force' => true]),
        ];

        foreach ($testers as $tester) {
            $this->assertStringContainsString('<fg=bogus>Änderung</>', $tester->getDisplay());
            $this->assertStringNotContainsString("\e", $tester->getDisplay());
        }
    }

    public function testNothingIsAskedWithoutATerminal(): void
    {
        $project = $this->projects->create('Local', '');
        $activity = $this->activities->create('Work', '', $project->entityKey);
        $empty = $this->projects->create('Empty', '');
        $activityId = $activity->entityKey->toString();

        $expectations = [
            'Use --force' => [$this->deleteActivityCommand(), ['activity' => $activityId]],
            'was not deleted. Use --force' => [$this->deleteProjectCommand(), ['project' => 'Empty']],
            'Use --project' => [$this->activitiesCommand(), ['--add' => true, 'name' => 'Other']],
            'Use --name, --description or --alias' => [
                $this->activitiesCommand(),
                ['--edit' => true, 'name' => $activityId],
            ],
            'Use --name, --description or --status' => [
                $this->projectsCommand(),
                ['--edit' => true, 'name' => 'Local'],
            ],
        ];
        foreach ($expectations as $message => [$command, $input]) {
            $tester = $this->runCommand($command, $input);
            $this->assertSame(1, $tester->getStatusCode());
            $this->assertStringContainsString($message, $tester->getDisplay());
        }
        $this->assertNotNull($this->projects->get($empty->entityKey));
        $this->assertNotNull($this->activities->get($activity->entityKey));
    }

    public function testDeletingWarnsAboutUnreadableFrames(): void
    {
        $project = $this->projects->create('Local', '');
        $activity = $this->activities->create('Work', '', $project->entityKey);
        $activityId = $activity->entityKey->toString();
        $this->storeFrames($this->rawFrame('bbbbbbb1', '08:00', '09:00', $activityId, '', ['roleId' => null]));

        $commands = [
            [$this->deleteActivityCommand(), ['activity' => $activityId]],
            [$this->deleteActivityCommand(), ['activity' => $activityId, '--cascade' => true]],
            [$this->deleteProjectCommand(), ['project' => 'Local', '--cascade' => true]],
        ];
        foreach ($commands as [$command, $input]) {
            $tester = $this->runCommand($command, $input);
            $this->assertStringContainsString('could not be read', $tester->getErrorOutput());
            $this->assertStringContainsString('bbbbbbb1', $tester->getErrorOutput());
        }
    }

    public function testDeletingRefusesANameThatSeveralProjectsHave(): void
    {
        $first = $this->projects->create('Twin', '');
        $second = $this->projects->create('twin', '');
        $this->projects->create('Twin Peaks', '');

        $tester = $this->runCommand($this->deleteProjectCommand(), ['project' => 'Twin', '--force' => true]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString($first->entityKey->toString(), $tester->getDisplay());
        $this->assertStringContainsString($second->entityKey->toString(), $tester->getDisplay());
        $this->assertStringNotContainsString('Peaks', $tester->getDisplay());
        $this->assertCount(3, $this->projects->getByNameLike('twin'));
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runCommand(Command $command, array $input): CommandTester
    {
        $tester = new CommandTester($command);
        $tester->execute($input, ['interactive' => false, 'capture_stderr_separately' => true]);

        return $tester;
    }

    private function projectsCommand(): ProjectsCommand
    {
        return new ProjectsCommand($this->projects, new LocalProjectAutocompletion($this->projects));
    }

    private function activitiesCommand(): ActivitiesCommand
    {
        return new ActivitiesCommand(
            $this->projects,
            $this->activities,
            new LocalActivityAutocompletion($this->projects)
        );
    }

    private function deleteProjectCommand(): DeleteProjectCommand
    {
        return new DeleteProjectCommand(
            $this->projects,
            $this->activities,
            $this->frames,
            new LocalProjectAutocompletion($this->projects)
        );
    }

    private function deleteActivityCommand(): DeleteActivityCommand
    {
        return new DeleteActivityCommand(
            $this->activities,
            $this->projects,
            $this->frames,
            new LocalActivityAutocompletion($this->projects)
        );
    }
}
