<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Project;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Client\ZebraApiException;
use Tcrawf\Zebra\EntityKey\EntityKey;
use Tcrawf\Zebra\Tests\Helper\RealRepositoriesTrait;

/**
 * Unusable data from the API must never replace usable data in the cache.
 */
class ProjectCacheTest extends TestCase
{
    use RealRepositoriesTrait;

    private const array GOOD = ['1' => ['id' => 1, 'name' => 'Website', 'status' => 1, 'activities' => []]];
    private const array NEW = ['2' => ['id' => 2, 'name' => 'Relaunch', 'status' => 1, 'activities' => []]];
    private const array BROKEN = ['3' => ['id' => 3, 'name' => 'Without status']];

    protected function tearDown(): void
    {
        $this->tearDownRepositories();
    }

    /**
     * @param array<array-key, mixed> $data
     */
    #[DataProvider('provideUnusableData')]
    public function testUnusableDataIsRefused(array $data, string $message): void
    {
        $this->setUpRepositories(self::GOOD);

        try {
            $this->zebraProjects->refreshFromData($data);
            $this->fail('The data must be refused');
        } catch (ZebraApiException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }

        $this->assertSame(0, $this->projectCache->writes);
        $this->assertSame('Website', $this->zebraProjects->get(EntityKey::zebra(1))?->name);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function provideUnusableData(): iterable
    {
        yield 'no status' => [self::NEW + self::BROKEN, 'project 3 from Zebra is not usable: "status" is missing'];
        yield 'wrong type' => [['4' => ['id' => 4, 'name' => ['x'], 'status' => 1]], 'project 4 from Zebra'];
        yield 'no array' => [['5' => 'x'], 'project 5 from Zebra'];
        yield 'activity without a name' => [
            ['6' => ['id' => 6, 'name' => 'A', 'status' => 1, 'activities' => [['id' => 7]]]],
            '"name" is missing',
        ];
        yield 'no projects at all' => [[], 'Zebra returned no projects at all'];
    }

    public function testRefreshHealsADamagedCache(): void
    {
        $this->setUpRepositories(self::BROKEN);

        $this->zebraProjects->refreshFromData(self::NEW);

        $this->assertSame('Relaunch', $this->zebraProjects->get(EntityKey::zebra(2))?->name);
        $this->assertSame(self::NEW, $this->projectCache->read());
    }

    public function testDamagedCacheIsFetchedAgain(): void
    {
        $this->setUpRepositories(self::BROKEN, self::NEW);

        $this->assertSame('Relaunch', array_values($this->zebraProjects->all())[0]->name);
        $this->assertSame(self::NEW, $this->projectCache->read());
    }
}
