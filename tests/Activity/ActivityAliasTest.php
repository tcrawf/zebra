<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Activity;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Command\ActivitiesCommand;
use Tcrawf\Zebra\Command\Autocompletion\LocalActivityAutocompletion;
use Tcrawf\Zebra\Project\ProjectInterface;
use Tcrawf\Zebra\Tests\Helper\RealRepositoriesTrait;

class ActivityAliasTest extends TestCase
{
    use RealRepositoriesTrait;

    private ProjectInterface $project;

    protected function setUp(): void
    {
        $this->setUpRepositories(['1' => ['id' => 1, 'name' => 'Website', 'status' => 1, 'activities' => [
            ['id' => 201, 'name' => 'Coding', 'alias' => 'zdev'],
            ['id' => 202, 'name' => 'Übung', 'alias' => 'über'],
        ]]]);
        $this->project = $this->projects->create('Local', '');
    }

    protected function tearDown(): void
    {
        $this->tearDownRepositories();
    }

    #[DataProvider('provideUnavailableAliases')]
    public function testUnavailableAliasIsRefused(string $alias, string $message): void
    {
        $this->activities->create('First', '', $this->project->entityKey, 'dev');
        $second = $this->activities->create('Second', '', $this->project->entityKey);

        $create = fn() => $this->activities->create('Third', '', $this->project->entityKey, $alias);
        $update = fn() => $this->activities->update($second->entityKey->toString(), null, null, $alias);
        foreach ([$create, $update] as $action) {
            try {
                $action();
                $this->fail('The alias must be refused');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->assertCount(2, $this->projects->get($this->project->entityKey)->activities);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideUnavailableAliases(): iterable
    {
        yield 'local alias' => ['dev', "already used by the activity 'First'"];
        yield 'local alias in the other case' => ['DEV', "already used by the activity 'First'"];
        yield 'Zebra alias' => ['zdev', "already used by the activity 'Coding' (201)"];
        yield 'number' => ['201', 'reserved for the ID of a Zebra activity'];
    }

    public function testUuidOfAnotherActivityIsRefused(): void
    {
        $first = $this->activities->create('First', '', $this->project->entityKey);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is the UUID of an existing activity');
        $this->activities->create('Second', '', $this->project->entityKey, $first->entityKey->toString());
    }

    public function testActivityKeepsItsOwnAlias(): void
    {
        $activity = $this->activities->create('First', '', $this->project->entityKey, 'dev');

        $updated = $this->activities->update($activity->entityKey->toString(), 'Renamed', null, 'dev');

        $this->assertSame(['Renamed', 'dev'], [$updated->name, $updated->alias]);
    }

    public function testAliasCanBeSetWithoutConnectionToZebra(): void
    {
        $this->tearDownRepositories();
        $this->setUpRepositories([]);
        $project = $this->projects->create('Local', '');

        $this->assertSame('dev', $this->activities->create('First', '', $project->entityKey, 'dev')->alias);
    }

    public function testEmptyAliasOptionRemovesTheAlias(): void
    {
        $activity = $this->activities->create('First', '', $this->project->entityKey, 'dev');
        $tester = new CommandTester(new ActivitiesCommand(
            $this->projects,
            $this->activities,
            new LocalActivityAutocompletion($this->projects)
        ));

        $this->assertSame(0, $tester->execute(['--edit' => true, 'name' => 'dev', '--alias' => '']));

        $this->assertStringNotContainsString('Alias:', $tester->getDisplay());
        $this->resetLocalProjects();
        $this->assertNull($this->activities->get($activity->entityKey)?->alias);
    }

    public function testActivitiesWithUmlautsAreFoundInTheOtherCase(): void
    {
        $this->activities->create('Änderung', '', $this->project->entityKey, 'äd');
        $getNames = static fn(array $activities): array => array_column($activities, 'name');

        $this->assertSame(['Übung'], $getNames($this->activities->searchByNameOrAlias('übung')));
        $this->assertSame(['Übung'], $getNames($this->activities->searchByAlias('ÜBER')));
        $this->assertSame(['Änderung'], $getNames($this->activities->searchByNameOrAlias('ÄNDER')));
        $this->assertSame(['Änderung'], $getNames($this->activities->searchByAlias('ÄD')));
    }
}
