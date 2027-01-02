<?php

use Codeception\Util\Fixtures;
use Grav\Common\Filesystem\Folder;
use Grav\Common\Scheduler\Scheduler;
use Grav\Console\Cli\SchedulerCommand;
use Grav\Console\GravCommand;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `bin/grav scheduler --details` shows the error of each job. The error of the last job in the list also
 * became the exit code of the command, so a failed backup ended it with a TypeError.
 */
class SchedulerCommandTest extends \Codeception\Test\Unit
{
    /** @var \Grav\Common\Grav */
    private $grav;

    /** @var string */
    private $root;

    protected function _before(): void
    {
        $grav = Fixtures::get('grav');
        $this->grav = $grav();

        $this->root = sys_get_temp_dir() . '/grav-scheduler-command-' . bin2hex(random_bytes(4));
        Folder::create($this->root);
    }

    protected function _after(): void
    {
        Folder::delete($this->root);
    }

    public function testDetailsShowTheErrorOfTheLastJob(): void
    {
        $scheduler = $this->scheduler();
        $scheduler->addFunction(static fn () => 'ok', [], 'good-job')->at('0 3 * * *');
        $scheduler->addFunction(static fn () => 'ok', [], 'bad-job')->at('0 4 * * *');
        file_put_contents($this->root . '/status.yaml', \Symfony\Component\Yaml\Yaml::dump([
            'bad-job' => ['state' => 'failure', 'last-run' => time(), 'error' => 'Backup location does not exist...'],
        ]));

        $tester = $this->command();

        $this->assertSame(0, $tester->execute(['--details' => true]));
        $this->assertStringContainsString('Backup location does not exist...', $tester->getDisplay());
    }

    public function testDetailsKeepTheExitCodeOfAFailedRun(): void
    {
        $scheduler = $this->scheduler();
        $scheduler->addFunction(static fn () => throw new RuntimeException('Not today'), [], 'bad-job')->at('0 3 * * *');
        $scheduler->addFunction(static fn () => 'ok', [], 'good-job')->at('0 4 * * *');

        $tester = $this->command();

        $this->assertSame(1, $tester->execute(['--run' => 'bad-job', '--details' => true]));
        $this->assertStringContainsString('Not today', $tester->getDisplay());
    }

    /**
     * The command without the start of plugins, themes and pages, which the scheduler here does not need.
     */
    private function command(): CommandTester
    {
        $command = new SchedulerCommand();
        foreach (['plugins_initialized', 'themes_initialized', 'pages_initialized'] as $name) {
            (new ReflectionProperty(GravCommand::class, $name))->setValue($command, true);
        }

        return new CommandTester($command);
    }

    /**
     * A scheduler with no system jobs, queue, history or logger, its state in a temp folder.
     */
    private function scheduler(): Scheduler
    {
        $ref = new ReflectionClass(Scheduler::class);
        /** @var Scheduler $scheduler */
        $scheduler = $ref->newInstanceWithoutConstructor();

        $values = ['status_path' => $this->root, 'initialized' => true, 'saved_jobs' => [true], 'modernConfig' => [], 'config' => []];
        foreach ($values as $name => $value) {
            $ref->getProperty($name)->setValue($scheduler, $value);
        }

        $this->grav['scheduler'] = $scheduler;

        return $scheduler;
    }
}
