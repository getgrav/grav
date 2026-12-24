<?php

/**
 * @package    Grav\Common
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common;

use DirectoryIterator;
use Doctrine\Common\Cache\CacheProvider;
use Exception;
use Grav\Common\Config\Config;
use Grav\Common\Filesystem\Folder;
use Grav\Common\Scheduler\Scheduler;
use Grav\Common\Cache\SymfonyCacheProvider;
use LogicException;
use Psr\SimpleCache\CacheInterface;
use RocketTheme\Toolbox\Event\Event;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\MemcachedAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Throwable;
use function dirname;
use function extension_loaded;
use function function_exists;
use function in_array;
use function is_array;

/**
 * The GravCache object is used throughout Grav to store and retrieve cached data.
 * It uses Symfony cache pools (while exposing the historic Doctrine cache API for backward compatibility) and supports a variety of caching mechanisms. Those include:
 *
 * APCu
 * RedisCache
 * MemCached
 * FileSystem
 */
class Cache extends Getters
{
    /** @var string Cache key. */
    protected $key;

    /** @var string Cache key of the entries which are the same for every host name. */
    protected $shared_key;

    /** @var int */
    protected $lifetime;

    /** @var int */
    protected $now;

    /** @var Config $config */
    protected $config;

    /** @var AdapterInterface */
    protected $adapter;

    /** @var CacheProvider */
    protected $driver;

    /** @var CacheProvider|null */
    protected $shared_driver;

    /** @var array<string,\Redis|\Memcached> Connected clients shared by every adapter of this request, keyed by driver + settings. */
    protected $clients = [];

    /** @var CacheInterface */
    protected $simpleCache;

    /** @var string */
    protected $driver_name;

    /** @var string */
    protected $driver_setting;

    /** @var bool */
    protected $enabled;

    /** @var string */
    protected $cache_dir;

    /** @var string[] Paths the last purgeOldCache() run could not delete, with the reason. */
    protected $purge_failures = [];

    protected static $standard_remove = [
        'cache://twig/',
        'cache://doctrine/',
        'cache://grav/',
        'cache://compiled/',
        'cache://clockwork/',
        'cache://validated-',
        'cache://images',
        'asset://',
    ];

    protected static $standard_remove_no_images = [
        'cache://twig/',
        'cache://doctrine/',
        'cache://grav/',
        'cache://compiled/',
        'cache://clockwork/',
        'cache://validated-',
        'asset://',
    ];

    protected static $all_remove = [
        'cache://',
        'asset://',
        'tmp://'
    ];

    protected static $assets_remove = [
        'asset://'
    ];

    protected static $images_remove = [
        'cache://images'
    ];

    protected static $cache_remove = [
        'cache://'
    ];

    protected static $tmp_remove = [
        'tmp://'
    ];

    /**
     * Constructor
     *
     * @param Grav $grav
     */
    public function __construct(Grav $grav)
    {
        $this->init($grav);
    }

    /**
     * Initialization that sets a base key and the driver based on configuration settings
     *
     * @param  Grav $grav
     * @return void
     */
    public function init(Grav $grav)
    {
        $this->config = $grav['config'];
        $this->now = time();

        if (null === $this->enabled) {
            $this->enabled = (bool)$this->config->get('system.cache.enabled');
        }

        /** @var Uri $uri */
        $uri = $grav['uri'];

        $prefix = $this->config->get('system.cache.prefix');
        $uniqueness = substr(md5($uri->rootUrl(true) . $this->config->key() . GRAV_VERSION), 2, 8);

        // Shared data uses the root path and configuration checksum; rendered
        // content keeps the full root URL and configuration compilation key.
        $shared = substr(md5($uri->rootUrl(false) . $this->config->checksum() . GRAV_VERSION), 2, 8);

        // Cache key allows us to invalidate all cache on configuration changes.
        $this->key = ($prefix ?: 'g') . '-' . $uniqueness;
        $this->shared_key = ($prefix ?: 'g') . '-' . $shared;
        $this->cache_dir = $grav['locator']->findResource('cache://grav/' . $shared, true, true);
        $this->driver_setting = $this->config->get('system.cache.driver');
        $this->adapter = $this->getCacheAdapter();
        $this->driver = $this->getCacheDriver($this->adapter);
        $this->shared_driver = null;

        /** @var EventDispatcher $dispatcher */
        $dispatcher = Grav::instance()['events'];
        $dispatcher->addListener('onSchedulerInitialized', $this->onSchedulerInitialized(...));
    }

