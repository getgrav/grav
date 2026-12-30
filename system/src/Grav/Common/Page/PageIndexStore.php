<?php

/**
 * @package    Grav\Common\Page
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Page;

use Grav\Common\Config\Env;
use Grav\Common\Security;
use Throwable;

/**
 * Per-page storage for the regular pages index.
 *
 * Instead of serializing every Page object into one cache blob that has to be
 * unserialized in full on every request, each page is stored as its own row in
 * a single-file SQL database, and Pages::get() hydrates only the pages a
 * request actually touches - the same shape Flex pages use for their index.
 *
 * The native pdo_sqlite driver is used when available. Without it, the
 * pure-PHP YetiSQL engine is used when its classes are loaded: Grav does not
 * ship it, the database-yetisql plugin does. When neither exists the caller
 * keeps the classic full-blob behavior and Pages logs a warning on each
 * rebuild. Rebuilds write a temporary file and atomically rename it into
 * place, so concurrent readers never see a partial index.
 */
final class PageIndexStore
{
    /** Meta schema version for the store file itself. */
    private const SCHEMA = 3;

    /** @var \PDO|\YetiDevWorks\YetiSQL\PDO */
    private $pdo;

    /** @var string */
    private $file;

    /** @var string 'sqlite' or 'yetisql' */
    private $engine;

    /**
     * Keys per batched read. SQLite builds before 3.32 allow 999 bound
     * parameters per statement, so stay well below that.
     */
    private const BATCH_SIZE = 500;

    /** @var \PDOStatement|null Prepared point-read statement, created on first read (errors throw, so prepare() never returns false). */
    private $readStatement = null;

    /** @var array<string,\PDOStatement> Prepared statements, reused for the life of the connection. */
    private $statements = [];

    /**
     * @param object $pdo
     * @param string $file
     * @param string $engine
     */
    private function __construct($pdo, string $file, string $engine)
    {
        $this->pdo = $pdo;
        $this->file = $file;
        $this->engine = $engine;
    }

    /**
     * Open (or prepare to create) the store for the given directory and name.
     * Returns null when no supported database engine is available.
     *
     * @param string $dir Directory for index files (created if missing).
     * @param string $name Stable name for this index (differs per language/page dirs).
     * @return self|null
     */
    public static function open(string $dir, string $name): ?self
    {
        $engine = self::detectEngine();
        if ($engine === null) {
            return null;
        }

        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            return null;
        }

        // Engine-specific extension: the two engines use different file formats
        // and must never try to read each other's files.
        $file = $dir . '/' . $name . ($engine === 'sqlite' ? '.sqlite' : '.ysql');

        $pdo = self::connect($engine, $file);
        if ($pdo === null) {
            return null;
        }

