<?php

/*
 * Shared IIS hosts often deny the site's account a listing of the folders above
 * the site, and PHP's realpath() on Windows needs one, so it returns false for
 * every path in the site while file_exists() still works. Every backup then
 * failed with "Invalid backup location" (grav#4455).
 *
 * These overrides stand in for realpath() where Backups, Folder and ZipArchiver
 * call it unqualified: PHP looks a function up in the calling namespace first.
 */

namespace Grav\Common\Backup {
    function realpath(string $path): string|false
    {
        return \BackupsRealpathFallbackTest::realpath($path);
    }
}

namespace Grav\Common\Filesystem {
    function realpath(string $path): string|false
    {
        return \BackupsRealpathFallbackTest::realpath($path);
    }
}

namespace {
    use Codeception\Util\Fixtures;
    use Grav\Common\Backup\Backups;
    use Grav\Common\Filesystem\Folder;
    use Grav\Common\Grav;

    class BackupsRealpathFallbackTest extends \Codeception\Test\Unit
    {
        /** Whether realpath() fails for everything in the folder that holds the site. */
        public static bool $unlistableParent = false;

        /** @var mixed */
        private $savedProfiles;
        private string $folder;
        private ?string $archive = null;

        public static function realpath(string $path): string|false
        {
            if (self::$unlistableParent && str_starts_with(str_replace('\\', '/', $path), dirname(GRAV_ROOT) . '/')) {
                return false;
            }

            return \realpath($path);
        }

        protected function _before(): void
        {
            $grav = Fixtures::get('grav');
            $grav();

            $this->savedProfiles = Grav::instance()['config']->get('backups.profiles');
            $this->folder = GRAV_ROOT . '/tmp/backup-4455';
            Folder::create($this->folder);
            file_put_contents($this->folder . '/hello.txt', 'hello');
            self::$unlistableParent = true;
        }

        protected function _after(): void
        {
            self::$unlistableParent = false;
            Grav::instance()['config']->set('backups.profiles', $this->savedProfiles);
            Folder::delete($this->folder);
            if ($this->archive && is_file($this->archive)) {
                unlink($this->archive);
            }
        }

        public function testABackupInsideTheSiteRunsWhenRealpathFails(): void
        {
            $this->assertFalse(self::realpath(GRAV_ROOT));

            $this->profile('/tmp/backup-4455');
            $this->archive = Backups::backup();

            $zip = new ZipArchive();
            $this->assertTrue($zip->open($this->archive));
            $this->assertSame('hello', $zip->getFromName('hello.txt'));
            $zip->close();
        }

        /**
         * @return array<string, array{0: string}>
         */
        public static function escapeProvider(): array
        {
            return [
                'parent of the site' => ['/..'],
                'climbs out from a subfolder' => ['/tmp/backup-4455/../../..'],
            ];
        }

        /**
         * @dataProvider escapeProvider
         */
        public function testARootOutsideTheSiteIsStillRefusedWhenRealpathFails(string $root): void
        {
            $this->profile($root);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('outside site root');
            Backups::backup();
        }

        private function profile(string $root): void
        {
            Grav::instance()['config']->set('backups.profiles', [
                ['name' => 'Issue 4455', 'root' => $root, 'exclude_paths' => '', 'exclude_files' => ''],
            ]);
        }
    }
}
