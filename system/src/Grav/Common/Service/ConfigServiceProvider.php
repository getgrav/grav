<?php

/**
 * @package    Grav\Common\Service
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Service;

use DirectoryIterator;
use Grav\Common\File\CompiledMarkdownFile;
use Grav\Common\Config\CompiledBase;
use Grav\Common\Config\CompiledBlueprints;
use Grav\Common\Config\CompiledConfig;
use Grav\Common\Config\CompiledLanguages;
use Grav\Common\Config\Config;
use Grav\Common\Config\ConfigFileFinder;
use Grav\Common\Config\Setup;
use Grav\Common\Language\Language;
use Grav\Framework\Mime\MimeTypes;
use Pimple\Container;
use Pimple\ServiceProviderInterface;
use RocketTheme\Toolbox\File\YamlFile;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use Throwable;
use function function_exists;

/**
 * Class ConfigServiceProvider
 * @package Grav\Common\Service
 */
class ConfigServiceProvider implements ServiceProviderInterface
{
    /** @var int|null Live system.cache.check.interval value, known once config has been loaded. */
    protected static $checkInterval = null;

    /** @var array<string,array{file:string,cache:array}> File lists loaded before config was available. */
    protected static $loadedFileLists = [];

    /** @var \WeakMap<Container,list<callable>>|null Deferred language loaders registered before $container['languages'] is resolved. */
    protected static $deferredLanguageLoaders;

    /** @var \WeakMap<Container,string[]>|null Theme stream paths scanned when compiling config per container. */
    protected static $compiledThemePaths;

    /**
     * @param Container $container
     * @return void
     */
    public function register(Container $container)
    {
        $container['setup'] = function ($c) {
            $setup = new Setup($c);
            $setup->init();

            return $setup;
        };

        $container['blueprints'] = fn($c) => static::blueprints($c);

        $container['config'] = function ($c) {
            $config = static::load($c);

            // After configuration has been loaded, we can disable YAML compatibility if strict mode has been enabled.
            if (!$config->get('system.strict_mode.yaml_compat', true)) {
                YamlFile::globalSettings(['compat' => false, 'native' => true]);
            }
            CompiledMarkdownFile::$nativeYaml = (bool) $config->get('system.pages.frontmatter.native_yaml', false);

            // The file lists used to build the configuration are validated before the
            // configuration itself is available, so the staleness tolerance they use is
            // snapshotted into their cache files here, once the live value is known.
            static::syncCheckInterval((int)$config->get('system.cache.check.interval', 0));

            return $config;
        };

        $container['mime'] = function ($c) {
            /** @var Config $config */
            $config = $c['config'];
            $mimes = $config->get('mime.types', []);
            foreach ($config->get('media.types', []) as $ext => $media) {
                if (!empty($media['mime'])) {
                    $mimes[$ext] = array_unique(array_merge([$media['mime']], $mimes[$ext] ?? []));
                }
            }

            return MimeTypes::createFromMimes($mimes);
        };

        $container['languages'] = fn($c) => static::languages($c);

        $container['language'] = fn($c) => new Language($c);
    }

    /**
     * @param Container $container
     * @return mixed
     */
    public static function blueprints(Container $container)
    {
        /** Setup $setup */
        $setup = $container['setup'];

        /** @var UniformResourceLocator $locator */
        $locator = $container['locator'];

        $cache = $locator->findResource('cache://compiled/blueprints', true, true);

        // Try to load cached file list to avoid filesystem scanning on every request
        $files = static::loadCachedFileList($locator, $cache, 'blueprints', $setup->cacheKey());

        if ($files === null) {
            // Cache miss - scan filesystem for blueprint files
            $files = [];
            $paths = $locator->findResources('blueprints://config');
            $files += (new ConfigFileFinder)->locateFiles($paths);
            $paths = $locator->findResources('plugins://');
            $files += (new ConfigFileFinder)->setBase('plugins')->locateInFolders($paths, 'blueprints');
            $paths = $locator->findResources('themes://');
            $files += (new ConfigFileFinder)->setBase('themes')->locateInFolders($paths, 'blueprints');

            // Save file list cache for next request
            static::saveCachedFileList($locator, $cache, 'blueprints', $setup->cacheKey(), $files);

            // Also invalidate the compiled blueprints cache to force rebuild
            $masterBlueprints = "{$cache}/master-{$setup->cacheKey()}.php";
            if (file_exists($masterBlueprints)) {
                @unlink($masterBlueprints);
            }
        }

        $blueprints = new CompiledBlueprints($cache, $files, GRAV_ROOT);

        return $blueprints->name("master-{$setup->cacheKey()}")->load();
    }

