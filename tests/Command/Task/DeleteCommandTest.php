<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Command\Task;

use Symfony\Component\Console\Tester\CommandTester;
use Tcrawf\Zebra\Command\Task\DeleteCommand;

class DeleteCommandTest extends TaskCommandTestCase
{
    private CommandTester $tester;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tester = $this->setupCommandTester(new DeleteCommand($this->tasks, $this->autocompletion));
    }

    public function testDeletesOnlyTheGivenTask(): void
    {
        $this->saveTask();
        $this->saveTask('Other', uuid: 'abcdef34');

        $this->assertSame(0, $this->tester->execute(['uuid' => self::UUID]));

        $this->assertNull($this->tasks->get(self::UUID));
        $this->assertNotNull($this->tasks->get('abcdef34'));
    }

    public function testUnknownTask(): void
    {
        $this->saveTask();

        $this->assertSame(1, $this->tester->execute(['uuid' => 'ffffffff']));

        $this->assertStringContainsString("'ffffffff' not found", $this->tester->getDisplay());
        $this->assertCount(1, $this->tasks->all());
    }
}
