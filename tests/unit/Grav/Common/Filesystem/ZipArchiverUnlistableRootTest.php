<?php

use Codeception\Util\Fixtures;
use Grav\Common\Backup\Backups;
use Grav\Common\Filesystem\Folder;
use Grav\Common\Filesystem\ZipArchiver;

/**
 * On shared IIS hosts PHP can open every folder inside the site but not the site folder itself:
 * opendir() on Windows calls realpath() first, which needs a listing of the folder above the site.
 * A full-site backup (root `/`) then failed with "Access is denied" while a `user://` backup
 * worked (grav#4455). A folder with mode 0311 behaves the same way here: it can't be listed, but
 * its children can be opened by name.
 */
class ZipArchiverUnlistableRootTest extends \Codeception\Test\Unit
{
    /** @var string */
    private $root;
    /** @var string */
    private $site;

    protected function _before(): void
    {
        $grav = Fixtures::get('grav');
        $grav();
        $this->root = sys_get_temp_dir() . '/grav-zip-unlistable-' . bin2hex(random_bytes(4));
        $this->site = $this->root . '/site';
        Folder::create($this->site . '/user/pages/01.home');
        Folder::create($this->site . '/cache/twig');
        file_put_contents($this->site . '/index.php', '<?php');
        file_put_contents($this->site . '/user/pages/01.home/default.md', 'home');
        file_put_contents($this->site . '/cache/twig/compiled.php', 'cache');
        file_put_contents($this->site . '/google1234.html', 'verify');
        chmod($this->site, 0311);

        if (@scandir($this->site) !== false) {
            chmod($this->site, 0755);
            self::markTestSkipped('This user can list a folder without read permission (running as root?).');
        }
    }

    protected function _after(): void
    {
        @chmod($this->site, 0755);
        Folder::delete($this->root);
    }

    public function testUnlistableRootIsArchivedFromTheEntriesGiven(): void
    {
        $archive = $this->root . '/backup.zip';
        (new ZipArchiver())->setArchive($archive)->setOptions([
            'exclude_paths' => ['/cache'],
            'exclude_files' => [],
            'root_entries' => ['index.php', 'user', 'cache', 'missing.txt', '../site/index.php', 'user/pages'],
        ])->compress($this->site);

        $names = $this->names($archive);
        self::assertContains('index.php', $names);
        self::assertContains('user/pages/01.home/default.md', $names);
        self::assertNotContains('cache/twig/compiled.php', $names, 'exclude_paths still applies to the entries given');
        self::assertNotContains('google1234.html', $names, 'a file nobody named cannot be found');
        foreach ($names as $name) {
            self::assertStringNotContainsString('..', $name);
        }
    }

    public function testUnlistableRootIsListedThroughAFolderInside(): void
    {
        // On the reporter's Windows host "<root>/system/.." lists the site folder although the
        // site folder's own path can't be opened. A 0311 folder can't be listed either way here,
        // so the listing through the child folder is stood in for.
        $archiver = new class extends ZipArchiver {
            /** @var string[] */
            public $tried = [];

            protected function listThroughChild(string $rootPath, array $names): ?array
            {
                foreach ($names as $name) {
                    if (is_dir($rootPath . '/' . $name)) {
                        $this->tried[] = $name;
                        return ['index.php', 'user', 'cache', 'google1234.html'];
                    }
                }

                return null;
            }
        };
        $archive = $this->root . '/backup.zip';
        $archiver->setArchive($archive)->setOptions([
            'exclude_paths' => ['/cache'],
            'exclude_files' => [],
            'root_entries' => ['missing', 'user', 'index.php'],
        ])->compress($this->site);

        $names = $this->names($archive);
        self::assertSame(['user'], $archiver->tried);
        self::assertContains('google1234.html', $names, 'a file nobody named is archived when the listing works');
        self::assertContains('index.php', $names);
        self::assertContains('user/pages/01.home/default.md', $names);
        self::assertNotContains('cache/twig/compiled.php', $names);
    }

    public function testListThroughChildReadsTheParentOfAFolderInside(): void
    {
        chmod($this->site, 0755);
        $archiver = new class extends ZipArchiver {
            public function list(string $rootPath, array $names): ?array
            {
                return $this->listThroughChild($rootPath, $names);
            }
        };

        $listing = $archiver->list($this->site, ['missing', 'index.php', '../site', 'user']);
        self::assertNotNull($listing);
        sort($listing);
        self::assertSame(['cache', 'google1234.html', 'index.php', 'user'], $listing);
        self::assertNull($archiver->list($this->site, ['missing', 'index.php']), 'files and missing names are not folders to list through');
    }

    public function testUnlistableRootWithoutEntriesStillFails(): void
    {
        $this->expectException(UnexpectedValueException::class);
        (new ZipArchiver())->setArchive($this->root . '/backup.zip')->setOptions([
            'exclude_paths' => [],
            'exclude_files' => [],
        ])->compress($this->site);
    }

    public function testBackupsKnowsTheTopLevelOfAGravSite(): void
    {
        $entries = Backups::getRootEntries();
        foreach (['user', 'system', 'vendor', 'bin', 'assets', 'index.php', '.htaccess', 'web.config', 'robots.txt', 'composer.json'] as $entry) {
            self::assertContains($entry, $entries);
        }
    }

    /**
     * @return string[]
     */
    private function names(string $archive): array
    {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive));
        $names = [];
        for ($i = 0; $i < $zip->count(); $i++) {
            $names[] = rtrim((string) $zip->getNameIndex($i), '/');
        }
        $zip->close();

        return $names;
    }
}
