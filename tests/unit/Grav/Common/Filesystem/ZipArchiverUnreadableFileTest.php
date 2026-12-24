<?php

use Codeception\Util\Fixtures;
use Grav\Common\Filesystem\Folder;
use Grav\Common\Filesystem\ZipArchiver;

/**
 * libzip reads every file only in close() and doesn't say which one failed. On Windows a file
 * another handle holds a lock on opens but can't be read, and the scheduler held its run lock
 * in user/data for the whole run, so every scheduled backup failed three times with "Read error"
 * and no file name, while the same backup run from the admin worked (#4455). The archive now
 * names the file, so the log says which one to look at.
 */
class ZipArchiverUnreadableFileTest extends \Codeception\Test\Unit
{
    /** @var string */
    private $root;

    protected function _before(): void
    {
        $grav = Fixtures::get('grav');
        $grav();
        $this->root = sys_get_temp_dir() . '/grav-zip-unreadable-' . bin2hex(random_bytes(4));
        Folder::create($this->root . '/site/data');
        file_put_contents($this->root . '/site/page.md', 'content');
        file_put_contents($this->root . '/site/data/state.yaml', str_repeat('x', 1000));
    }

    protected function _after(): void
    {
        @chmod($this->root . '/site/data/state.yaml', 0644);
        Folder::delete($this->root);
    }

    public function testFailedCloseNamesTheFileAndTheRetryWritesTheBackup(): void
    {
        $named = 'data/state.yaml (deleted)';
        $archive = $this->root . '/backup.zip';
        $messages = [];
        $archiver = $this->archiver('delete');
        $archiver->setArchive($archive)->setOptions(['exclude_paths' => [], 'exclude_files' => []]);

        $archiver->compress($this->root . '/site', static function (array $status) use (&$messages): void {
            if (($status['type'] ?? '') === 'message') {
                $messages[] = $status['message'];
            }
        });

        self::assertStringContainsString($named, implode("\n", $messages));

        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive));
        self::assertSame('content', $zip->getFromName('page.md'));
        self::assertFalse($zip->getFromName('data/state.yaml'));
        $zip->close();
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function problemProvider(): array
    {
        return [
            'deleted before every close' => ['delete-every-time', 'data/state.yaml (deleted)'],
            'cannot be read' => ['lock', 'data/state.yaml (cannot be read)'],
        ];
    }

    /**
     * @dataProvider problemProvider
     */
    public function testFileThatFailsEveryAttemptIsNamedWhenTheArchiveFails(string $problem, string $named): void
    {
        if ($problem === 'lock' && (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0))) {
            self::markTestSkipped('chmod 000 does not stop this user reading the file');
        }

        $archive = $this->root . '/backup.zip';
        $archiver = $this->archiver($problem);
        $archiver->setArchive($archive)->setOptions(['exclude_paths' => [], 'exclude_files' => []]);

        try {
            $archiver->compress($this->root . '/site');
            self::fail('compress() should have thrown');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('could not be written', $e->getMessage());
            self::assertStringContainsString($named, $e->getMessage());
        }
    }

    /**
     * An archiver that makes data/state.yaml a problem just before close(): deletes it, or takes
     * away read access (the closest a POSIX test gets to a file locked on Windows). 'delete' and
     * 'lock' do it on the first close only. 'delete-every-time' puts the file back before each
     * listing and deletes it again before each close.
     */
    private function archiver(string $problem)
    {
        $file = $this->root . '/site/data/state.yaml';

        return new class($file, $problem) extends ZipArchiver {
            /** @var int */
            private $closes = 0;

            public function __construct(private string $file, private string $problem)
            {
            }

            protected function getArchiveFiles($rootPath)
            {
                if ($this->problem === 'delete-every-time' && !is_file($this->file)) {
                    file_put_contents($this->file, str_repeat('x', 1000));
                }

                return parent::getArchiveFiles($rootPath);
            }

            protected function closeArchive(ZipArchive $zip): ?string
            {
                if ($this->problem === 'delete-every-time' || $this->closes++ === 0) {
                    if ($this->problem === 'lock') {
                        chmod($this->file, 0);
                    } else {
                        unlink($this->file);
                    }
                }

                return parent::closeArchive($zip);
            }
        };
    }
}