    /**
     * @param Container $container
     * @return Config
     */
    public static function load(Container $container)
    {
        /** Setup $setup */
        $setup = $container['setup'];

        /** @var UniformResourceLocator $locator */
        $locator = $container['locator'];

        $cache = $locator->findResource('cache://compiled/config', true, true);

        // Try to load cached file list to avoid filesystem scanning on every request
        $checksum = null;
        $files = static::loadCachedFileList($locator, $cache, 'config', $setup->cacheKey(), $checksum);
        $needsSave = false;

        if ($files === null) {
            // Cache miss - scan filesystem for config files
            $files = [];
            $paths = $locator->findResources('config://');
            $files += (new ConfigFileFinder)->locateFiles($paths);
            $paths = $locator->findResources('plugins://');
            $files += (new ConfigFileFinder)->setBase('plugins')->locateInFolders($paths);
            $paths = $locator->findResources('themes://');
            static::$compiledThemePaths ??= new \WeakMap();
            static::$compiledThemePaths[$container] = $paths;
            $files += (new ConfigFileFinder)->setBase('themes')->locateInFolders($paths);

            // Also invalidate the compiled config cache to force rebuild
            $masterConfig = "{$cache}/master-{$setup->cacheKey()}.php";
            if (file_exists($masterConfig)) {
                @unlink($masterConfig);
            }
            $needsSave = true;
        } else {
            static::$compiledThemePaths ??= new \WeakMap();
            static::$compiledThemePaths[$container] = $locator->findResources('themes://');
        }

        $compiled = new CompiledConfig($cache, $files, GRAV_ROOT);
        $compiled->setBlueprints(fn() => $container['blueprints']);
        $compiled->setScopedBlueprints(true);
        if ($checksum !== null) {
            $compiled->setChecksum($checksum);
        }

        $config = $compiled->name("master-{$setup->cacheKey()}")->load();
        $config->environment = $setup->environment;

        // Save file list once the live check_interval is known, avoiding a second write in syncCheckInterval().
        if ($needsSave) {
            static::$checkInterval = (int)$config->get('system.cache.check.interval', 0);
            static::saveCachedFileList($locator, $cache, 'config', $setup->cacheKey(), $files, (string)$compiled->checksum());
        }

        return $config;
    }

    /**
     * @param Container $container
     * @return mixed
     */
    public static function languages(Container $container)
    {
        /** @var Setup $setup */
        $setup = $container['setup'];

        /** @var Config $config */
        $config = $container['config'];

        /** @var UniformResourceLocator $locator */
        $locator = $container['locator'];

        $cache = $locator->findResource('cache://compiled/languages', true, true);
        $files = [];

        // Process languages only if enabled in configuration.
        $checksum = null;
        $needsSave = false;
        if ($config->get('system.languages.translations', true)) {
            // Try to load cached file list to avoid filesystem scanning on every request
            $files = static::loadCachedFileList($locator, $cache, 'languages', $setup->cacheKey(), $checksum);

            if ($files === null) {
                // Cache miss - scan filesystem for language files
                $files = [];
                $paths = $locator->findResources('languages://');
                $files += (new ConfigFileFinder)->locateFiles($paths);
                $paths = $locator->findResources('plugins://');
                $files += (new ConfigFileFinder)->setBase('plugins')->locateInFolders($paths, 'languages');
                $paths = static::pluginFolderPaths($paths, 'languages');
                $files += (new ConfigFileFinder)->locateFiles($paths);

                $needsSave = true;
            }
        }

        $languages = new CompiledLanguages($cache, $files, GRAV_ROOT);
        if ($needsSave) {
            // Save file list with the checksum computed directly by CompiledLanguages (no hardcoded version).
            static::saveCachedFileList($locator, $cache, 'languages', $setup->cacheKey(), $files, (string)$languages->checksum());

            // Also invalidate the compiled languages cache to force rebuild
            $masterLanguages = "{$cache}/master-{$setup->cacheKey()}.php";
            if (file_exists($masterLanguages)) {
                @unlink($masterLanguages);
            }
        } elseif ($checksum !== null) {
            $languages->setChecksum($checksum);
        }

        $object = $languages->name("master-{$setup->cacheKey()}")->load();

        if (static::$deferredLanguageLoaders !== null && isset(static::$deferredLanguageLoaders[$container])) {
            $loaders = static::$deferredLanguageLoaders[$container];
            unset(static::$deferredLanguageLoaders[$container]);
            foreach ($loaders as $loader) {
                $loader($object);
            }
        }

        return $object;
    }

