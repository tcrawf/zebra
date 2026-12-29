<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command\Trait;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tcrawf\Zebra\Command\Trait\RoleResolutionTrait;
use Tcrawf\Zebra\Config\ConfigFileStorageInterface;
use Tcrawf\Zebra\Exception\AmbiguousInputException;
use Tcrawf\Zebra\Frame\FrameRepositoryInterface;
use Tcrawf\Zebra\Role\Role;
use Tcrawf\Zebra\Role\RoleInterface;
use Tcrawf\Zebra\Tests\Helper\TestEntityFactory;
use Tcrawf\Zebra\User\UserRepositoryInterface;

class RoleResolutionTraitTest extends TestCase
{
    private Role $developer;
    private Role $designer;

    protected function setUp(): void
    {
        $this->developer = TestEntityFactory::createRole(1, name: 'Developer', fullName: 'Developer');
        $this->designer = TestEntityFactory::createRole(2, name: 'Designer', fullName: 'Designer');
    }

    public function testLastUsedRoleWinsOverDefault(): void
    {
        $this->assertSame(
            $this->designer,
            $this->resolve(null, lastUsed: $this->designer, default: $this->developer)
        );
    }

    public function testFallsBackToDefaultRole(): void
    {
        $this->assertSame($this->developer, $this->resolve(null, default: $this->developer));
    }

    public function testMissingDefaultIsAskedForAndSaved(): void
    {
        $this->assertSame($this->designer, $this->resolve(null, answers: "Designer\n", savedRoleId: 2));
    }

    public function testExplicitRoleById(): void
    {
        $this->assertSame($this->designer, $this->resolve('2', lastUsed: $this->developer));
    }

    public function testExplicitRoleByName(): void
    {
        $this->assertSame($this->designer, $this->resolve('Designer', lastUsed: $this->developer));
    }

    public function testAmbiguousNameIsAsked(): void
    {
        $this->assertSame($this->developer, $this->resolve('De', answers: "Developer\n"));
    }

    public function testUnknownNameOffersAllRoles(): void
    {
        $this->assertSame($this->designer, $this->resolve('Pilot', answers: "Designer\n"));
    }

    #[DataProvider('roleQuestionProvider')]
    public function testRolesAreListedInsteadOfAskedWithoutInteraction(string|null $option): void
    {
        $this->expectException(AmbiguousInputException::class);
        $this->expectExceptionMessage('--role: 1 (Developer), 2 (Designer)');

        $this->resolve($option, interactive: false);
    }

    public function testInputThatEndsBeforeTheAnswerListsTheRoles(): void
    {
        $this->expectException(AmbiguousInputException::class);
        $this->expectExceptionMessage('--role: 1 (Developer), 2 (Designer)');

        $this->resolve('De');
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function roleQuestionProvider(): array
    {
        return ['no default role' => [null], 'ambiguous name' => ['De'], 'unknown name' => ['Pilot']];
    }

    public function testExactNameWinsOverPartialMatch(): void
    {
        $this->designer = TestEntityFactory::createRole(2, name: 'Senior Developer');

        $this->assertSame($this->developer, $this->resolve('developer', interactive: false));
    }

    public function testRolesWithTheSameNameCanBeChosen(): void
    {
        $this->designer = TestEntityFactory::createRole(2, name: 'Developer');

        $this->assertSame($this->designer, $this->resolve('Dev', answers: "1\n"));
    }

    public function testUnknownIdFails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Role with ID '99' not found");

        $this->resolve('99');
    }

    public function testExplicitRoleWithoutUserFails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No current user available');

        $this->resolve('1', hasUser: false);
    }

    private function resolve(
        string|null $option,
        Role|null $lastUsed = null,
        Role|null $default = null,
        string $answers = '',
        int|null $savedRoleId = null,
        bool $hasUser = true,
        bool $interactive = true
    ): RoleInterface {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('getCurrentUser')->willReturn(
            $hasUser ? TestEntityFactory::createUser(roles: [$this->developer, $this->designer]) : null
        );
        $users->method('getCurrentUserDefaultRole')->willReturn($default);
        $frames = $this->createStub(FrameRepositoryInterface::class);
        $frames->method('getLastUsedRoleForActivity')->willReturn($lastUsed);
        $config = $this->createMock(ConfigFileStorageInterface::class);
        $config->expects($savedRoleId === null ? $this->never() : $this->once())
            ->method('set')
            ->with('user.defaultRole.id', $savedRoleId);

        $resolver = new class ($users, $frames, $config) {
            use RoleResolutionTrait {
                resolveRole as public;
            }

            public function __construct(
                private readonly UserRepositoryInterface $users,
                private readonly FrameRepositoryInterface $frames,
                private readonly ConfigFileStorageInterface $config
            ) {
            }

            protected function getUserRepository(): UserRepositoryInterface
            {
                return $this->users;
            }

            protected function getFrameRepository(): FrameRepositoryInterface
            {
                return $this->frames;
            }

            protected function getConfigStorage(): ConfigFileStorageInterface
            {
                return $this->config;
            }
        };

        $input = new ArrayInput(
            $option === null ? [] : ['--role' => $option],
            new InputDefinition([new InputOption('role', null, InputOption::VALUE_REQUIRED)])
        );
        $stream = fopen('php://memory', 'r+');
        $this->assertIsResource($stream);
        fwrite($stream, $answers);
        rewind($stream);
        $input->setStream($stream);
        $input->setInteractive($interactive);

        return $resolver->resolveRole(
            $input,
            new SymfonyStyle($input, new BufferedOutput()),
            TestEntityFactory::createActivity()
        );
    }
}