    /**
     * @return CacheInterface
     */
    public function getSimpleCache()
    {
        if (null === $this->simpleCache) {
            $this->simpleCache = new Psr16Cache($this->adapter);
        }

        return $this->simpleCache;
    }

    /**
     * Deletes old cache files based on age
     *
     * @return int
     */
    public function purgeOldCache()
    {
        // Get the max age for cache files from config (default 30 days)
        $max_age_days = $this->config->get('system.cache.purge_max_age_days', 30);
        $max_age_seconds = $max_age_days * 86400; // Convert days to seconds
        $now = time();
        $count = 0;
        $this->purge_failures = [];
        
        // First, clean up old orphaned cache directories (not the current one)
        $cache_dir = dirname($this->cache_dir);
        $current = Utils::basename($this->cache_dir);
        
        foreach (new DirectoryIterator($cache_dir) as $file) {
            $dir = $file->getBasename();
            if ($dir === $current || $file->isDot() || $file->isFile()) {
                continue;
            }
            
            // Check if directory is old and empty or very old (90+ days)
            $dir_age = $now - $file->getMTime();
            if ($dir_age > 7776000) { // 90 days
                // One folder we cannot delete must not stop the rest of the purge.
                try {
                    Folder::delete($file->getPathname());
                    $count++;
                } catch (\RuntimeException $e) {
                    $this->purge_failures[] = $e->getMessage();
                }
            }
        }
        
        // Now clean up old cache files within the current cache directory
        if (is_dir($this->cache_dir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->cache_dir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $file_age = $now - $file->getMTime();
                    if ($file_age > $max_age_seconds && $this->purgeFile($file->getPathname())) {
                        $count++;
                    }
                }
            }
        }
        
        // Also clean up old files in compiled cache
        $grav = Grav::instance();
        $compiled_dir = $this->config->get('system.cache.compiled_dir', 'cache://compiled');
        $compiled_path = $grav['locator']->findResource($compiled_dir, true);
        
