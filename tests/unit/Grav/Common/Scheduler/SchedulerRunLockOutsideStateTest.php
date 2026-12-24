<?php

use Codeception\Util\Fixtures;
use Grav\Common\Filesystem\Folder;
use Grav\Common\Scheduler\Scheduler;

/**
 * A catch-up run (the webhook's default, and the admin's Run button) holds a lock for the whole
 * run. It sat in user/data/scheduler, so it was part of every user:// and full-site backup, and
 * on Windows, where a held lock is mandatory, the backup that run made could not read it: every
 * scheduled backup failed with "Read error", while the same job run on its own worked. The
 * webhook still answered success: true (#4455).
 */
class SchedulerRunLockOutsideStateTest extends \Codeception\Test\Unit
{
    /** @var string */
    private $root;

    protected function _before(): void
    {
        $grav = Fixtures::get('grav');
        $grav();

        $this->root = sys_get_temp_dir() . '/grav-scheduler-runlock-' . bin2hex(random_bytes(4));
        Folder::create($this->root);
    }

    protected function _after(): void
    {
        Folder::delete($this->root);
    }

    public function testNoStateFileIsLockedWhileACatchUpRunsItsJobs(): void
    {
        $scheduler = $this->scheduler(new Scheduler());
        $root = $this->root;
        $locked = null;
        $scheduler->addFunction(static function () use ($root, &$locked): string {
            // What a Windows backup of user/data would fail on: a file another handle holds.
            $locked = [];
            foreach (glob($root . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
                if (!is_file($file)) {
                    continue;
                }
                $handle = fopen($file, 'rb');
                if (!flock($handle, LOCK_SH | LOCK_NB)) {
                    $locked[] = basename($file);
                }
                fclose($handle);
            }

            return 'ok';
        }, [], 'backup-like')->at('* * * * *');

        $result = $scheduler->processWebhookTrigger('lab-token');

        self::assertSame(1, $result['jobs_run']);
        self::assertSame([], $locked);
    }

    /**
     * @return array<string,array{0:bool,1:bool,2:int}>
     */
    public static function outcomeProvider(): array
    {
        return [
            'every job succeeded' => [true, true, 0],
            'a job failed' => [false, false, 1],
        ];
    }

    /**
     * @dataProvider outcomeProvider
     */
    public function testWebhookReportsWhetherTheJobsItRanSucceeded(bool $jobSucceeds, bool $success, int $failed): void
    {
        $scheduler = $this->scheduler(new Scheduler());
        $scheduler->addFunction(static function () use ($jobSucceeds): string {
            if (!$jobSucceeds) {
                throw new RuntimeException('ZipArchiver: backup.zip could not be written: Read error');
            }

            return 'ok';
        }, [], 'nightly-backup')->at('* * * * *');

        $result = $scheduler->processWebhookTrigger('lab-token');

        self::assertSame(1, $result['jobs_run']);
        self::assertSame($success, $result['success']);
        self::assertSame($failed, $result['jobs_failed'] ?? null);
    }

    /**
     * A real scheduler, its state moved to a temp folder, with no system jobs, queue or history,
     * and the webhook enabled with a known token.
     */
    private function scheduler(Scheduler $scheduler): Scheduler
    {
        $ref = new ReflectionClass(Scheduler::class);
        $set = static function (string $name, $value) use ($ref, $scheduler): void {
            $ref->getProperty($name)->setValue($scheduler, $value);
        };
        $set('status_path', $this->root);
        $set('initialized', true);
        $set('saved_jobs', [true]);
        $set('jobs', []);
        $set('modernConfig', []);
        $set('jobQueue', null);
        $set('logger', null);
        $set('webhookEnabled', true);
        $set('webhookToken', 'lab-token');
        $scheduler->setRunTrigger('manual');

        return $scheduler;
    }
}
