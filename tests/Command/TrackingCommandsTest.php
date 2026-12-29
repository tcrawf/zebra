<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Command\AddCommand;
use Tcrawf\Zebra\Command\Autocompletion\ActivityOrProjectAutocompletion;
use Tcrawf\Zebra\Command\Autocompletion\FrameAutocompletion;
use Tcrawf\Zebra\Command\RestartCommand;
use Tcrawf\Zebra\Command\StartCommand;
use Tcrawf\Zebra\Command\StatusCommand;
use Tcrawf\Zebra\Command\StopCommand;
use Tcrawf\Zebra\Tests\Helper\TrackingTestCase;
use Tcrawf\Zebra\Timezone\TimezoneFormatter;

/**
 * Runs start, stop, add and restart with real repositories.
 */
class TrackingCommandsTest extends TrackingTestCase
{
    private string $display = '';

    public function testStartRefusesWordsWithoutPlus(): void
    {
        $this->assertSame(1, $this->start(['activity' => ['code', 'fix', 'login']]));

        $this->assertStringContainsString('Unexpected words after the activity "code"', $this->display);
        $this->assertStringContainsString('zebra start code +"fix login"', $this->display);
        $this->assertFalse($this->track->isStarted());
    }

    public function testExtraWordsBeforeTheDescriptionAreRefused(): void
    {
        $this->assertSame(1, $this->start(['activity' => ['foo', 'code', '+text']]));
        $this->assertFalse($this->track->isStarted());
    }

    public function testWordsAfterPlusBelongToTheDescription(): void
    {
        $this->assertSame(0, $this->start(['activity' => ['code', '+fix', 'login', '+now']]));
        $this->assertSame('fix login now', $this->track->getCurrent()?->description);
    }

    public function testActivityAfterDescriptionIsExplained(): void
    {
        $this->assertSame(1, $this->start(['activity' => ['+fix', 'login', 'code']]));
        $this->assertStringContainsString('zebra start <activity> +"description"', $this->display);
    }

    public function testMarkupInDescriptionIsShownLiterally(): void
    {
        $this->assertSame(0, $this->start(['activity' => ['code', "+<fg=bogus>x \e[2J"]]));
        $this->assertStringContainsString('Description: <fg=bogus>x ', $this->display);
        $this->assertStringNotContainsString("\e[2J", $this->display);

        $status = new StatusCommand($this->track, new TimezoneFormatter(), $this->projects);
        $this->assertSame(0, $this->execute($status, []));
        $this->assertStringContainsString('- <fg=bogus>x', $this->display);

        $this->setNow('12:30');
        $this->assertSame(0, $this->execute($this->stopCommand(), []));
        $this->assertStringContainsString('Description: <fg=bogus>x', $this->display);
    }

    public function testStartThroughIssueKeyRefusesInactiveProject(): void
    {
        $this->addFrame('09:00', '10:00', 'ABC-1 first');
        $this->setInactiveProjects(100);

        $this->assertSame(1, $this->start(['activity' => ['+ABC-1', 'more']]));
        $this->assertStringContainsString('project "Website" is not active', $this->display);
        $this->assertFalse($this->track->isStarted());
    }

