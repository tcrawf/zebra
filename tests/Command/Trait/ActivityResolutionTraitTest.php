<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command\Trait;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Activity\Activity;
use Tcrawf\Zebra\Activity\ActivityInterface;
use Tcrawf\Zebra\Activity\ActivityRepositoryInterface;
use Tcrawf\Zebra\Command\Trait\ActivityResolutionTrait;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\EntityKey\EntityKeyInterface;
use Tcrawf\Zebra\Exception\AmbiguousInputException;
use Tcrawf\Zebra\Project\Project;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Tests\Helper\TestEntityFactory;
use Tcrawf\Zebra\Uuid\Uuid;

class ActivityResolutionTraitTest extends TestCase
{
    private BufferedOutput $output;

    protected function setUp(): void
    {
        $this->output = new BufferedOutput();
    }

    public function testExactAliasWinsOverNumericId(): void
    {
        $byAlias = $this->activity(1, 'By alias', alias: '42');
        $byId = $this->activity(42, 'By id');

        $this->assertSame($byAlias, $this->resolve('42', [$byAlias, $byId]));
    }

    public function testNumericIdentifierFindsRemoteActivity(): void
    {
        $activity = $this->activity(42, 'Coding');

        $this->assertSame($activity, $this->resolve('42', [$activity]));
    }

    public function testUuidFindsLocalActivity(): void
    {
        $activity = TestEntityFactory::createLocalActivity(Uuid::fromHex('abcdef12'));

        $this->assertSame($activity, $this->resolve('abcdef12', [$activity]));
    }

    public function testNothingFound(): void
    {
        $this->assertNull($this->resolve('nope', [$this->activity(1, 'Coding')]));
    }

    public function testSingleMatchFoundThroughAliasAndProjectIsNotAskedTwice(): void
    {
        $activity = $this->activity(1, 'Coding');
        $project = $this->project(100, 'Website', [$activity]);

        $this->assertSame($activity, $this->resolve('web', [], [$activity], [$project]));
        $this->assertSame('', $this->output->fetch());
    }

    public function testInactiveProjectsAreIgnoredUnlessRequested(): void
    {
        $activity = $this->activity(1, 'Coding');
        $project = $this->project(100, 'Website', [$activity], 0);

        $this->assertNull($this->resolve('web', [], [], [$project]));
        $this->assertSame($activity, $this->resolve('web', [], [], [$project], includeInactive: true));
    }

    public function testAmbiguousMatchesAreGroupedByProjectNameAndPrompted(): void
    {
        $zoo = $this->project(100, 'Zoo', [$this->activity(1, 'Zoo coding', 100)]);
        $app = $this->project(200, 'App', [
            $this->activity(2, 'App coding', 200),
            $this->activity(3, 'App design', 200),
        ]);

        $selected = $this->resolve('coding', [], [], [$zoo, $app], answers: "3\n");

        // Order shown: App coding, App design, Zoo coding
        $this->assertSame('Zoo coding', $selected?->name);
        $this->assertStringContainsString("Multiple activities found matching 'coding'", $this->output->fetch());
    }

    public function testInputThatEndsBeforeTheAnswerIsExplained(): void
    {
        $project = $this->project(100, 'App', [$this->activity(1, 'First'), $this->activity(2, 'Second')]);

        $this->expectException(AmbiguousInputException::class);
        $this->expectExceptionMessage("Several activities match 'app'");

        $this->resolve('app', [], [], [$project]);
    }

    public function testOutOfRangeSelectionIsAskedAgain(): void
    {
        $project = $this->project(100, 'App', [$this->activity(1, 'First'), $this->activity(2, 'Second')]);

        $selected = $this->resolve('app', [], [], [$project], answers: "9\n2\n");

        $this->assertSame('Second', $selected?->name);
        $this->assertStringContainsString('number between 1 and 2', $this->output->fetch());
    }