        return new self($pdo, $file, $engine);
    }

    /**
     * The database engine the store would use: 'sqlite', 'yetisql', or null when
     * neither is available (or GRAV_PAGES_INDEX_ENGINE asks for one that is not).
     *
     * @return string|null
     */
    public static function engine(): ?string
    {
        return self::detectEngine();
    }

    /**
     * @return string|null
     */
    private static function detectEngine(): ?string
    {
        // Explicit override, mainly for testing the fallback engine and for
        // hosts where the native driver misbehaves.
        $forced = Env::get('GRAV_PAGES_INDEX_ENGINE');
        if ($forced === 'sqlite' || $forced === 'yetisql') {
            if ($forced === 'sqlite' && extension_loaded('pdo_sqlite')) {
                return 'sqlite';
            }
            if ($forced === 'yetisql' && class_exists(\YetiDevWorks\YetiSQL\PDO::class)) {
                return 'yetisql';
            }

            return null;
        }

        if (extension_loaded('pdo_sqlite')) {
            return 'sqlite';
        }
        if (class_exists(\YetiDevWorks\YetiSQL\PDO::class)) {
            return 'yetisql';
        }

        return null;
    }

    /**
     * @param string $engine
     * @param string $file
     * @return object|null
     */
    private static function connect(string $engine, string $file)
    {
        try {
            if ($engine === 'sqlite') {
                $pdo = new \PDO('sqlite:' . $file);
            } else {
                $pdo = new \YetiDevWorks\YetiSQL\PDO('yetisql:' . $file);
            }
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

            return $pdo;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * The database engine backing this store ('sqlite' or 'yetisql').
     *
     * @return string
     */
    public function getEngine(): string
    {
        return $this->engine;
    }

    /**
     * Check that the store contains a complete index for the given cache id,
     * built by this Grav version and signed with the current nonce key.
     *
     * @param string $cacheId
     * @return bool
     */
    public function isValid(string $cacheId): bool
    {
        try {
            $stmt = $this->pdo->query('SELECT key, value FROM meta');
            $meta = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$key, $value]) {
                $meta[$key] = $value;
            }

            return ($meta['cache_id'] ?? null) === $cacheId
                && ($meta['grav_version'] ?? null) === GRAV_VERSION
                && (int)($meta['schema'] ?? 0) === self::SCHEMA
                && ($meta['complete'] ?? null) === '1'
                && hash_equals(self::keyCheck($cacheId), (string)($meta['key_check'] ?? ''));
        } catch (Throwable $e) {
            // Missing tables, unreadable file, wrong format: not valid.
            return false;
        }
    }

    /**
     * Ties the store to the key its page rows are signed with. After a key change every row would be
     * rejected, so the whole store counts as stale and is rebuilt before the request uses it.
     *
     * @param string $cacheId
     * @return string
     */
    private static function keyCheck(string $cacheId): string
    {
        return hash_hmac('sha256', 'page-index|' . $cacheId, Security::getNonceKey());
    }

    /**
     * Read a single page payload.
     *
     * @param string $path
     * @return string|null
     */
    public function read(string $path): ?string
    {
        try {
            if ($this->readStatement === null) {
                $this->readStatement = $this->pdo->prepare('SELECT payload FROM pages WHERE path = ?');
            }
            $this->readStatement->execute([$path]);
            $payload = $this->readStatement->fetchColumn();

            return is_string($payload) ? $payload : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Read the payloads of several pages at once, a batch of keys per query.
     *
     * Paths without a stored row are left out of the result.
     *
     * @param string[] $paths
     * @return array<string,string> path => payload
     */
    public function readMany(array $paths): array
    {
        return $this->readBatched('pages', $paths);
    }

    /**
     * Read the children lists of several parent paths at once.
     *
     * Parents without a stored entry are left out of the result.
     *
     * @param string[] $paths
     * @return array<string,array> path => children list
     */
    public function readChildrenMany(array $paths): array
    {
        $result = [];
        foreach ($this->readBatched('children', $paths) as $path => $payload) {
            // Same rule as readSerializedRow(): the rows are plain arrays.
            $value = @unserialize($payload, ['allowed_classes' => false]);
            if (is_array($value)) {
                $result[$path] = $value;
            }
        }

        return $result;
    }

    /**
     * @param string $table 'pages' or 'children'
     * @param string[] $paths
     * @return array<string,string> path => payload
     */
    private function readBatched(string $table, array $paths): array
    {
        $result = [];
        $paths = array_values(array_unique(array_map('strval', $paths)));

        try {
            foreach (array_chunk($paths, self::BATCH_SIZE) as $chunk) {
                $count = count($chunk);
                $key = $table . ':' . $count;
                $stmt = $this->statements[$key] ??= $this->pdo->prepare(
                    "SELECT path, payload FROM {$table} WHERE path IN (" . implode(',', array_fill(0, $count, '?')) . ')'
                );
                $stmt->execute($chunk);
                foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$path, $payload]) {
                    if (is_string($payload)) {
                        $result[(string)$path] = $payload;
                    }
                }
            }
        } catch (Throwable $e) {
            // Whatever was read stays usable; callers fall back to point reads for the rest.
        }

        return $result;
    }

    /**
     * Read all page payloads (used for full hydration, e.g. in admin listings).
     *
     * @return array<string,string> path => payload
     */
    public function readAll(): array
    {
        try {
            $rows = $this->pdo->query('SELECT path, payload FROM pages')->fetchAll(\PDO::FETCH_NUM);

            $result = [];
            foreach ($rows as [$path, $payload]) {
                $result[$path] = $payload;
            }

            return $result;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Read the path a route maps to.
     *
     * @param string $route
     * @return string|null
     */
    public function readRoute(string $route): ?string
    {
        try {
            $stmt = $this->statements['route'] ??= $this->pdo->prepare('SELECT path FROM routes WHERE route = ?');
            $stmt->execute([$route]);
            $path = $stmt->fetchColumn();

            return is_string($path) ? $path : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Read the full route map in its original insertion order.
     *
     * @return array<string,string> route => path
     */
    public function readAllRoutes(): array
    {
        try {
            $rows = $this->pdo->query('SELECT route, path FROM routes ORDER BY rowid')->fetchAll(\PDO::FETCH_NUM);

            $result = [];
            foreach ($rows as [$route, $path]) {
                $result[$route] = $path;
            }

            return $result;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Read the children list of a parent path.
     *
     * @param string $path
     * @return array|null Null when the parent has no stored entry.
     */
    public function readChildren(string $path): ?array
    {
        return $this->readSerializedRow('children', $path);
    }

    /**
     * Read the precomputed sort orders of a parent path.
     *
     * @param string $path
     * @return array|null Null when the parent has no stored entry.
     */
    public function readSort(string $path): ?array
    {
        return $this->readSerializedRow('sorts', $path);
    }

    /**
     * @param string $table
     * @param string $path
     * @return array|null
     */
    private function readSerializedRow(string $table, string $path): ?array
    {
        try {
            $stmt = $this->statements[$table] ??= $this->pdo->prepare("SELECT payload FROM {$table} WHERE path = ?");
            $stmt->execute([$path]);
            $payload = $stmt->fetchColumn();
            if (!is_string($payload)) {
                return null;
            }

            // The index is a cache file on disk, so its rows carry no integrity
            // guarantee. Refuse to instantiate classes while decoding — every row
            // this store writes is a plain array anyway.
            $value = @unserialize($payload, ['allowed_classes' => false]);

            return is_array($value) ? $value : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Read the pages matching a single taxonomy type/value pair, in original
     * page order.
     *
     * @param string $type
     * @param string $value
     * @return array<string,array> path => info
     */
    public function readTaxonomyValue(string $type, string $value): array
    {
        try {
            $stmt = $this->pdo->prepare('SELECT path, payload FROM taxonomy WHERE type = ? AND value = ? ORDER BY rowid');
            $stmt->execute([$type, $value]);

            $result = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$path, $payload]) {
                $info = @unserialize((string)$payload, ['allowed_classes' => false]);
                $result[$path] = is_array($info) ? $info : [];
            }

            return $result;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Reconstruct the taxonomy map for the indexed language.
     *
     * @return array<string,array<string,array<string,array>>> type => value => path => info
     */
    public function readTaxonomy(): array
    {
        try {
            $rows = $this->pdo->query('SELECT type, value, path, payload FROM taxonomy ORDER BY rowid')->fetchAll(\PDO::FETCH_NUM);

            $map = [];
            foreach ($rows as [$type, $value, $path, $payload]) {
                $info = @unserialize((string)$payload, ['allowed_classes' => false]);
                $map[$type][$value][$path] = is_array($info) ? $info : [];
            }

            return $map;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Rebuild the store from scratch with the given sections.
     *
     * Writes into a temporary file and renames it over the live one so that
     * concurrent readers keep a consistent view. Returns false on any failure,
     * in which case the caller should fall back to the classic cache format.
     *
     * @param string $cacheId
     * @param array{pages: iterable<string,string>, routes: array<string,string>, children: array<string,array>, sorts: array<string,array>, taxonomy: array} $sections
     * @return bool
     */
    public function rebuild(string $cacheId, array $sections): bool
    {
        $tmp = $this->file . '.tmp.' . bin2hex(random_bytes(6));

        try {
            $pdo = self::connect($this->engine, $tmp);
            if ($pdo === null) {
                return false;
            }

            if ($this->engine === 'sqlite') {
                // The file is swapped in atomically, so crash-safety journaling
                // during the build is pure overhead.
                $pdo->exec('PRAGMA journal_mode=OFF');
                $pdo->exec('PRAGMA synchronous=OFF');
            }

            $pdo->exec('CREATE TABLE meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
            $pdo->exec('CREATE TABLE pages (path TEXT PRIMARY KEY, payload BLOB NOT NULL)');
            $pdo->exec('CREATE TABLE routes (route TEXT PRIMARY KEY, path TEXT NOT NULL)');
            $pdo->exec('CREATE TABLE children (path TEXT PRIMARY KEY, payload BLOB NOT NULL)');
            $pdo->exec('CREATE TABLE sorts (path TEXT PRIMARY KEY, payload BLOB NOT NULL)');
            $pdo->exec('CREATE TABLE taxonomy (type TEXT NOT NULL, value TEXT NOT NULL, path TEXT NOT NULL, payload BLOB NOT NULL)');
            $pdo->exec('CREATE INDEX taxonomy_type_value ON taxonomy (type, value)');

            $pdo->exec('BEGIN');
            $insert = $pdo->prepare('INSERT INTO pages (path, payload) VALUES (?, ?)');
            foreach ($sections['pages'] as $path => $payload) {
                $insert->execute([$path, $payload]);
            }

            $insert = $pdo->prepare('INSERT INTO routes (route, path) VALUES (?, ?)');
            foreach ($sections['routes'] as $route => $path) {
                $insert->execute([(string)$route, (string)$path]);
            }

            $insert = $pdo->prepare('INSERT INTO children (path, payload) VALUES (?, ?)');
            foreach ($sections['children'] as $path => $list) {
                $insert->execute([(string)$path, serialize((array)$list)]);
            }

            $insert = $pdo->prepare('INSERT INTO sorts (path, payload) VALUES (?, ?)');
            foreach ($sections['sorts'] as $path => $orders) {
                $insert->execute([(string)$path, serialize((array)$orders)]);
            }

            $insert = $pdo->prepare('INSERT INTO taxonomy (type, value, path, payload) VALUES (?, ?, ?, ?)');
            foreach ($sections['taxonomy'] as $type => $values) {
                foreach ((array)$values as $value => $paths) {
                    foreach ((array)$paths as $path => $info) {
                        $insert->execute([(string)$type, (string)$value, (string)$path, serialize($info)]);
                    }
                }
            }

            $metaInsert = $pdo->prepare('INSERT INTO meta (key, value) VALUES (?, ?)');
            $metaInsert->execute(['schema', (string)self::SCHEMA]);
            $metaInsert->execute(['cache_id', $cacheId]);
            $metaInsert->execute(['grav_version', GRAV_VERSION]);
            $metaInsert->execute(['key_check', self::keyCheck($cacheId)]);
            $metaInsert->execute(['complete', '1']);
            $pdo->exec('COMMIT');

            // Close the build connection before the rename.
            $pdo = null;

            if (!@rename($tmp, $this->file)) {
                @unlink($tmp);

                return false;
            }

            // Reconnect to the fresh file for reads within this request.
            $connection = self::connect($this->engine, $this->file);
            if ($connection === null) {
                return false;
            }
            $this->pdo = $connection;
            $this->readStatement = null;
            $this->statements = [];

            return true;
        } catch (Throwable $e) {
            @unlink($tmp);

            return false;
        }
    }
}