    public function testStartWithStopSwitchesTheActivity(): void
    {
        $running = $this->startFrame('09:00', 'before');

        $this->assertSame(0, $this->start(['activity' => ['meet'], '--stop' => true]));

        $this->assertStringContainsString('Frame stopped successfully', $this->display);
        $this->assertStringContainsString('Duration: 03:00:00', $this->display);
        $this->assertSame($this->time('12:00')->timestamp, $this->frames->get($running->uuid)?->getStopTimestamp());
        $this->assertSame('Meeting', $this->track->getCurrent()?->activity->name);
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidSwitchProvider')]
    public function testFailedStartWithStopKeepsTheRunningFrame(array $input): void
    {
        $running = $this->startFrame('09:00');

        $this->assertSame(1, $this->start($input + ['activity' => ['meet'], '--stop' => true]));
        $this->assertSame($running->uuid, $this->track->getCurrent()?->uuid);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidSwitchProvider(): array
    {
        return [
            'invalid time' => [['--at' => 'garbage zz']],
            'time before the running frame' => [['--at' => '2026-03-10 08:00']],
            'unknown activity' => [['activity' => ['nope']]],
            'unknown role' => [['--role' => '99']],
        ];
    }

    public function testStartWithoutStopMentionsTheOption(): void
    {
        $this->startFrame('09:00');

        $this->assertSame(1, $this->start(['activity' => ['meet']]));
        $this->assertStringContainsString('--stop', $this->display);
    }

    public function testAmbiguousActivityListsTheMatches(): void
    {
        $this->assertSame(1, $this->start(['activity' => ['web']]));

        $this->assertStringContainsString('Website (active) - Coding - (alias: code) - ID 2001', $this->display);
        $this->assertStringContainsString("Several activities match 'web'", $this->display);
    }

    public function testStopWarnsAboutOverlap(): void
    {
        $this->startFrame('09:00');
        $other = $this->addFrame('10:00', '10:30');

        $this->assertSame(0, $this->execute($this->stopCommand(), []));
        $this->assertStringContainsString("Warning: its time overlaps with frame {$other->uuid}", $this->display);
    }

    public function testStopWithoutOverlapDoesNotWarn(): void
    {
        $this->addFrame('08:00', '09:00');
        $this->startFrame('09:00');

        $this->assertSame(0, $this->execute($this->stopCommand(), []));
        $this->assertStringNotContainsString('Warning', $this->display);
    }

    public function testAddRefusesOverlapUnlessForced(): void
    {
        $other = $this->addFrame('09:00', '10:00');
        $input = ['activity' => ['code'], '--from' => '2026-03-10 09:30', '--to' => '2026-03-10 11:00'];

        $this->assertSame(1, $this->add($input));
        $this->assertStringContainsString($other->uuid, $this->display);
        $this->assertStringContainsString('--force', $this->display);
        $this->assertCount(1, $this->frames->all());

        $this->assertSame(0, $this->add($input + ['--force' => true]));
        $this->assertCount(2, $this->frames->all());
    }

    #[DataProvider('inactiveActivityProvider')]
    public function testAddWorksForInactiveProjects(string $identifier): void
    {
        $this->setInactiveProjects(200);

        $this->assertSame(0, $this->add([
            'activity' => [$identifier],
            '--from' => '2026-03-10 09:00',
            '--to' => '2026-03-10 10:00',
        ]), $this->display);

        $this->assertStringContainsString('Activity: Support', $this->display);
        $this->assertStringContainsString('the project "Intranet" is not active', $this->display);
        $this->assertSame('3001', $this->frames->all()[0]->activityKey->toString());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function inactiveActivityProvider(): array
    {
        return ['ID' => ['3001'], 'alias' => ['int'], 'project name' => ['Intranet']];
    }

    public function testExactAliasOfInactiveProjectWinsOverPartialMatch(): void
    {
        $this->setProjects([
            ['id' => 1, 'name' => 'Old', 'status' => 0, 'activities' => [['id' => 5, 'name' => 'A', 'alias' => 'int']]],
            ['id' => 2, 'name' => 'N', 'status' => 1, 'activities' => [['id' => 6, 'name' => 'B', 'alias' => 'ints']]],
        ]);

        $this->add(['activity' => ['int'], '--from' => '2026-03-10 09:00', '--to' => '2026-03-10 10:00']);
        $this->assertSame('5', $this->frames->all()[0]->activityKey->toString());
    }

    public function testNameOfInactiveProjectDoesNotSelectSimilarActiveProject(): void
    {
        $this->setProjects([
            ['id' => 1, 'name' => 'Shop', 'status' => 0, 'activities' => [['id' => 5, 'name' => 'Old']]],
            ['id' => 2, 'name' => 'Shop Relaunch', 'status' => 1, 'activities' => [['id' => 6, 'name' => 'New']]],
        ]);

        $this->assertSame(1, $this->add([
            'activity' => ['shop'],
            '--from' => '2026-03-10 09:00',
            '--to' => '2026-03-10 10:00',
        ]));
        $this->assertStringContainsString('Shop (inactive) - Old', $this->display);
        $this->assertStringContainsString('Shop Relaunch (active) - New', $this->display);
        $this->assertSame([], $this->frames->all());
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidRestartProvider')]
    public function testFailedRestartKeepsTheRunningFrame(array $input): void
    {
        $this->addFrame('07:00', '08:00', activityId: 3001);
        $this->setInactiveProjects(200);
        $running = $this->startFrame('09:00');

        $this->assertSame(1, $this->restart($input + ['--stop' => true]));
        $this->assertSame($running->uuid, $this->track->getCurrent()?->uuid);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidRestartProvider(): array
    {
        return [
            'invalid time' => [['--at' => 'garbage zz']],
            'time before the previous frame' => [['--at' => '2020-01-01']],
            'inactive project' => [[]],
            'selection without interaction' => [['--frame' => null]],
        ];
    }

    public function testRestartWithStop(): void
    {
        $this->addFrame('07:00', '08:00', 'again', 2002);
        $running = $this->startFrame('09:00');

        $this->assertSame(0, $this->restart(['--stop' => true, '--at' => '2026-03-10 11:00']));

        $this->assertSame($this->time('11:00')->timestamp, $this->frames->get($running->uuid)?->getStopTimestamp());
        $this->assertSame('again', $this->track->getCurrent()?->description);
        $this->assertSame($this->time('11:00')->getTimestamp(), $this->track->getCurrent()->getStartTimestamp());
    }

    public function testRunningFrameCanBeRestartedByUuid(): void
    {
        $running = $this->startFrame('09:00', 'same');

        $this->assertSame(0, $this->restart(['frame' => $running->uuid, '--stop' => true]));
        $this->assertSame('same', $this->track->getCurrent()?->description);
        $this->assertNotSame($running->uuid, $this->track->getCurrent()->uuid);
    }

    public function testRestartOfDeletedActivityIsRefused(): void
    {
        $this->addFrame('09:00', '10:00', activityId: 9999);

        $this->assertSame(1, $this->restart([]));
        $this->assertStringContainsString('ID 9999 no longer exists', $this->display);
    }

    public function testRestartReplacesFormerRole(): void
    {
        $this->addFrame('09:00', '10:00', roleId: 11);
        $this->setRoles([10 => 'Developer']);

        $this->assertSame(0, $this->restart([]));
        $this->assertSame(10, $this->track->getCurrent()?->roleId);
        $this->assertStringContainsString('no longer have the role', $this->display);
    }

    public function testStartIgnoresFormerRoles(): void
    {
        $this->addFrame('09:00', '10:00', roleId: 11);
        $this->setRoles([10 => 'Developer']);
        $this->assertSame(0, $this->start(['activity' => ['code']]));
        $this->assertSame(10, $this->track->getCurrent()?->roleId);

        $this->track->cancel();
        $this->setRoles([12 => 'Designer']);
        $this->assertSame(1, $this->start(['activity' => ['code']]));
        $this->assertStringContainsString('--role: 12 (Designer)', $this->display);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function start(array $input): int
    {
        return $this->execute(new StartCommand(
            $this->track,
            $this->activities,
            $this->users,
            $this->frames,
            $this->config,
            $this->projects,
            $this->createStub(ActivityOrProjectAutocompletion::class)
        ), $input);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function add(array $input): int
    {
        return $this->execute(new AddCommand(
            $this->track,
            $this->activities,
            $this->users,
            $this->frames,
            $this->config,
            $this->projects,
            $this->createStub(ActivityOrProjectAutocompletion::class)
        ), $input);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function restart(array $input): int
    {
        return $this->execute(new RestartCommand(
            $this->track,
            $this->frames,
            $this->createStub(FrameAutocompletion::class),
            new TimezoneFormatter(),
            $this->users,
            $this->config
        ), $input);
    }

    private function stopCommand(): StopCommand
    {
        return new StopCommand($this->track, $this->frames);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function execute(Command $command, array $input): int
    {
        $tester = new CommandTester($command);
        $status = $tester->execute($input, ['interactive' => false]);
        $this->display = $tester->getDisplay();

        return $status;
    }
}