    public function testLocalProjectIsShownWithNameAndStatus(): void
    {
        $projectKey = EntityKey::local('aaaaaaaa');
        $first = TestEntityFactory::createLocalActivity(name: 'First', projectEntityKey: $projectKey);
        $second = TestEntityFactory::createLocalActivity(name: 'Second', projectEntityKey: $projectKey);
        $project = TestEntityFactory::createProject($projectKey, 'Own <b>project', null, 1, [$first, $second]);

        $this->assertSame($first, $this->resolve('own', [], [], [$project], answers: "1\n"));
        $this->assertStringContainsString('Own <b>project (active) - First', $this->output->fetch());
    }

    public function testAmbiguousMatchFailsWithoutInteraction(): void
    {
        $project = $this->project(100, 'App', [$this->activity(1, 'First'), $this->activity(2, 'Second')]);

        try {
            $this->resolve('app', [], [], [$project], interactive: false);
            $this->fail('No activity was selected.');
        } catch (AmbiguousInputException $e) {
            $this->assertStringContainsString('Use the alias or ID', $e->getMessage());
            $this->assertStringContainsString('Second - ID 2', $this->output->fetch());
        }
    }

    public function testActivityOfClosedProjectIsOnlyFoundByIdWhenAllowed(): void
    {
        $activity = $this->activity(42, 'Coding');
        $closed = $this->project(100, 'Closed', [$activity], 0);

        $this->assertNull($this->resolve('42', [$activity], [], [$closed]));
        $this->assertSame($activity, $this->resolve('42', [$activity], [], [$closed], includeInactive: true));
    }

    /**
     * @param array<Activity> $known Activities that can be found by alias or key
     * @param array<Activity> $aliasMatches
     * @param array<Project> $projects
     */
    private function resolve(
        string $identifier,
        array $known,
        array $aliasMatches = [],
        array $projects = [],
        bool $includeInactive = false,
        string $answers = '',
        bool $interactive = true
    ): ActivityInterface|null {
        $activityRepository = $this->createStub(ActivityRepositoryInterface::class);
        $activityRepository->method('getByAlias')->willReturnCallback(
            static fn(string $alias) => array_find($known, static fn(Activity $a): bool => $a->alias === $alias)
        );
        $activityRepository->method('get')->willReturnCallback(
            static fn(EntityKeyInterface $key) => array_find(
                $known,
                static fn(Activity $a): bool => (string) $a->entityKey === (string) $key
            )
        );
        $activityRepository->method('searchByAlias')->willReturn($aliasMatches);
        $projectRepository = $this->createStub(ProjectRepositoryInterface::class);
        $projectRepository->method('getByNameLike')->willReturn($projects);
        $projectRepository->method('get')->willReturnCallback(
            static fn(EntityKeyInterface $key) => array_find(
                $projects,
                static fn(Project $p): bool => $p->entityKey->toString() === $key->toString()
            )
        );

        $resolver = new class ($activityRepository, $projectRepository, $includeInactive) {
            use ActivityResolutionTrait {
                resolveActivity as public;
            }

            public function __construct(
                private readonly ActivityRepositoryInterface $activityRepository,
                private readonly ProjectRepositoryInterface $projectRepository,
                private readonly bool $includeInactive
            ) {
            }

            protected function getActivityRepository(): ActivityRepositoryInterface
            {
                return $this->activityRepository;
            }

            protected function getProjectRepository(): ProjectRepositoryInterface
            {
                return $this->projectRepository;
            }

            protected function shouldIncludeInactiveProjects(): bool
            {
                return $this->includeInactive;
            }
        };

        $input = new ArrayInput([]);
        $stream = fopen('php://memory', 'r+');
        $this->assertIsResource($stream);
        fwrite($stream, $answers);
        rewind($stream);
        $input->setStream($stream);
        $input->setInteractive($interactive);

        return $resolver->resolveActivity($identifier, new SymfonyStyle($input, $this->output));
    }

    private function activity(int $id, string $name, int $projectId = 100, string|null $alias = null): Activity
    {
        return TestEntityFactory::createActivity(
            EntityKey::zebra($id),
            $name,
            projectEntityKey: EntityKey::zebra($projectId),
            alias: $alias
        );
    }

    /**
     * @param array<Activity> $activities
     */
    private function project(int $id, string $name, array $activities, int $status = 1): Project
    {
        return TestEntityFactory::createProject(EntityKey::zebra($id), $name, null, $status, $activities);
    }
}