        if ($compiled_path && is_dir($compiled_path)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($compiled_path, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $file_age = $now - $file->getMTime();
                    // Compiled files can be kept longer (60 days)
                    if ($file_age > ($max_age_seconds * 2) && $this->purgeFile($file->getPathname())) {
                        $count++;
                    }
                }
            }
        }

        return $count;
    }

    /**
     * Deletes one file for purgeOldCache(), recording why when it cannot.
     *
     * @param string $path
     * @return bool
     */
    private function purgeFile(string $path): bool
    {
        // Grav's error handler swallows warnings and leaves error_get_last() empty.
        set_error_handler(static function () {
            return false;
        });
        try {
            $deleted = @unlink($path);
        } finally {
            restore_error_handler();
        }

        if (!$deleted && file_exists($path)) {
            $error = error_get_last();
            $reason = $error['message'] ?? 'unknown reason';
            // Strip the "unlink(/path): " prefix, leaving the OS reason.
            if (($pos = strpos($reason, '): ')) !== false) {
                $reason = substr($reason, $pos + 3);
            }
            $this->purge_failures[] = sprintf('Unable to delete file: %s (%s)', $path, $reason);
        }

        return $deleted;
    }

    /**
     * Public accessor to set the enabled state of the cache
     *
     * @param bool|int $enabled
     * @return void
     */
    public function setEnabled($enabled)
    {
        $this->enabled = (bool)$enabled;
    }

    /**
     * Returns the current enabled state
     *
     * @return bool
     */
    public function getEnabled()
    {
        return $this->enabled;
    }

    /**
     * Get cache state
     *
     * @return string
     */
    public function getCacheStatus()
    {
        return 'Cache: [' . ($this->enabled ? 'true' : 'false') . '] Setting: [' . $this->driver_setting . '] Driver: [' . $this->driver_name . ']';
    }

    /**
     * Automatically picks the cache mechanism to use.  If you pick one manually it will use that
     * If there is no config option for $driver in the config, or it's set to 'auto', it will
     * pick the best option based on which cache extensions are installed.
     *
     * @param string|null $namespace
     * @param int|null $defaultLifetime
     * @return AdapterInterface  The cache driver to use
     * @throws \RedisException
     * @throws \Symfony\Component\Cache\Exception\CacheException
     */
    public function getCacheAdapter(?string $namespace = null, ?int $defaultLifetime = null): AdapterInterface
    {
        $setting = $this->driver_setting ?? 'auto';
        $original_setting = $setting;
        $driver_name = 'file';
        $adapter = null;
        $compatibility = [
            'filesystem' => 'file',
            'files' => 'file',
            'doctrine' => 'file',
            'apc' => 'apcu',
            'memcache' => 'memcached',
        ];

        if (isset($compatibility[$setting])) {
            $mapped = $compatibility[$setting];
            if ($mapped !== $setting) {
                $this->logCacheFallback($original_setting, $mapped, 'legacy cache driver detected');
            }
            $setting = $mapped;
        }

        if (in_array($setting, ['xcache', 'wincache'], true)) {
            $this->logCacheFallback($original_setting, 'file', 'unsupported cache driver removed in Grav 1.8');
            $setting = 'file';
        }

        // CLI compatibility requires a non-volatile cache driver
        if ($this->config->get('system.cache.cli_compatibility') && ($setting === 'auto' || $this->isVolatileDriver($setting))) {
            $setting = $driver_name;
        }

        if ($setting === 'auto' || $this->isVolatileDriver($setting)) {
            if (extension_loaded('apcu')) {
                $driver_name = 'apcu';
            }
        } else {
            $driver_name = $setting;
        }

        $namespace ??= $this->key;
        $defaultLifetime ??= 0;
        $resolved_driver_name = $driver_name;

        switch ($driver_name) {
            case 'apc':
            case 'apcu':
                if (extension_loaded('apcu')) {
                    $adapter = new ApcuAdapter($namespace, $defaultLifetime);
                    $resolved_driver_name = 'apcu';
                } else {
                    $this->logCacheFallback($driver_name, 'file', 'APCu extension not loaded');
                    $adapter = $this->createFilesystemAdapter($namespace, $defaultLifetime);
                    $resolved_driver_name = 'file';
                }
                break;

            case 'memcached':
                if (extension_loaded('memcached')) {
                    $server = $this->config->get('system.cache.memcached.server', 'localhost');
                    $port = $this->config->get('system.cache.memcached.port', 11211);
                    $client_key = "memcached\0{$server}\0{$port}";
                    $memcached = $this->clients[$client_key] ?? null;
                    if (!$memcached) {
                        $memcached = new \Memcached();
                        $connected = $memcached->addServer($server, $port);
                        if ($connected) {
                            $this->clients[$client_key] = $memcached;
                        }
                    } else {
                        $connected = true;
                    }
                    if ($connected) {
                        $adapter = new MemcachedAdapter($memcached, $namespace, $defaultLifetime);
                        $resolved_driver_name = 'memcached';
                    } else {
                        $this->logCacheFallback($driver_name, 'file', 'Memcached server configuration failed');
                        $adapter = $this->createFilesystemAdapter($namespace, $defaultLifetime);
                        $resolved_driver_name = 'file';
                    }
                } else {
                    $this->logCacheFallback($driver_name, 'file', 'Memcached extension not installed');
                    $adapter = $this->createFilesystemAdapter($namespace, $defaultLifetime);
                    $resolved_driver_name = 'file';
                }
                break;

            case 'redis':
                if (extension_loaded('redis')) {
                    try {
                        $socket = $this->config->get('system.cache.redis.socket', false);
                        $password = $this->config->get('system.cache.redis.password', false);
                        $databaseId = $this->config->get('system.cache.redis.database', 0);
                        $server = $this->config->get('system.cache.redis.server', 'localhost');
                        $port = $this->config->get('system.cache.redis.port', 6379);

                        // Symfony's adapters keep namespaces apart by key prefix, so
                        // one connection serves the main, shared and Flex caches.
                        $client_key = 'redis' . "\0" . serialize([$socket, $server, $port, $password, $databaseId]);
                        $redis = $this->clients[$client_key] ?? null;
                        if (!$redis) {
                            $redis = new \Redis();
                            if ($socket) {
                                $redis->connect($socket);
                            } else {
                                $redis->connect($server, $port);
                            }

                            // Authenticate with password if set
                            if ($password && !$redis->auth($password)) {
                                throw new \RedisException('Redis authentication failed');
                            }

                            // Select alternate ( !=0 ) database ID if set
                            if ($databaseId && !$redis->select($databaseId)) {
                                throw new \RedisException('Could not select alternate Redis database ID');
                            }

                            $this->clients[$client_key] = $redis;
                        }

                        $adapter = new RedisAdapter($redis, $namespace, $defaultLifetime);
                        $resolved_driver_name = 'redis';
                    } catch (Throwable $e) {
                        $this->logCacheFallback($driver_name, 'file', $e->getMessage());
                        $adapter = $this->createFilesystemAdapter($namespace, $defaultLifetime);
                        $resolved_driver_name = 'file';
                    }
                } else {
                    $this->logCacheFallback($driver_name, 'file', 'Redis extension not installed');
                    $adapter = $this->createFilesystemAdapter($namespace, $defaultLifetime);
                    $resolved_driver_name = 'file';
                }
                break;

            case 'array':
                // Every call gets its own in-memory store, so there is nothing to namespace.
                $adapter = new ArrayAdapter($defaultLifetime, false);
                $resolved_driver_name = 'array';
                break;

            default:
                if (!in_array($driver_name, ['file', 'filesystem'], true)) {
                    $this->logCacheFallback($driver_name, 'file', 'unknown cache driver');
                }
                $adapter = $this->createFilesystemAdapter($namespace, $defaultLifetime);
                $resolved_driver_name = 'file';
                break;
        }

        $this->driver_name = $resolved_driver_name;

        return $adapter;
    }

    protected function createFilesystemAdapter(string $namespace, int $defaultLifetime): FilesystemAdapter
    {
        return new FilesystemAdapter($namespace, $defaultLifetime, $this->cache_dir);
    }

    protected function logCacheFallback(string $from, string $to, string $reason): void
    {
        try {
            $log = Grav::instance()['log'] ?? null;
            if ($log) {
                $log->warning(sprintf('Cache driver "%s" unavailable (%s); falling back to "%s".', $from, $reason, $to));
            }
        } catch (Throwable) {
            // Logging failed, continue silently.
        }
    }

    /**
     * Automatically picks the cache mechanism to use.  If you pick one manually it will use that
     * If there is no config option for $driver in the config, or it's set to 'auto', it will
     * pick the best option based on which cache extensions are installed.
     *
     * @return CacheProvider  The cache driver to use
     */
    public function getCacheDriver(?AdapterInterface $adapter = null)
    {
        if (null === $adapter) {
            $adapter = $this->getCacheAdapter();
        }

        $driver = new SymfonyCacheProvider($adapter);
        if ($adapter === $this->adapter) {
            $driver->setNamespace($this->key);
        }

        return $driver;
    }

    /**
     * Gets a cached entry if it exists based on an id. If it does not exist, it returns false
     *
     * @param  string $id the id of the cached entry
     * @return mixed|bool     returns the cached entry, can be any type, or false if doesn't exist
     */
    public function fetch($id)
    {
        if ($this->enabled) {
            return $this->driver->fetch($id);
        }

        return false;
    }

    /**
     * Stores a new cached entry.
     *
     * @param  string       $id       the id of the cached entry
     * @param  array|object|int $data     the data for the cached entry to store
     * @param  int|null     $lifetime the lifetime to store the entry in seconds
     */
    public function save($id, $data, $lifetime = null)
    {
        if ($this->enabled) {
            if ($lifetime === null) {
                $lifetime = $this->getLifetime();
            }
            $this->driver->save($id, $data, $lifetime);
        }
    }

    /**
     * Gets an entry stored with saveShared(). If it does not exist, it returns false
     *
     * @param  string $id the id of the cached entry
     * @return mixed|bool     returns the cached entry, can be any type, or false if doesn't exist
     */
    public function fetchShared($id)
    {
        if ($this->enabled) {
            return $this->getSharedDriver()->fetch($id);
        }

        return false;
    }

    /**
     * Stores a new cached entry which is the same for every host name the site is requested by.
     *
     * Regular entries keep their own root URL namespace for absolute URLs.
     *
     * @param  string       $id       the id of the cached entry
     * @param  array|object|int $data     the data for the cached entry to store
     * @param  int|null     $lifetime the lifetime to store the entry in seconds
     */
    public function saveShared($id, $data, $lifetime = null)
    {
        if ($this->enabled) {
            if ($lifetime === null) {
                $lifetime = $this->getLifetime();
            }
            $this->getSharedDriver()->save($id, $data, $lifetime);
        }
    }

    /**
     * @return CacheProvider
     */
    protected function getSharedDriver()
    {
        return $this->shared_driver ??= $this->getCacheDriver($this->getCacheAdapter($this->shared_key));
    }

    /**
     * Deletes an item in the cache based on the id
     *
     * @param string $id    the id of the cached data entry
     * @return bool         true if the item was deleted successfully
     */
    public function delete($id)
    {
        if ($this->enabled) {
            return $this->driver->delete($id);
        }

        return false;
    }

    /**
     * Deletes all cache
     *
     * @return bool
     */
    public function deleteAll()
    {
        if ($this->enabled) {
            $this->getSharedDriver()->deleteAll();

            return $this->driver->deleteAll();
        }

        return false;
    }

    /**
     * Returns a boolean state of whether or not the item exists in the cache based on id key
     *
     * @param string $id    the id of the cached data entry
     * @return bool         true if the cached items exists
     */
    public function contains($id)
    {
        if ($this->enabled) {
            return $this->driver->contains(($id));
        }

        return false;
    }

    /**
     * Getter method to get the cache key
     *
     * @return string
     */
    public function getKey()
    {
        return $this->key;
    }

    /**
     * Getter method to get the cache key of the shared entries, which also names the folder of the file cache
     *
     * @return string
     */
    public function getSharedKey()
    {
        return $this->shared_key;
    }

    /**
     * Setter method to set key (Advanced)
     *
     * @param string $key
     * @return void
     */
    public function setKey($key)
    {
        $this->key = $key;
        if ($this->driver instanceof CacheProvider) {
            $this->driver->setNamespace($this->key);
        }
        $this->simpleCache = null;
    }

    /**
     * Helper method to clear all Grav caches
     *
     * Processed images (`cache://images`) are only removed by `images-only`, or by any other
     * scope when `system.cache.clear_images_by_default` is on. Nothing in a cache clear or a
     * Grav update invalidates a resized image, and regenerating a large gallery is expensive.
     *
     * @param string $remove standard|all|assets-only|images-only|cache-only
     * @return array
     */
    public static function clearCache($remove = 'standard')
    {
        $locator = Grav::instance()['locator'];
        $output = [];
        $user_config = USER_DIR . 'config/system.yaml';
        $clear_images = $remove === 'images-only'
            || (bool)Grav::instance()['config']->get('system.cache.clear_images_by_default');

        $preserve_scan_cache = false;
        switch ($remove) {
            case 'all':
                $remove_paths = self::$all_remove;
                if ($clear_images) {
                    $remove_paths[] = 'cache://images';
                }
                break;
            case 'assets-only':
                $remove_paths = self::$assets_remove;
                break;
            case 'images-only':
                $remove_paths = self::$images_remove;
                break;
            case 'cache-only':
                $remove_paths = self::$cache_remove;
                break;
            case 'tmp-only':
                $remove_paths = self::$tmp_remove;
                break;
            case 'invalidate':
                $remove_paths = [];
                break;
            default:
                $preserve_scan_cache = true;
                $remove_paths = $clear_images ? self::$standard_remove : self::$standard_remove_no_images;
        }

        // `cache://` holds the images folder, so a whole-folder clear has to step over it.
        $images_path = null;
        if (!$clear_images) {
            $images_path = $locator->findResource('cache://images', true, true) ?: null;
        }

        // On a standard clear, keep `cache://compiled/pages/scan-*.ser`: it only stores
        // (mtime, size)-validated frontmatter YAML parses and mtime-validated folder listings.
        // Every page object, route, taxonomy, index store, and event is still rebuilt from scratch.
        // Full clears (`all`, `cache-only`) still remove it.
        $compiled_pages_path = null;
        if ($preserve_scan_cache) {
            $compiled_pages_path = $locator->findResource('cache://compiled/pages', true, true) ?: null;
        }

        // Delete entries in the doctrine cache if required
        if (in_array($remove, ['all', 'standard'])) {
            try {
                $grav = Grav::instance();
                if ($grav->offsetExists('cache')) {
                    $cache = $grav['cache'];
                    if (isset($cache->driver)) {
                        $cache->driver->deleteAll();
                        $cache->getSharedDriver()->deleteAll();
                    }
                }
            } catch (\Throwable $e) {
                $output[] = 'cache: ' . $e->getMessage();
            }
        }

        // Clearing cache event to add paths to clear
        Grav::instance()->fireEvent('onBeforeCacheClear', new Event(['remove' => $remove, 'paths' => &$remove_paths]));

        foreach ($remove_paths as $stream) {
            // Convert stream to a real path
            try {
                $path = $locator->findResource($stream, true, true);
                if ($path === false) {
                    continue;
                }

                $anything = false;
                $files = glob($path . '/*');

                if (is_array($files)) {
                    foreach ($files as $file) {
                        if (is_link($file)) {
                            $output[] = '<yellow>Skipping symlink:  </yellow>' . $file;
                        } elseif (is_file($file)) {
                            if (@unlink($file)) {
                                $anything = true;
                            } elseif (file_exists($file)) {
                                $output[] = '<red>ERROR: </red>Unable to delete file: ' . $file;
                            }
                        } elseif (is_dir($file)) {
                            if (basename($file) === 'grav-snapshots' || $file === $images_path) {
                                continue;
                            }
                            if ($compiled_pages_path !== null && $file === $compiled_pages_path) {
                                foreach (glob($file . '/*') ?: [] as $pageFile) {
                                    $base = basename($pageFile);
                                    if (is_file($pageFile) && str_starts_with($base, 'scan-') && str_ends_with($base, '.ser')) {
                                        continue;
                                    }
                                    if (is_link($pageFile)) {
                                        $output[] = '<yellow>Skipping symlink:  </yellow>' . $pageFile;
                                    } elseif (is_file($pageFile)) {
                                        if (@unlink($pageFile)) {
                                            $anything = true;
                                        } elseif (file_exists($pageFile)) {
                                            $output[] = '<red>ERROR: </red>Unable to delete file: ' . $pageFile;
                                        }
                                    } elseif (is_dir($pageFile)) {
                                        try {
                                            if (Folder::delete($pageFile, false)) {
                                                $anything = true;
                                            }
                                        } catch (\RuntimeException $e) {
                                            $output[] = '<red>ERROR: </red>' . $e->getMessage();
                                        }
                                    }
                                }
                                continue;
                            }
                            // Report a folder we cannot empty and carry on with the rest.
                            try {
                                if (Folder::delete($file, false)) {
                                    $anything = true;
                                }
                            } catch (\RuntimeException $e) {
                                $output[] = '<red>ERROR: </red>' . $e->getMessage();
                            }
                        }
                    }
                }

                if ($anything) {
                    $output[] = '<red>Cleared:  </red>' . $path . '/*';
                }
            } catch (Exception $e) {
                // stream not found or another error while deleting files.
                $output[] = '<red>ERROR: </red>' . $e->getMessage();
            }
        }

        $output[] = '';

        if (($remove === 'all' || $remove === 'standard') && file_exists($user_config)) {
            touch($user_config);

            $output[] = '<red>Touched: </red>' . $user_config;
            $output[] = '';
        }

        // Clear stat cache
        @clearstatcache();

        // Clear opcache
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        Grav::instance()->fireEvent('onAfterCacheClear', new Event(['remove' => $remove, 'output' => &$output]));

        return $output;
    }

    /**
     * @return void
     */
    public static function invalidateCache()
    {
        $user_config = USER_DIR . 'config/system.yaml';

        if (file_exists($user_config)) {
            touch($user_config);
        }

        // Clear stat cache
        @clearstatcache();

        // Clear opcache
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    /**
     * Set the cache lifetime programmatically
     *
     * @param int $future timestamp
     * @return void
     */
    public function setLifetime($future)
    {
        if (!$future) {
            return;
        }

        $interval = (int)($future - $this->now);
        if ($interval > 0 && $interval < $this->getLifetime()) {
            $this->lifetime = $interval;
        }
    }


    /**
     * Retrieve the cache lifetime (in seconds)
     *
     * @return int
     */
    public function getLifetime()
    {
        if ($this->lifetime === null) {
            $this->lifetime = (int)($this->config->get('system.cache.lifetime') ?: 604800); // 1 week default
        }

        return $this->lifetime;
    }

    /**
     * Returns the current driver name
     *
     * @return string
     */
    public function getDriverName()
    {
        return $this->driver_name;
    }

    /**
     * Returns the current driver setting
     *
     * @return string
     */
    public function getDriverSetting()
    {
        return $this->driver_setting;
    }

    /**
     * is this driver a volatile driver in that it resides in PHP process memory
     *
     * @param string $setting
     * @return bool
     */
    public function isVolatileDriver($setting)
    {
        return in_array($setting, ['apcu', 'array'], true);
    }

    /**
     * Static function to call as a scheduled Job to purge old Doctrine files
     *
     * @param bool $echo
     *
     * @return string|void
     */
    public static function purgeJob($echo = false)
    {
        /** @var Cache $cache */
        $cache = Grav::instance()['cache'];
        $deleted_items = $cache->purgeOldCache();
        
        $max_age = $cache->config->get('system.cache.purge_max_age_days', 30);
        $msg = 'Purged ' . $deleted_items . ' old cache items (files older than ' . $max_age . ' days)';

        $failures = $cache->purge_failures;
        if ($failures) {
            $total = count($failures);
            $msg .= sprintf(
                "\nCould not delete %d cache %s; check the owner and permissions of these files and their folders:\n  %s",
                $total,
                $total === 1 ? 'path' : 'paths',
                implode("\n  ", array_slice($failures, 0, 10))
            );
            if ($total > 10) {
                $msg .= sprintf("\n  ...and %d more", $total - 10);
            }
        }

        if ($echo) {
            if ($failures) {
                // Fail the scheduled job with the full report rather than "Unknown error".
                throw new \RuntimeException($msg);
            }
            echo $msg;
        } else {
            return $msg;
        }
    }

    /**
     * Static function to call as a scheduled Job to clear Grav cache
     *
     * @param string $type
     * @return void
     */
    public static function clearJob($type)
    {
        $result = static::clearCache($type);
        static::invalidateCache();

        echo strip_tags(implode("\n", $result));
    }

    /**
     * @param Event $event
     * @return void
     */
    public function onSchedulerInitialized(Event $event)
    {
        /** @var Scheduler $scheduler */
        $scheduler = $event['scheduler'];
        $config = Grav::instance()['config'];

        // File Cache Purge
        $at = $config->get('system.cache.purge_at');
        $name = 'cache-purge';
        $logs = 'log://' . $name . '.out';

        $job = $scheduler->addFunction('Grav\Common\Cache::purgeJob', [true], $name);
        $job->at($at);
        $job->output($logs);
        $job->backlink('/config/system#caching');

        // Cache Clear
        $at = $config->get('system.cache.clear_at');
        $clear_type = $config->get('system.cache.clear_job_type');
        $name = 'cache-clear';
        $logs = 'log://' . $name . '.out';

        $job = $scheduler->addFunction('Grav\Common\Cache::clearJob', [$clear_type], $name);
        $job->at($at);
        $job->output($logs);
        $job->backlink('/config/system#caching');
    }
}
