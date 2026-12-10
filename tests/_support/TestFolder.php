<?php

use Grav\Common\Filesystem\Folder;

/**
 * Deletes a folder a test made, and nothing else.
 *
 * tearDown() runs even when setUp() stopped before it set the test's folder. A teardown like
 * `Folder::delete(GRAV_ROOT . '/' . $this->folder)` then gets GRAV_ROOT itself and deletes the
 * whole checkout. This helper only deletes a folder that exists and sits below tmp/,
 * tests/_output/ or the system temp folder, never one of those folders itself. A folder that
 * was never set or doesn't exist is skipped; any other folder is refused with an exception.
 *
 * The class is loaded from Codeception's support folder. Run the tests any other way and the
 * teardown fails with "class not found", which deletes nothing.
 */
final class TestFolder
{
    /**
     * @param string|null $path absolute, or relative to GRAV_ROOT
     */
    public static function delete(?string $path): void
    {
        if (null === $path || '' === trim($path)) {
            return;
        }

        $absolute = $path[0] === '/' || preg_match('#^[A-Za-z]:[\\\\/]#', $path) ? $path : GRAV_ROOT . '/' . $path;
        if (!is_dir($absolute)) {
            return;
        }

        $target = realpath($absolute);
        if (false === $target || !self::isTestFolder($target)) {
            throw new LogicException(sprintf('Refusing to delete "%s": a test may only delete a folder below tmp/, tests/_output/ or the system temp folder.', $path));
        }

        Folder::delete($target);
    }

    private static function isTestFolder(string $target): bool
    {
        $root = realpath(GRAV_ROOT);
        if (false === $root) {
            return false;
        }

        // Never GRAV_ROOT or a folder that holds it, even when the checkout itself lives in a temp folder.
        if ($target === $root || str_starts_with($root . DIRECTORY_SEPARATOR, $target . DIRECTORY_SEPARATOR)) {
            return false;
        }

        foreach ([GRAV_ROOT . '/tmp', GRAV_ROOT . '/tests/_output', sys_get_temp_dir()] as $base) {
            $base = realpath($base);
            if (false !== $base && str_starts_with($target, $base . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }
}