    /**
     * Register a callback to run when `$container['languages']` is resolved, so theme
     * language files do not eagerly force CompiledLanguages to boot on requests that
     * never translate anything.
     *
     * @param Container $container
     * @param callable $loader
     * @return void
     */
    public static function addDeferredLanguageLoader(Container $container, callable $loader): void
    {
        static::$deferredLanguageLoaders ??= new \WeakMap();
        $loaders = static::$deferredLanguageLoaders[$container] ?? [];
        $loaders[] = $loader;
        static::$deferredLanguageLoaders[$container] = $loaders;
    }

    /**
     * Check whether the current `themes://` stream paths match those already compiled into `$container['config']`.
     *
     * @param Container $container
     * @param array $currentPaths
     * @return bool
     */
    public static function hasCompiledThemePaths(Container $container, array $currentPaths): bool
    {
        return static::$compiledThemePaths !== null
            && isset(static::$compiledThemePaths[$container])
            && static::$compiledThemePaths[$container] === $currentPaths;
    }

    /**
     * Find specific paths in plugins
     *
     * @param array $plugins
     * @param string $folder_path
     * @return array
     */
    protected static function pluginFolderPaths($plugins, $folder_path)
    {
        $paths = [];

        foreach ($plugins as $path) {
            $iterator = new DirectoryIterator($path);

            /** @var DirectoryIterator $directory */
            foreach ($iterator as $directory) {
                if (!$directory->isDir() || $directory->isDot()) {
                    continue;
                }

                // Path to the languages folder
                $lang_path = $directory->getPathName() . '/' . $folder_path;

                // If this folder exists, add it to the list of paths
                if (file_exists($lang_path)) {
                    $paths []= $lang_path;
                }
            }
        }
        return $paths;
    }

    /**
     * Load cached file list if still valid (based on directory and file mtimes).
     *
     * @param UniformResourceLocator $locator
     * @param string $cacheDir
     * @param string $type
     * @param string $environment
     * @return array|null Returns cached files array or null if cache is invalid
     */
    protected static function loadCachedFileList(UniformResourceLocator $locator, string $cacheDir, string $type, string $environment, ?string &$checksum = null): ?array
    {
        $cacheFile = "{$cacheDir}/filelist-{$type}-{$environment}.php";

        if (!file_exists($cacheFile)) {
            return null;
        }

        $cache = include $cacheFile;

        if (!is_array($cache) || !isset($cache['directories'], $cache['files'])) {
            return null;
        }

        static::$loadedFileLists[$type] = ['file' => $cacheFile, 'cache' => $cache];

        // Skip the mtime sweeps while the last successful validation (tracked by the cache
        // file's own mtime) is within the configured staleness tolerance. The live config
        // value isn't available while config itself is being built, so the value snapshotted
        // into the cache file is used until then.
        $interval = static::$checkInterval ?? (int)($cache['check_interval'] ?? 0);
        if ($interval > 0) {
            $age = time() - (int)@filemtime($cacheFile);
            if ($age >= 0 && $age < $interval) {
                $checksum = is_string($cache['checksum'] ?? null) ? $cache['checksum'] : null;

                return $cache['files'];
            }
        }

        // Validate cache by checking directory mtimes
        foreach ($cache['directories'] as $dir => $mtime) {
            // Check if directory still exists and mtime hasn't changed
            $currentMtime = @filemtime($dir);
            if ($currentMtime === false || $currentMtime !== $mtime) {
                return null;
            }
        }

        // Validate cache by checking individual file mtimes
        if (isset($cache['file_mtimes'])) {
            foreach ($cache['file_mtimes'] as $file => $mtime) {
                $currentMtime = @filemtime($file);
                if ($currentMtime === false || $currentMtime !== $mtime) {
                    return null;
                }
            }
        }

        // Start a new freshness window from this successful validation.
        if ($interval > 0) {
            @touch($cacheFile);
        }

        $checksum = is_string($cache['checksum'] ?? null) ? $cache['checksum'] : null;

        return $cache['files'];
    }

