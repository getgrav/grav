<?php

use Codeception\Util\Fixtures;
use Grav\Common\Filesystem\Folder;
use Grav\Common\GPM\Installer;

/**
 * On a VirtualBox shared folder the rename check reproduces stale paths it then can't remove,
 * and temporary folders under tmp/ can refuse to go ("Text file busy"). Neither may print
 * warnings, pile up a scratch folder per run, or fail an install that already succeeded
 * (getgrav/grav#4457). vboxsf can't be mounted here, so the failures are made with permissions.
 */
class FolderTempCleanupTest extends \PHPUnit\Framework\TestCase
{
    private string $root;
    private string $tmp;
    /** @var string[] */
    private array $locked = [];

    protected function setUp(): void
    {
        $grav = Fixtures::get('grav');
        $grav();

        $this->root = sys_get_temp_dir() . '/grav-temp-cleanup-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700, true);
        $this->tmp = GRAV_ROOT . '/tmp';
        Folder::create($this->tmp);
        @unlink($this->tmp . '/.grav-renames-unreliable');
        Folder::setRenamesReliable(null);
    }

    protected function tearDown(): void
    {
        foreach ($this->locked as $dir) {
            @chmod($dir, 0700);
        }
        foreach (array_merge(glob($this->tmp . '/.grav-rename-check-*') ?: [], [$this->root]) as $dir) {
            Folder::delete($dir);
        }
        @unlink($this->tmp . '/.grav-renames-unreliable');
        Folder::setRenamesReliable(null);
    }

    public function testDeletingAFolderThatCantBeListedThrowsWithoutAWarning(): void
    {
        $this->skipIfPermissionsAreBypassed();
        mkdir($this->root . '/probe/a/sub', 0700, true);
        file_put_contents($this->root . '/probe/a/sub/file', 'b');
        $this->lock($this->root . '/probe/a/sub', 0000);

        $log = $this->root . '/php-errors.log';
        $saved = [ini_set('log_errors', '1'), ini_set('display_errors', '0'), ini_set('error_log', $log)];
        try {
            Folder::delete($this->root . '/probe');
            self::fail('The folder should not have been deleted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('/probe/a/sub', $e->getMessage(), 'the failure names the folder');
        } finally {
            ini_set('log_errors', (string) $saved[0]);
            ini_set('display_errors', (string) $saved[1]);
            ini_set('error_log', (string) $saved[2]);
        }

        self::assertStringNotContainsString('scandir', is_file($log) ? (string) file_get_contents($log) : '', 'no PHP warning on top of the exception');
    }

    /**
     * @dataProvider ownershipHintProvider
     */
    public function testOwnershipHintOnlyExplainsRefusedPermissions(string $reason, bool $hinted): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() === 0 || @fileowner('/') !== 0) {
            self::markTestSkipped('Needs POSIX, a non-root process and a root-owned /.');
        }

        set_error_handler(static fn () => false);
        @trigger_error('rmdir(/): ' . $reason, E_USER_WARNING);
        restore_error_handler();
        $method = new ReflectionMethod(Folder::class, 'deleteFailure');
        $method->setAccessible(true);
        $message = $method->invoke(null, 'remove directory', '/');

        self::assertStringContainsString('(' . $reason . ')', $message);
        self::assertSame($hinted, str_contains($message, 'owned by "'), $message);
    }

    public static function ownershipHintProvider(): array
    {
        return [
            'permission denied' => ['Permission denied', true],
            'operation not permitted' => ['Operation not permitted', true],
            'text file busy (vboxsf)' => ['Text file busy', false],
            'directory not empty' => ['Directory not empty', false],
        ];
    }

    public function testAFilesystemFoundUnreliableIsNotCheckedAgain(): void
    {
        file_put_contents($this->tmp . '/.grav-renames-unreliable', 'x');

        self::assertFalse(Folder::renamesAreReliable($this->tmp), 'the remembered answer is used');
        self::assertSame([], glob($this->tmp . '/.grav-rename-check-*') ?: [], 'no new scratch folder');
    }

    public function testTheCheckClearsOldScratchFoldersButNotRecentOnes(): void
    {
        mkdir($this->tmp . '/.grav-rename-check-old/a/sub', 0775, true);
        touch($this->tmp . '/.grav-rename-check-old', time() - 7200);
        mkdir($this->tmp . '/.grav-rename-check-recent/a', 0775, true);

        self::assertTrue(Folder::renamesAreReliable($this->tmp));
        self::assertDirectoryDoesNotExist($this->tmp . '/.grav-rename-check-old');
        self::assertDirectoryExists($this->tmp . '/.grav-rename-check-recent', 'another process may still be using it');
        self::assertFileDoesNotExist($this->tmp . '/.grav-renames-unreliable', 'a reliable answer is not written down');
    }

    public function testATemporaryFolderThatCantBeRemovedDoesNotFailTheInstall(): void
    {
        $this->skipIfPermissionsAreBypassed();
        Folder::setRenamesReliable(true);
        $site = $this->root . '/site';
        foreach (['bin', 'system/config', 'user/plugins'] as $dir) {
            mkdir($site . '/' . $dir, 0700, true);
        }
        file_put_contents($site . '/index.php', '<?php');
        file_put_contents($site . '/system/config/system.yaml', '');

        // The package's installer leaves a folder in its tmp/Grav-* staging folder that can't be removed.
        $class = 'Cleanup' . bin2hex(random_bytes(4)) . 'Install';
        $slug = strtolower(substr($class, 0, -7));
        $zip = new ZipArchive();
        $zip->open($this->root . '/package.zip', ZipArchive::CREATE);
        $zip->addFromString("grav-plugin-{$slug}/{$slug}.php", '<?php');
        $zip->addFromString("grav-plugin-{$slug}/install.php", "<?php class {$class} { public static function preInstall() {
            \$stuck = dirname(__DIR__) . '/stuck';
            mkdir(\$stuck . '/sub', 0700, true);
            file_put_contents(\$stuck . '/sub/file', 'x');
            chmod(\$stuck, 0500);
            \$GLOBALS['grav_4457_stuck'] = \$stuck;
            return true;
        } }");
        $zip->close();

        $result = Installer::install($this->root . '/package.zip', $site, ['install_path' => "user/plugins/{$slug}"]);

        $stuck = $GLOBALS['grav_4457_stuck'] ?? null;
        if ($stuck) {
            $this->locked[] = $stuck;
            $this->locked[] = dirname($stuck);
        }
        self::assertTrue($result, (string) Installer::lastErrorMsg());
        self::assertFileExists($site . "/user/plugins/{$slug}/{$slug}.php");
        self::assertNotNull($stuck);
        self::assertDirectoryExists($stuck, 'the folder that could not be removed is left in tmp/');

        @chmod($stuck, 0700);
        Folder::delete(dirname($stuck));
    }

    private function lock(string $dir, int $mode): void
    {
        chmod($dir, $mode);
        $this->locked[] = $dir;
    }

    private function skipIfPermissionsAreBypassed(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('The test process can bypass filesystem permissions.');
        }
    }
}
