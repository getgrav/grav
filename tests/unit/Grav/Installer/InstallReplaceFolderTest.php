<?php

use Grav\Common\Filesystem\Folder;
use Grav\Installer\Install;

class InstallReplaceFolderTest extends \PHPUnit\Framework\TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/grav-replace-folder-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/package/bin', 0700, true);
        mkdir($this->root . '/site/bin', 0700, true);
        foreach (['gpm', 'grav', 'plugin'] as $name) {
            file_put_contents($this->root . '/package/bin/' . $name, 'new ' . $name);
            file_put_contents($this->root . '/site/bin/' . $name, 'old ' . $name);
        }
    }

    protected function tearDown(): void
    {
        Folder::delete($this->root);
    }

    public function testReplacesEveryFileInPlaceWithoutLeavingTempFiles(): void
    {
        $failed = $this->replace(null);

        self::assertSame([], $failed);
        self::assertSame(['gpm', 'grav', 'plugin'], $this->entries());
        self::assertSame('new gpm', file_get_contents($this->root . '/site/bin/gpm'));
    }

    public function testRemovesFilesThePackageDroppedButNeverTheRunningScript(): void
    {
        file_put_contents($this->root . '/site/bin/old-tool', 'stale');
        file_put_contents($this->root . '/site/bin/gpm-upgrade-test', 'running');

        $this->replace(realpath($this->root . '/site/bin/gpm-upgrade-test'));

        self::assertSame(['gpm', 'gpm-upgrade-test', 'grav', 'plugin'], $this->entries());
    }

    public function testReplacesTheRunningScriptWhenThePackageShipsIt(): void
    {
        $this->replace(realpath($this->root . '/site/bin/gpm'));

        self::assertSame('new gpm', file_get_contents($this->root . '/site/bin/gpm'));
    }

    public function testCreatesTheFolderWhenTheSiteHasNone(): void
    {
        Folder::delete($this->root . '/site/bin');

        self::assertSame([], $this->replace(null));
        self::assertSame(['gpm', 'grav', 'plugin'], $this->entries());
    }

    private function replace(?string $running): array
    {
        $method = new \ReflectionMethod(Install::class, 'replaceFolder');
        $method->setAccessible(true);

        return $method->invoke(null, $this->root . '/package/bin', $this->root . '/site/bin', $running);
    }

    private function entries(): array
    {
        $entries = array_values(array_diff(scandir($this->root . '/site/bin'), ['.', '..']));
        sort($entries);

        return $entries;
    }
}