    /**
     * Save file list to cache with directory and file mtimes for validation.
     *
     * @param UniformResourceLocator $locator
     * @param string $cacheDir
     * @param string $type
     * @param string $environment
     * @param array $files
     * @return void
     */
    protected static function saveCachedFileList(UniformResourceLocator $locator, string $cacheDir, string $type, string $environment, array $files, ?string $checksum = null): void
    {
        // Collect all directories that were scanned based on type
        $directories = [];

        // Collect mtimes for all individual config files
        $fileMtimes = [];
        foreach ($files as $group) {
            foreach ($group as $item) {
                if (isset($item['file'])) {
                    $filePath = GRAV_ROOT . '/' . $item['file'];
                    if (file_exists($filePath)) {
                        $fileMtimes[$filePath] = filemtime($filePath);
                    }
                }
            }
        }

        // Type-specific base directories
        if ($type === 'config') {
            $basePaths = $locator->findResources('config://');
            foreach ($basePaths as $path) {
                if (is_dir($path)) {
                    $directories[$path] = filemtime($path);
                    // Also track config subdirectories for granular invalidation (e.g., plugins/, themes/)
                    $iterator = new DirectoryIterator($path);
                    foreach ($iterator as $dir) {
                        if ($dir->isDir() && !$dir->isDot()) {
                            $directories[$dir->getPathname()] = $dir->getMTime();
                        }
                    }
                }
            }
        } elseif ($type === 'blueprints') {
            $basePaths = $locator->findResources('blueprints://config');
            foreach ($basePaths as $path) {
                if (is_dir($path)) {
                    $directories[$path] = filemtime($path);
                }
            }
        } elseif ($type === 'languages') {
            $basePaths = $locator->findResources('languages://');
            foreach ($basePaths as $path) {
                if (is_dir($path)) {
                    $directories[$path] = filemtime($path);
                }
            }
        }

        // Get plugin directories (used by all types)
        $pluginPaths = $locator->findResources('plugins://');
        foreach ($pluginPaths as $path) {
            if (is_dir($path)) {
                $directories[$path] = filemtime($path);
                // Also track individual plugin directories for granular invalidation
                $iterator = new DirectoryIterator($path);
                foreach ($iterator as $dir) {
                    if ($dir->isDir() && !$dir->isDot()) {
                        $directories[$dir->getPathname()] = $dir->getMTime();
                    }
                }
            }
        }

        // Get theme directories (used by config and blueprints)
        if ($type !== 'languages') {
            $themePaths = $locator->findResources('themes://');
            foreach ($themePaths as $path) {
                if (is_dir($path)) {
                    $directories[$path] = filemtime($path);
                    // Also track individual theme directories
                    $iterator = new DirectoryIterator($path);
                    foreach ($iterator as $dir) {
                        if ($dir->isDir() && !$dir->isDot()) {
                            $directories[$dir->getPathname()] = $dir->getMTime();
                        }
                    }
                }
            }
        }

        $cache = [
            '@class' => static::class,
            'type' => $type,
            'environment' => $environment,
            'timestamp' => time(),
            'check_interval' => static::$checkInterval ?? 0,
            'checksum' => $checksum,
            'directories' => $directories,
            'file_mtimes' => $fileMtimes,
            'files' => $files,
        ];

        $cacheFile = "{$cacheDir}/filelist-{$type}-{$environment}.php";

        // Ensure cache directory exists
        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
            CompiledBase::logCacheWriteFailure($cacheFile, 'directory could not be created');

            return;
        }

        // The file list is a cache and can always be rebuilt by rescanning. If it
        // cannot be written, serve the request uncached rather than taking the
        // whole site down, and do not record it as loaded so that nothing tries
        // to rewrite it later in the request. (#4260)
        if (static::writeFileListCache($cacheFile, $cache)) {
            static::$loadedFileLists[$type] = ['file' => $cacheFile, 'cache' => $cache];
        }
    }

    /**
     * Atomically write a compact PHP file list cache and invalidate OPcache.
     *
     * @param string $cacheFile
     * @param array $cache
     * @return bool
     */
    protected static function writeFileListCache(string $cacheFile, array $cache): bool
    {
        $tmp = null;
        try {
            $raw = "<?php\nreturn " . CompiledBase::encodeCompiled($cache) . ";\n";
            do {
                $tmp = $cacheFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
            } while (file_exists($tmp));

            if (@file_put_contents($tmp, $raw) === false || @rename($tmp, $cacheFile) === false) {
                throw new \RuntimeException('Failed to save file ' . $cacheFile);
            }

            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($cacheFile, true);
            }

            return true;
        } catch (Throwable $e) {
            if ($tmp !== null) {
                @unlink($tmp);
            }
            CompiledBase::logCacheWriteFailure($cacheFile, $e->getMessage());

            return false;
        }
    }

    /**
     * Update the staleness tolerance snapshotted into already-loaded file list caches
     * once the live configuration value is known.
     *
     * @param int $interval
     * @return void
     */
    protected static function syncCheckInterval(int $interval): void
    {
        static::$checkInterval = $interval;

        foreach (static::$loadedFileLists as $type => $info) {
            $cache = $info['cache'];
            if ((int)($cache['check_interval'] ?? 0) !== $interval) {
                $cache['check_interval'] = $interval;

                // Same cache, same window, same reasoning as saveCachedFileList().
                if (static::writeFileListCache($info['file'], $cache)) {
                    static::$loadedFileLists[$type]['cache'] = $cache;
                }
            }
        }
    }
}
