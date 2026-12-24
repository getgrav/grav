<?php

/**
 * @package    Grav\Common\Filesystem
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Filesystem;

use ArrayIterator;
use FilesystemIterator;
use Grav\Common\Grav;
use Grav\Common\Utils;
use RecursiveDirectoryIterator;
use RecursiveIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use UnexpectedValueException;
use function function_exists;

/**
 * Class Archiver
 * @package Grav\Common\Filesystem
 */
abstract class Archiver
{
    /** @var array */
    protected $options = [
        'exclude_files' => ['.DS_Store'],
        'exclude_paths' => [],
        // Names in the source folder to archive when the folder itself can't be listed (#4455).
        'root_entries' => [],
    ];

    /** @var string[]|null Entries archived in place of a listing of the source folder, if any */
    protected $unlistedRootEntries;

    /** @var string */
    protected $archive_file;

    /**
     * @param string $compression
     * @return ZipArchiver
     */
    public static function create($compression)
    {
        if ($compression === 'zip') {
            return new ZipArchiver();
        }

        return new ZipArchiver();
    }

    /**
     * @param string $archive_file
     * @return $this
     */
    public function setArchive($archive_file)
    {
        $this->archive_file = $archive_file;

        return $this;
    }

    /**
     * @param array $options
     * @return $this
     */
    public function setOptions($options)
    {
        // Set infinite PHP execution time if possible.
        if (Utils::functionExists('set_time_limit')) {
            @set_time_limit(0);
        }

        $this->options = $options + $this->options;

        return $this;
    }

    /**
     * @param string $folder
     * @param callable|null $status
     * @return $this
     */
    abstract public function compress($folder, ?callable $status = null);

    /**
     * @param string $destination
     * @param callable|null $status
     * @return $this
     */
    abstract public function extract($destination, ?callable $status = null);

    /**
     * @param array $folders
     * @param callable|null $status
     * @return $this
     */
    abstract public function addEmptyFolders($folders, ?callable $status = null);

    /**
     * @param string $rootPath
     * @return RecursiveIteratorIterator
     */
    protected function getArchiveFiles($rootPath)
    {
        $exclude_paths = $this->options['exclude_paths'];
        $exclude_files = $this->options['exclude_files'];
        $flags = RecursiveDirectoryIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS | FilesystemIterator::UNIX_PATHS;
        try {
            $dirItr = new RecursiveDirectoryIterator($rootPath, $flags);
        } catch (UnexpectedValueException $e) {
            $entries = $this->options['root_entries'] ?? [];
            if (!$entries) {
                throw $e;
            }
            // A folder inside it can still list it ("<root>/system/.."), giving every entry. Only
            // when that fails too is the archive limited to the names given.
            $listing = $this->listThroughChild($rootPath, $entries);
            $dirItr = $this->getRootEntriesIterator($rootPath, $listing ?? $entries, $flags, $listing === null);
        }
        $filterItr = new RecursiveDirectoryFilterIterator($dirItr, $rootPath, $exclude_paths, $exclude_files);
        $files     = new RecursiveIteratorIterator($filterItr, RecursiveIteratorIterator::SELF_FIRST);

        return $files;
    }

    /**
     * The names in $rootPath, read through one of the folders inside it ("<root>/system/..").
     *
     * On Windows, opendir() calls realpath() first, and that needs a listing of the folder ABOVE
     * the one being opened. Shared IIS hosts deny the site's account that listing, so the site
     * folder can't be opened by its own path, but the same folder reached as "<child>/.." can
     * (confirmed on the reporter's host, #4455).
     *
     * @param string $rootPath
     * @param string[] $names Names in $rootPath to try as the child folder.
     * @return string[]|null The names in $rootPath, or null if no child folder could list it.
     */
    protected function listThroughChild(string $rootPath, array $names): ?array
    {
        foreach ($names as $name) {
            $name = (string) $name;
            if (!$this->isPlainName($name) || !is_dir($rootPath . '/' . $name)) {
                continue;
            }
            $listing = @scandir($rootPath . '/' . $name . '/..');
            if (is_array($listing)) {
                return array_values(array_diff($listing, ['.', '..']));
            }
        }

        return null;
    }

    /**
     * Stand-in for a listing of $rootPath, built from names that are opened one by one, for when
     * the folder can't be opened by its own path (see listThroughChild()).
     *
     * @param string $rootPath
     * @param string[] $names Plain names in $rootPath; anything with a separator or `..` is ignored.
     * @param int $flags RecursiveDirectoryIterator flags for the folders found.
     * @param bool $partial True when $names is a guess rather than a listing: anything in $rootPath
     *                      that isn't named is left out, and the warning logged says so.
     * @return RecursiveIterator
     */
    protected function getRootEntriesIterator(string $rootPath, array $names, int $flags, bool $partial = true): RecursiveIterator
    {
        $files = [];
        foreach (array_unique($names) as $name) {
            $name = (string) $name;
            if (!$this->isPlainName($name)) {
                continue;
            }
            $path = $rootPath . '/' . $name;
            if (file_exists($path)) {
                $files[$path] = new SplFileInfo($path);
            }
        }

        if ($partial && $this->unlistedRootEntries === null) {
            $this->unlistedRootEntries = array_map(static fn (SplFileInfo $file): string => $file->getFilename(), array_values($files));
            Grav::instance()['log']->warning(sprintf(
                'Archiver: %s cannot be listed, so only these entries in it were archived: %s. Any other file or folder directly in it is missing from %s.',
                $rootPath,
                implode(', ', $this->unlistedRootEntries) ?: 'none',
                $this->archive_file
            ));
        }

        return new class($files, $flags) extends ArrayIterator implements RecursiveIterator {
            public function __construct(array $files, private int $flags)
            {
                parent::__construct($files);
            }

            public function hasChildren(): bool
            {
                return $this->current()->isDir();
            }

            public function getChildren(): RecursiveDirectoryIterator
            {
                return new RecursiveDirectoryIterator($this->current()->getPathname(), $this->flags);
            }
        };
    }

    /**
     * @param string $name
     * @return bool True for a single name inside a folder: no separator, drive or `..`.
     */
    private function isPlainName(string $name): bool
    {
        return $name !== '' && $name !== '.' && $name !== '..' && strpbrk($name, '/\\:') === false;
    }
}
