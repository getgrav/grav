<?php

use Codeception\Util\Fixtures;
use Grav\Common\Filesystem\Folder;
use Grav\Common\GPM\Installer;

/**
 * Some shared-folder filesystems (VirtualBox's vboxsf from the Guest Additions) keep the host
 * path of every folder they have opened and only update the path of the folder that is renamed,
 * not the folders inside it. A plugin update swapped folders with two renames and then deleted
 * the replaced copy, which on vboxsf deleted the new plugin's files (getgrav/grav#4457). Where
 * Folder::renamesAreReliable() says renames can't be trusted, the update copies over the
 * installed copy instead. These tests can't mount vboxsf, so they force that answer.
 */
class InstallerSwapSafetyTest extends \PHPUnit\Framework\TestCase
{
    private string $root;
    private string $plugins;
    private string $plugin;

    protected function setUp(): void
    {
        $grav = Fixtures::get('grav');
        $grav();

        $this->root = sys_get_temp_dir() . '/grav-swap-safety-' . bin2hex(random_bytes(6));
        $this->plugins = $this->root . '/user/plugins';
        $this->plugin = $this->plugins . '/login';
        $this->makePlugin($this->plugin, 'old');
        file_put_contents($this->plugin . '/dropped.php', 'old');
        @unlink(GRAV_ROOT . '/.upgrading');
    }

    protected function tearDown(): void
    {
        Folder::setRenamesReliable(null);
        Folder::delete($this->root);
        @unlink(GRAV_ROOT . '/.upgrading');
    }

    public function testWhereRenamesCantBeTrustedTheNewFilesAreCopiedOverTheInstalledCopy(): void
    {
        Folder::setRenamesReliable(false);
        $inode = fileinode($this->plugin);
        $package = $this->makePlugin($this->root . '/package', 'new');

        self::assertTrue(Installer::moveInstall($package, $this->plugin));

        self::assertSame($inode, fileinode($this->plugin), 'the installed folder is updated in place, never renamed');
        self::assertSame('new', file_get_contents($this->plugin . '/login.php'));
        self::assertSame('new', file_get_contents($this->plugin . '/classes/Class59.php'));
        self::assertSame('new', file_get_contents($this->plugin . '/vendor/lib/src/File59.php'));
        self::assertFileDoesNotExist($this->plugin . '/dropped.php', 'files the new version dropped are removed');
        self::assertSame(['login'], $this->entries($this->plugins), 'no staging folder is left behind');
        self::assertFileDoesNotExist(GRAV_ROOT . '/.upgrading');
    }

    public function testWhereRenamesWorkTheInstalledCopyIsSwappedOut(): void
    {
        Folder::setRenamesReliable(true);
        $inode = fileinode($this->plugin);

        self::assertTrue(Installer::moveInstall($this->makePlugin($this->root . '/package', 'new'), $this->plugin));

        self::assertNotSame($inode, fileinode($this->plugin), 'the new copy is renamed into place');
        self::assertSame('new', file_get_contents($this->plugin . '/classes/Class59.php'));
        self::assertFileDoesNotExist($this->plugin . '/dropped.php');
        self::assertSame(['login'], $this->entries($this->plugins), 'the replaced copy and the staging folder are gone');
        self::assertFileDoesNotExist(GRAV_ROOT . '/.upgrading');
    }

    public function testFolderMoveCopiesWhereRenamesCantBeTrusted(): void
    {
        Folder::setRenamesReliable(false);
        $package = $this->makePlugin($this->root . '/package', 'new');
        $inode = fileinode($package . '/classes/Class59.php');

        Folder::move($package, $this->root . '/moved');

        self::assertDirectoryDoesNotExist($package);
        self::assertSame('new', file_get_contents($this->root . '/moved/classes/Class59.php'));
        self::assertNotSame($inode, fileinode($this->root . '/moved/classes/Class59.php'), 'the files were copied, not renamed');
    }

    public function testRenamesAreReliableHereAndTheCheckCleansUp(): void
    {
        Folder::setRenamesReliable(null);

        self::assertTrue(Folder::renamesAreReliable($this->plugins));
        self::assertSame(['login'], $this->entries($this->plugins), 'no scratch folder is left beside the plugins');
        self::assertSame([], glob(GRAV_ROOT . '/tmp/.grav-rename-check-*') ?: [], 'no scratch folder is left in tmp/');
    }

    private function makePlugin(string $path, string $content): string
    {
        foreach (['classes', 'vendor/composer', 'vendor/lib/src', 'templates/partials'] as $dir) {
            mkdir($path . '/' . $dir, 0700, true);
        }
        for ($i = 0; $i < 60; $i++) {
            file_put_contents("{$path}/vendor/lib/src/File{$i}.php", $content);
            file_put_contents("{$path}/classes/Class{$i}.php", $content);
            file_put_contents("{$path}/templates/partials/t{$i}.html.twig", $content);
        }
        file_put_contents($path . '/login.php', $content);
        file_put_contents($path . '/vendor/autoload.php', $content);

        return $path;
    }

    /**
     * @return string[]
     */
    private function entries(string $dir): array
    {
        $entries = array_values(array_diff(scandir($dir), ['.', '..']));
        sort($entries);

        return $entries;
    }
}
