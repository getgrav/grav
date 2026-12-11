<?php

/**
 * @package    Grav\Common\Filesystem
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Filesystem;

use DirectoryIterator;
use Exception;
use FilesystemIterator;
use Grav\Common\Grav;
use Grav\Common\Page\PageIdentity;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use RuntimeException;
use function count;
use function dirname;
use function is_callable;

/**
 * Class Folder
 * @package Grav\Common\Filesystem
 */
abstract class Folder
{
    /** @var array<string,bool> Result of renamesAreReliable() by device */
    private static array $renamesReliable = [];
    /** @var bool|null */
    private static ?bool $renamesReliableOverride = null;
    /** Left in the rename check's folder when renames there can't be trusted. */
    private const RENAMES_UNRELIABLE_MARKER = '.grav-renames-unreliable';

    /**
     * Recursively find the last modified time under given path.
     *
     * @param array $paths
     * @return int
     */
    public static function lastModifiedFolder(array $paths): int
    {
        $last_modified = 0;

        /** @var UniformResourceLocator $locator */
        $locator = Grav::instance()['locator'];
        $flags = RecursiveDirectoryIterator::SKIP_DOTS;

        foreach ($paths as $path) {
            if (!file_exists($path)) {
                return 0;
            }
            if ($locator->isStream($path)) {
                $directory = $locator->getRecursiveIterator($path, $flags);
            } else {
                $directory = new RecursiveDirectoryIterator($path, $flags);
            }
            $filter  = new RecursiveFolderFilterIterator($directory);
            // Step over folders which cannot be opened (no permission, path longer than the system allows).
            $iterator = new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD);

            foreach ($iterator as $dir) {
                $dir_modified = $dir->getMTime();
                if ($dir_modified > $last_modified) {
                    $last_modified = $dir_modified;
                }
            }
        }

