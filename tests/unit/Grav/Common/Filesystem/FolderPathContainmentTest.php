<?php

use Grav\Common\Filesystem\Folder;

/**
 * Folder::normalizeAbsolutePath() and Folder::isWithin() decide whether a path
 * is inside the site when realpath() cannot run (grav#4455). Windows behavior is
 * tested here through the separator argument.
 */
class FolderPathContainmentTest extends \Codeception\Test\Unit
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string|false}>
     */
    public static function normalizeProvider(): array
    {
        return [
            'unix plain' => ['/var/www/site', '/', '/var/www/site'],
            'unix dots' => ['/var/www/site/./user/../', '/', '/var/www/site'],
            'unix root' => ['/', '/', '/'],
            'unix climbs above root' => ['/var/../..', '/', false],
            'unix relative' => ['var/www', '/', false],
            'unix stream url' => ['ftp://host/x', '/', false],
            'unix backslash is a name' => ['/var/www/site\\..', '/', '/var/www/site\\..'],
            'windows forward slashes' => ['D:/inetpub/webs/site', '\\', 'D:\\inetpub\\webs\\site'],
            'windows dots' => ['D:\\inetpub\\webs\\site\\user\\..\\..\\other', '\\', 'D:\\inetpub\\webs\\other'],
            'windows drive root' => ['D:/', '\\', 'D:\\'],
            'windows climbs above drive' => ['D:/inetpub/../..', '\\', false],
            'windows drive relative' => ['D:inetpub', '\\', false],
            'windows rooted without drive' => ['/inetpub', '\\', false],
            'windows unc' => ['\\\\nas\\webs\\site\\.\\user', '\\', '\\\\nas\\webs\\site\\user'],
            'windows unc climbs above share' => ['\\\\nas\\webs\\site\\..\\..', '\\', false],
            'windows device path' => ['\\\\?\\D:\\inetpub', '\\', false],
            'windows dot dot space' => ['D:\\inetpub\\webs\\site\\.. ', '\\', false],
            'windows trailing dots' => ['D:\\inetpub\\webs\\site\\...', '\\', false],
            'windows data stream' => ['D:\\inetpub\\webs\\site::$INDEX_ALLOCATION', '\\', false],
        ];
    }

    /**
     * @dataProvider normalizeProvider
     */
    public function testNormalizeAbsolutePath(string $path, string $separator, string|false $expected): void
    {
        $this->assertSame($expected, Folder::normalizeAbsolutePath($path, $separator));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: bool}>
     */
    public static function withinProvider(): array
    {
        return [
            'unix self' => ['/var/www/site', '/var/www/site', '/', true],
            'unix child' => ['/var/www/site/user', '/var/www/site/', '/', true],
            'unix sibling prefix' => ['/var/www/site-evil', '/var/www/site', '/', false],
            'unix parent' => ['/var/www', '/var/www/site', '/', false],
            'unix is case sensitive' => ['/var/www/Site/user', '/var/www/site', '/', false],
            'windows mixed separators' => ['D:\\inetpub\\webs\\site\\user', 'D:/inetpub/webs/site', '\\', true],
            'windows ignores case' => ['d:\\INETPUB\\webs\\site\\user', 'D:\\inetpub\\webs\\site', '\\', true],
            'windows sibling prefix' => ['D:\\inetpub\\webs\\site-evil', 'D:\\inetpub\\webs\\site', '\\', false],
        ];
    }

    /**
     * @dataProvider withinProvider
     */
    public function testIsWithin(string $path, string $base, string $separator, bool $expected): void
    {
        $this->assertSame($expected, Folder::isWithin($path, $base, true, $separator));
    }

    public function testRealpathFallbackOnlyForExistingPaths(): void
    {
        $this->assertFalse(Folder::realpath(GRAV_ROOT . '/does-not-exist-4455'));
        $this->assertFalse(Folder::realpath("/tmp\0"));
        $this->assertSame(realpath(GRAV_ROOT), Folder::realpath(GRAV_ROOT . '/system/..'));
    }
}
