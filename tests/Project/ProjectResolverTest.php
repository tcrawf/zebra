<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Project;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\Project\ProjectRepositoryInterface;
use Tcrawf\Zebra\Project\ProjectResolver;
use Tcrawf\Zebra\Tests\Helper\TestEntityFactory;

class ProjectResolverTest extends TestCase
{
    private ProjectResolver $resolver;

    protected function setUp(): void
    {
        $repository = $this->createStub(ProjectRepositoryInterface::class);
        $repository->method('all')->willReturnMap([[[], [
            TestEntityFactory::createProject(EntityKey::zebra(101), 'Website'),
            TestEntityFactory::createProject(EntityKey::zebra(102), 'Website Relaunch', null, 0),
            TestEntityFactory::createProject(EntityKey::zebra(103), '2026'),
            TestEntityFactory::createProject(EntityKey::zebra(104), 'Twin'),
            TestEntityFactory::createProject(EntityKey::local('aaaaaaaa'), 'Twin'),
            TestEntityFactory::createProject(EntityKey::local('bbbbbbb1'), 'Übung', null, 0),
        ]]]);
        $this->resolver = new ProjectResolver($repository);
    }

    #[DataProvider('provideIdentifiers')]
    public function testResolve(string $identifier, string $expected): void
    {
        $keys = $this->resolver->resolve([$identifier]);

        $this->assertSame([$expected], array_map(static fn($key) => $key->toString(), $keys));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideIdentifiers(): iterable
    {
        yield 'UUID' => ['aaaaaaaa', 'aaaaaaaa'];
        yield 'UUID in capitals' => ['AAAAAAAA', 'aaaaaaaa'];
        yield 'ID' => ['104', '104'];
        yield 'exact name wins over partial matches' => [' website ', '101'];
        yield 'numeric name' => ['2026', '103'];
        yield 'part of a closed project' => ['relaunch', '102'];
        yield 'umlaut in the other case' => ['übu', 'bbbbbbb1'];
    }

    public function testEveryProblemIsListed(): void
    {
        try {
            $this->resolver->resolve(['101', 'typo', 'twin', 'web', '']);
            $this->fail('The values must be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('"typo" matches no project', $e->getMessage());
            $this->assertStringContainsString(
                '"twin" matches several projects: Twin (104), Twin (aaaaaaaa)',
                $e->getMessage()
            );
            $this->assertStringContainsString('"web" matches several projects', $e->getMessage());
            $this->assertStringContainsString('"" matches no project', $e->getMessage());
            $this->assertStringNotContainsString('"101"', $e->getMessage());
        }
    }

    public function testNoFilterNeedsNoProjects(): void
    {
        $repository = $this->createMock(ProjectRepositoryInterface::class);
        $repository->expects($this->never())->method('all');

        $this->assertSame([], (new ProjectResolver($repository))->resolve([]));
    }
}