        return $last_modified;
    }

    /**
     * Recursively find the last modified time under given path by file.
     *
     * @param array  $paths
     * @param string  $extensions   which files to search for specifically
     * @return int
     */
    public static function lastModifiedFile(array $paths, $extensions = 'md|yaml'): int
    {
        $last_modified = 0;

        /** @var UniformResourceLocator $locator */
        $locator = Grav::instance()['locator'];
        $flags = RecursiveDirectoryIterator::SKIP_DOTS;

        foreach($paths as $path) {
            if (!file_exists($path)) {
                return 0;
            }
            if ($locator->isStream($path)) {
                $directory = $locator->getRecursiveIterator($path, $flags);
            } else {
                $directory = new RecursiveDirectoryIterator($path, $flags);
            }
            // Step over folders which cannot be opened (no permission, path longer than the system allows).
            $recursive = new RecursiveIteratorIterator($directory, RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD);
            // Group the alternatives: without it, 'md|yaml' matched any path containing '.md' or ending in 'yaml'.
            $iterator = new RegexIterator($recursive, '/^.+\.(?:' . $extensions . ')$/i');

            /** @var RecursiveDirectoryIterator $file */
            foreach ($iterator as $file) {
                try {
                    $file_modified = $file->getMTime();
                    if ($file_modified > $last_modified) {
                        $last_modified = $file_modified;
                    }
                } catch (Exception $e) {
                    Grav::instance()['log']->error('Could not process file: ' . $e->getMessage());
                }
            }
        }

        return $last_modified;
    }

    /**
     * Recursively md5 hash all files in a path
     *
     * @param array $paths
     * @return string
     */
    public static function hashAllFiles(array $paths): string
    {
        $files = [];

        foreach ($paths as $path) {
            if (file_exists($path)) {
                $flags = RecursiveDirectoryIterator::SKIP_DOTS;

                /** @var UniformResourceLocator $locator */
                $locator = Grav::instance()['locator'];
                if ($locator->isStream($path)) {
                    $directory = $locator->getRecursiveIterator($path, $flags);
                } else {
                    $directory = new RecursiveDirectoryIterator($path, $flags);
                }

                // Step over folders which cannot be opened (no permission, path longer than the system allows).
                $iterator = new RecursiveIteratorIterator($directory, RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD);

                foreach ($iterator as $file) {
                    try {
                        $files[] = $file->getPathname() . '?'. $file->getMTime();
                    } catch (Exception $e) {
                        Grav::instance()['log']->error('Could not process file: ' . $e->getMessage());
                    }
                }
            }
        }

        return md5(serialize($files));
    }

    /**
     * realpath(), with a fallback for an existing path realpath() cannot resolve.
     *
     * On Windows, PHP's realpath() looks up every folder of the path with
     * FindFirstFileExW(), which needs permission to list the folder above it.
     * Shared IIS hosts commonly deny that for the folders above the site, so
     * realpath() returns false for every path in the site while file_exists()
     * still works (#4455). For such a path the fallback returns it with `.` and
     * `..` resolved lexically and the platform's separators; symlinks stay
     * unresolved. Relative paths and stream URLs get no fallback.
     *
     * @param string $path
     * @return string|false False when the path does not exist.
     */
    public static function realpath(string $path): string|false
    {
        if ($path === '' || str_contains($path, "\0")) {
            return false;
        }

        $real = realpath($path);
        if ($real !== false) {
            return $real;
        }

        // Normalize first: a stream URL is not absolute and never reaches file_exists().
        $normalized = static::normalizeAbsolutePath($path);

        return $normalized !== false && file_exists($normalized) ? $normalized : false;
    }

    /**
     * Resolve `.` and `..` in an absolute path without touching the file system.
     *
     * Returns false for a relative path, a stream URL, or a path whose `..`
     * climbs above its root. On Windows the root is a drive (`D:\`) or a UNC
     * share (`\\server\share`), and either separator is accepted.
     *
     * @param string $path
     * @param string $separator The platform separator, for tests.
     * @return string|false
     */
    public static function normalizeAbsolutePath(string $path, string $separator = DIRECTORY_SEPARATOR): string|false
    {
        if ($separator === '\\') {
            // A backslash is a separator only on Windows; elsewhere it is part of a name.
            $path = str_replace('\\', '/', $path);
            if (preg_match('#^[A-Za-z]:/#', $path)) {
                $root = substr($path, 0, 3);
            } elseif (preg_match('#^//([^/]+)/([^/]+)#', $path, $matches) && !in_array($matches[1], ['.', '..', '?'], true) && !in_array($matches[2], ['.', '..'], true)) {
                $root = $matches[0] . '/';
            } else {
                return false;
            }
        } elseif (str_starts_with($path, '/')) {
            $root = '/';
        } else {
            return false;
        }

        $parts = [];
        foreach (explode('/', substr($path, strlen($root))) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            // Windows drops trailing dots and spaces from a name, so `.. ` would
            // climb a level that this loop doesn't see, and `:` opens a data
            // stream. No real folder name has either, so give up on them.
            if ($separator === '\\' && $part !== '..' && (str_contains($part, ':') || rtrim($part, '. ') !== $part)) {
                return false;
            }
            if ($part === '..') {
                if (!$parts) {
                    return false;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        $normalized = $root . implode('/', $parts);

        return $separator === '\\' ? str_replace('/', '\\', $normalized) : $normalized;
    }

    /**
     * Whether $path is $base or a file or folder inside it. Pass resolved paths
     * (see Folder::realpath()): this only compares strings.
     *
     * The separator after $base keeps a sibling (`site-old` next to `site`) from
     * matching by prefix. On Windows the comparison ignores case, like its file
     * system, and accepts either separator.
     *
     * @param string $path
     * @param string $base
     * @param bool $allowSelf Whether $path equal to $base counts.
     * @param string $separator The platform separator, for tests.
     * @return bool
     */
    public static function isWithin(string $path, string $base, bool $allowSelf = true, string $separator = DIRECTORY_SEPARATOR): bool
    {
        if ($path === '' || $base === '') {
            return false;
        }

        if ($separator === '\\') {
            $path = strtolower(str_replace('\\', '/', $path));
            $base = strtolower(str_replace('\\', '/', $base));
        }
        $path = rtrim($path, '/');
        $base = rtrim($base, '/');

        if ($path === $base) {
            return $allowSelf;
        }

        return str_starts_with($path, $base . '/');
    }

    /**
     * Get relative path between target and base path. If path isn't relative, return full path.
     *
     * @param string $path
     * @param string $base
     * @return string
     */
    public static function getRelativePath($path, $base = GRAV_ROOT)
    {
        if ($base) {
            $base = preg_replace('![\\\/]+!', '/', $base);
            $path = preg_replace('![\\\/]+!', '/', $path);
            if (str_starts_with((string) $path, (string) $base)) {
                $path = ltrim(substr((string) $path, strlen((string) $base)), '/');
            }
        }

        return $path;
    }

    /**
     * Get relative path between target and base path. If path isn't relative, return full path.
     *
     * @param  string  $path
     * @param  string  $base
     * @return string
     */
    public static function getRelativePathDotDot($path, $base)
    {
        // Normalize paths.
        $base = preg_replace('![\\\/]+!', '/', $base);
        $path = preg_replace('![\\\/]+!', '/', $path);

        if ($path === $base) {
            return '';
        }

        $baseParts = explode('/', ltrim((string) $base, '/'));
        $pathParts = explode('/', ltrim((string) $path, '/'));

        array_pop($baseParts);
        $lastPart = array_pop($pathParts);
        foreach ($baseParts as $i => $directory) {
            if (isset($pathParts[$i]) && $pathParts[$i] === $directory) {
                unset($baseParts[$i], $pathParts[$i]);
            } else {
                break;
            }
        }
        $pathParts[] = $lastPart;
        $path = str_repeat('../', count($baseParts)) . implode('/', $pathParts);

        return '' === $path
        || str_starts_with($path, '/')
        || false !== ($colonPos = strpos($path, ':')) && ($colonPos < ($slashPos = strpos($path, '/')) || false === $slashPos)
            ? "./$path" : $path;
    }

    /**
     * Shift first directory out of the path.
     *
     * @param string $path
     * @return string|null
     */
    public static function shift(&$path)
    {
        $parts = explode('/', trim($path, '/'), 2);
        $result = array_shift($parts);
        $path = array_shift($parts);

        return $result ?: null;
    }

    /**
     * Return recursive list of all files and directories under given path.
     *
     * @param  string            $path
     * @param  array             $params
     * @return array
     * @throws RuntimeException
     */
    public static function all($path, array $params = [])
    {
        if (!$path) {
            throw new RuntimeException("Path doesn't exist.");
        }
        if (!file_exists($path)) {
            return [];
        }

        $compare = isset($params['compare']) ? 'get' . $params['compare'] : null;
        $pattern = $params['pattern'] ?? null;
        $filters = $params['filters'] ?? null;
        $recursive = $params['recursive'] ?? true;
        $levels = $params['levels'] ?? -1;
        $key = isset($params['key']) ? 'get' . $params['key'] : null;
        $value = 'get' . ($params['value'] ?? ($recursive ? 'SubPathname' : 'Filename'));
        $folders = $params['folders'] ?? true;
        $files = $params['files'] ?? true;

        /** @var UniformResourceLocator $locator */
        $locator = Grav::instance()['locator'];
        if ($recursive) {
            $flags = RecursiveDirectoryIterator::SKIP_DOTS + FilesystemIterator::UNIX_PATHS
                + FilesystemIterator::CURRENT_AS_SELF + FilesystemIterator::FOLLOW_SYMLINKS;
            if ($locator->isStream($path)) {
                $directory = $locator->getRecursiveIterator($path, $flags);
            } else {
                $directory = new RecursiveDirectoryIterator($path, $flags);
            }
            $iterator = new RecursiveIteratorIterator($directory, RecursiveIteratorIterator::SELF_FIRST);
            $iterator->setMaxDepth(max($levels, -1));
        } else {
            if ($locator->isStream($path)) {
                $iterator = $locator->getIterator($path);
            } else {
                $iterator = new FilesystemIterator($path);
            }
        }

        $results = [];

        /** @var RecursiveDirectoryIterator $file */
        foreach ($iterator as $file) {
            // Ignore hidden files.
            if (str_starts_with($file->getFilename(), '.') && $file->isFile()) {
                continue;
            }
            if (!$folders && $file->isDir()) {
                continue;
            }
            if (!$files && $file->isFile()) {
                continue;
            }
            if ($compare && $pattern && !preg_match($pattern, (string) $file->{$compare}())) {
                continue;
            }
            $fileKey = $key ? $file->{$key}() : null;
            $filePath = $file->{$value}();
            if ($filters) {
                if (isset($filters['key'])) {
                    $pre = !empty($filters['pre-key']) ? $filters['pre-key'] : '';
                    $fileKey = $pre . preg_replace($filters['key'], '', (string) $fileKey);
                }
                if (isset($filters['value'])) {
                    $filter = $filters['value'];
                    if (is_callable($filter)) {
                        $filePath = $filter($file);
                    } else {
                        $filePath = preg_replace($filter, '', (string) $filePath);
                    }
                }
            }

            if ($fileKey !== null) {
                $results[$fileKey] = $filePath;
            } else {
                $results[] = $filePath;
            }
        }

        return $results;
    }

    /**
     * Recursively copy directory in filesystem.
     *
     * @param  string $source
     * @param  string $target
     * @param  string|null $ignore  Ignore files matching pattern (regular expression).
     * @return void
     * @throws RuntimeException
     */
    public static function copy($source, $target, $ignore = null)
    {
        $source = rtrim($source, '\\/');
        $target = rtrim($target, '\\/');

        if (!is_dir($source)) {
            throw new RuntimeException('Cannot copy non-existing folder.');
        }

        // Make sure that path to the target exists before copying.
        self::create($target);

        $success = true;

        // Go through all sub-directories and copy everything.
        $files = self::all($source);
        foreach ($files as $file) {
            if ($ignore && preg_match($ignore, (string) $file)) {
                continue;
            }
            $src = $source .'/'. $file;
            $dst = $target .'/'. $file;

            if (is_dir($src)) {
                // Create current directory (if it doesn't exist).
                if (!is_dir($dst)) {
                    $success &= @mkdir($dst, 0777, true);
                }
            } else {
                // Or copy current file.
                $success &= @copy($src, $dst);
            }
        }

        if (!$success) {
            $error = error_get_last();
            throw new RuntimeException($error['message'] ?? 'Unknown error');
        }

        // Make sure that the change will be detected when caching.
        @touch(dirname($target));
    }

    /**
     * Move directory in filesystem.
     *
     * @param  string $source
     * @param  string $target
     * @return void
     * @throws RuntimeException
     */
    public static function move($source, $target)
    {
        if (!file_exists($source) || !is_dir($source)) {
            // Rename fails if source folder does not exist.
            throw new RuntimeException('Cannot move non-existing folder.');
        }

        // Don't do anything if the source is the same as the new target
        if ($source === $target) {
            return;
        }

        if (str_starts_with($target, $source . '/')) {
            throw new RuntimeException('Cannot move folder to itself');
        }

        if (file_exists($target)) {
            // Rename fails if target folder exists.
            throw new RuntimeException('Cannot move files to existing folder/file.');
        }

        // Make sure that path to the target exists before moving.
        self::create(dirname($target));

        // Silence warnings (chmod failed etc). Skipped where a renamed folder's subfolders end up
        // at stale paths (#4457): the copy below gives the same result there.
        if (self::renamesAreReliable(dirname($source))) {
            @rename($source, $target);
        }

        // Rename function can fail while still succeeding, so let's check if the folder exists.
        if (is_dir($source)) {
            // Rename doesn't support moving folders across filesystems. Use copy instead.
            self::copy($source, $target);
            // The copy leaves hidden files behind. A moved page keeps its id.
            PageIdentity::copyIds($source, $target);
            self::delete($source);
        }

        // Make sure that the change will be detected when caching.
        @touch(dirname($source));
        @touch(dirname($target));
        @touch($target);
    }

    /**
     * Whether folders on the filesystem that holds $dir can be renamed safely.
     *
     * VirtualBox shared folders (vboxsf) remember the host path of every folder they have opened,
     * and a rename updates only the renamed folder's own path, not those of the folders inside it.
     * Afterwards those subfolders can't be opened at the new location, and at the old location they
     * show whatever now lives there, so deleting the old location deletes files that were moved
     * away (getgrav/grav#4457). Rather than keep a list of filesystems that do this, the sequence is
     * tried once per filesystem in a scratch folder: two folders whose subfolders have been listed
     * and read are swapped with two renames, and both are read back through their new paths.
     *
     * @param string $dir An existing folder on the filesystem to check.
     * @return bool True when renames can be trusted, and when the check can't run here (a rename
     *              that fails outright is handled where it happens).
     */
    public static function renamesAreReliable(string $dir): bool
    {
        if (self::$renamesReliableOverride !== null) {
            return self::$renamesReliableOverride;
        }

        $stat = @stat($dir);
        if ($stat === false) {
            return true;
        }
        $key = (string) $stat['dev'];
        if (isset(self::$renamesReliable[$key])) {
            return self::$renamesReliable[$key];
        }

        // A filesystem found unreliable is remembered beside the check, so later requests and CLI
        // runs neither check again nor leave another scratch folder behind. Only that answer is
        // kept: if it ever outlives the filesystem, folders are copied instead of renamed.
        $base = self::renameProbeBase($dir, $stat['dev']);
        $marker = $base . '/' . self::RENAMES_UNRELIABLE_MARKER;
        if (is_file($marker)) {
            return self::$renamesReliable[$key] = false;
        }

        $reliable = self::probeRenames($base);
        if (!$reliable) {
            @file_put_contents($marker, date('c') . "\n");
        }

        return self::$renamesReliable[$key] = $reliable;
    }

    /**
     * Force the answer of renamesAreReliable(), or pass null to test the filesystem again.
     *
     * @internal For tests.
     * @param bool|null $reliable
     * @return void
     */
    public static function setRenamesReliable(?bool $reliable): void
    {
        self::$renamesReliableOverride = $reliable;
        self::$renamesReliable = [];
    }

    /**
     * Where to run the rename check for a folder on device $dev: the site's tmp/ folder when it is
     * on the same filesystem, since a folder the check can't remove is harmless there, else $dir.
     *
     * @param string $dir
     * @param int $dev
     * @return string
     */
    private static function renameProbeBase(string $dir, int $dev): string
    {
        if (defined('GRAV_ROOT')) {
            $tmp = GRAV_ROOT . '/tmp';
            $stat = @stat($tmp);
            if ($stat !== false && $stat['dev'] === $dev && is_dir($tmp) && is_writable($tmp)) {
                return $tmp;
            }
        }

        return $dir;
    }

    /**
     * @param string $base
     * @return bool
     */
    private static function probeRenames(string $base): bool
    {
        // Where the check reproduces the stale paths, its folder can't be removed right away.
        // Clear what earlier checks left, except folders under an hour old that another process
        // may still be using.
        foreach (glob($base . '/.grav-rename-check-*', GLOB_ONLYDIR | GLOB_NOSORT) ?: [] as $old) {
            $mtime = @filemtime($old);
            if ($mtime !== false && $mtime < time() - 3600) {
                try {
                    self::delete($old);
                } catch (\Throwable) {
                }
            }
        }

        $probe = $base . '/.grav-rename-check-' . uniqid('', false);
        try {
            if (!@mkdir($probe . '/a/sub', 0775, true) || !@mkdir($probe . '/b/sub', 0775, true)
                || @file_put_contents($probe . '/a/sub/file', 'a') === false
                || @file_put_contents($probe . '/b/sub/file', 'b') === false
                || @file_put_contents($probe . '/b/sub/only-b', 'b') === false
            ) {
                return true;
            }

            // Open every folder and read the files, as installing or editing them would.
            foreach (['a', 'a/sub', 'b', 'b/sub'] as $folder) {
                @scandir($probe . '/' . $folder);
            }
            @file_get_contents($probe . '/a/sub/file');
            @file_get_contents($probe . '/b/sub/file');

            if (!@rename($probe . '/a', $probe . '/old') || !@rename($probe . '/b', $probe . '/a')) {
                return true;
            }
            clearstatcache(true);

            return @file_get_contents($probe . '/a/sub/file') === 'b'
                && is_file($probe . '/a/sub/only-b')
                && @file_get_contents($probe . '/old/sub/file') === 'a'
                && !file_exists($probe . '/old/sub/only-b');
        } finally {
            try {
                self::delete($probe);
            } catch (\Throwable) {
                // Only the scratch folder is left behind.
            }
        }
    }

    /**
     * Recursively delete directory from filesystem.
     *
     * @param  string $target
     * @param  bool   $include_target
     * @return bool
     * @throws RuntimeException
     */
    public static function delete($target, $include_target = true)
    {
        if (!is_dir($target)) {
            return false;
        }

        $failure = null;
        // Grav's own error handler (Debugger::deprecatedErrorHandler) swallows warnings,
        // which leaves error_get_last() empty, so the failure message lost its reason
        // ("Permission denied") and the fallback became "Unknown error". Let PHP record them.
        set_error_handler(static function () {
            return false;
        });
        try {
            $success = self::doDelete($target, $include_target, $failure);
        } finally {
            restore_error_handler();
        }

        if (!$success) {
            // Prefer the precise reason captured at the first failing path
            // (which file/dir, the OS error, and any owner/process mismatch).
            // Fall back to the last PHP error, then to a generic message.
            if (null !== $failure) {
                throw new RuntimeException($failure);
            }

            $error = error_get_last();

            throw new RuntimeException($error['message'] ?? 'Unknown error');
        }

        // Make sure that the change will be detected when caching.
        if ($include_target) {
            @touch(dirname($target));
        } else {
            @touch($target);
        }

        return $success;
    }

    /**
     * @param  string  $folder
     * @return void
     * @throws RuntimeException
     */
    public static function mkdir($folder)
    {
        self::create($folder);
    }

    /**
     * @param  string  $folder
     * @return void
     * @throws RuntimeException
     */
    public static function create($folder)
    {
        // Silence error for open_basedir; should fail in mkdir instead.
        if (@is_dir($folder)) {
            return;
        }

        $success = @mkdir($folder, 0777, true);

        if (!$success) {
            // Take yet another look, make sure that the folder doesn't exist.
            clearstatcache(true, $folder);
            if (!@is_dir($folder)) {
                throw new RuntimeException(sprintf('Unable to create directory: %s', $folder));
            }
        }
    }

    /**
     * Recursive copy of one directory to another
     *
     * @param string $src
     * @param string $dest
     * @return bool
     * @throws RuntimeException
     */
    public static function rcopy($src, $dest, $preservePermissions = false)
    {

        // If the src is not a directory do a simple file copy
        if (!is_dir($src)) {
            copy($src, $dest);
            if ($preservePermissions) {
                $perm = @fileperms($src);
                if ($perm !== false) {
                    @chmod($dest, $perm & 0777);
                }
                $mtime = @filemtime($src);
                if ($mtime !== false) {
                    @touch($dest, $mtime);
                }
            }
            return true;
        }

        // If the destination directory does not exist create it
        if (!is_dir($dest)) {
            static::create($dest);
        }

        if ($preservePermissions) {
            $perm = @fileperms($src);
            if ($perm !== false) {
                @chmod($dest, $perm & 0777);
            }
        }

        // Open the source directory to read in files
        $i = new DirectoryIterator($src);
        foreach ($i as $f) {
            if ($f->isFile()) {
                $target = "{$dest}/" . $f->getFilename();
                copy($f->getRealPath(), $target);
                if ($preservePermissions) {
                    $perm = @fileperms($f->getRealPath());
                    if ($perm !== false) {
                        @chmod($target, $perm & 0777);
                    }
                    $mtime = @filemtime($f->getRealPath());
                    if ($mtime !== false) {
                        @touch($target, $mtime);
                    }
                }
            } else {
                if (!$f->isDot() && $f->isDir()) {
                    static::rcopy($f->getRealPath(), "{$dest}/{$f}", $preservePermissions);
                }
            }
        }
        return true;
    }

    /**
     * Does a directory contain children
     *
     * @param string $directory
     * @return int|false
     */
    public static function countChildren($directory)
    {
        if (!is_dir($directory)) {
            return false;
        }
        $directories = glob($directory . '/*', GLOB_ONLYDIR);

        return $directories ? count($directories) : false;
    }

    /**
     * @param  string $folder
     * @param  bool   $include_target
     * @return bool
     * @internal
     */
    protected static function doDelete($folder, $include_target = true, &$failure = null)
    {
        // Special case for symbolic links.
        if ($include_target && is_link($folder)) {
            if (!@unlink($folder)) {
                $failure = $failure ?? self::deleteFailure('remove symlink', $folder);
                return false;
            }
            return true;
        }

        $success = true;

        // Go through all items in filesystem and recursively remove everything. A folder that
        // can't be listed is reported by the rmdir below, not with a warning of its own (#4457).
        $files = @scandir($folder, SCANDIR_SORT_NONE);
        $files = $files ? array_diff($files, ['.', '..']) : [];
        foreach ($files as $file) {
            $path = "{$folder}/{$file}";
            if (is_dir($path)) {
                // Recurse; keep the first failure but carry on so the report
                // reflects the real culprit rather than the parent rmdir that
                // only fails because the directory is left non-empty.
                if (!self::doDelete($path, true, $failure)) {
                    $success = false;
                }
            } elseif (!@unlink($path)) {
                $failure = $failure ?? self::deleteFailure('delete file', $path);
                $success = false;
            }
        }

        if ($include_target && !@rmdir($folder)) {
            $failure = $failure ?? self::deleteFailure('remove directory', $folder);
            $success = false;
        }

        return $success;
    }

    /**
     * Build a descriptive failure message for a path that could not be deleted.
     *
     * Captures the OS error PHP recorded for the (suppressed) unlink/rmdir, plus
     * any owner/process-user mismatch — the usual cause of "works from Admin,
     * fails from CLI", where the web server owns files the CLI user cannot touch.
     *
     * @param  string $action
     * @param  string $path
     * @return string
     * @internal
     */
    private static function deleteFailure($action, $path)
    {
        $message = sprintf('Unable to %s: %s', $action, $path);

        $error = error_get_last();
        $reason = $error['message'] ?? null;
        if (null !== $reason) {
            // Strip the "rmdir(/path): " / "unlink(/path): " prefix PHP prepends,
            // leaving just the OS reason (e.g. "Permission denied").
            if (($pos = strpos($reason, '): ')) !== false) {
                $reason = substr($reason, $pos + 3);
            }
            $message .= ' (' . trim($reason) . ')';
        }

        // Ownership only explains a refused permission. Other errors ("Text file busy" from a
        // VirtualBox shared folder, which shows every file as root's) would get a false hint (#4457).
        $owner = null === $reason || preg_match('/permission denied|operation not permitted/i', $reason)
            ? self::ownershipHint($path)
            : '';
        if ('' !== $owner) {
            $message .= ' ' . $owner;
        }

        return $message;
    }

    /**
     * Describe an owner/process-user mismatch for a path, when POSIX info is
     * available. Returns an empty string when ownership cannot be determined
     * (e.g. Windows) or the process already owns the path.
     *
     * @param  string $path
     * @return string
     * @internal
     */
    private static function ownershipHint($path)
    {
        if (!function_exists('posix_geteuid') || !function_exists('posix_getpwuid')) {
            return '';
        }

        $fileOwner = @fileowner($path);
        $procUid = @posix_geteuid();
        if ($fileOwner === false || $procUid === false || $fileOwner === $procUid) {
            return '';
        }

        $fileUser = @posix_getpwuid($fileOwner);
        $procUser = @posix_getpwuid($procUid);
        $fileName = $fileUser['name'] ?? (string) $fileOwner;
        $procName = $procUser['name'] ?? (string) $procUid;

        return sprintf(
            '[owned by "%s", but this process runs as "%s" — likely a permission/ownership mismatch]',
            $fileName,
            $procName
        );
    }
}
