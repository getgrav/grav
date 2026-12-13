<?php

/**
 * @package    Grav\Common\File
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\File;

use Grav\Common\Grav;
use RocketTheme\Toolbox\Compat\Yaml\Parser as CompatYamlParser;
use RocketTheme\Toolbox\File\YamlFile;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Throwable;
use function file_put_contents;
use function filemtime;
use function filesize;
use function is_array;
use function is_file;
use function json_decode;
use function json_encode;
use function ksort;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Lenient fallback for YAML files that the strict parser rejects.
 *
 * Once configuration has loaded, Grav reads YAML with the strict parser unless
 * `system.strict_mode.yaml_compat` is on. A plugin or theme file that only the old
 * compatibility parser accepts (an unquoted `: ` in a value, a duplicate key, ...) used
 * to load anyway because it was first read while configuration was still loading. To keep
 * such sites working, a file the strict parser rejects is read with the compatibility
 * parser instead, a warning is logged once, and the file is listed in
 * cache://compiled/yaml-fallback.json so the admin can tell the owner to fix it. The list
 * lives next to the compiled files that keep the decoded data, so a cache clear empties
 * both and the list fills again as the files are read. Files that parse strictly never
 * get here.
 *
 * @internal
 */
final class YamlFallback
{
    /** @var string Path of the list below CACHE_DIR. */
    public const CACHE_FILE = 'compiled/yaml-fallback.json';

    /** @var array<string,bool> Files already recorded in this request. */
    private static array $recorded = [];

    /**
     * Decode YAML the strict parser rejected with the compatibility parser, and record the file.
     *
     * @param string $filename File the YAML was read from.
     * @param string $raw The YAML.
     * @param ParseException $e The strict parser's error.
     * @return array
     * @throws ParseException The strict parser's error when the compatibility parser fails too.
     */
    public static function decode(string $filename, string $raw, ParseException $e): array
    {
        try {
            // Call the parser itself: the static Compat Yaml::parse() reads a string
            // without a line break as a file name when such a file exists.
            $content = (array)(new CompatYamlParser())->parse($raw);
        } catch (Throwable) {
            throw $e;
        }

        try {
            self::record($filename, $e);
        } catch (Throwable) {
            // Recording is best-effort: the file has loaded.
        }

        return $content;
    }

    /**
     * Read a YAML file, falling back to the compatibility parser when strict mode rejects it.
     *
     * For reads that go through RocketTheme's YamlFile instead of CompiledYamlFile (which
     * falls back in its own decode()).
     *
     * @param YamlFile $file
     * @return array
     */
    public static function content(YamlFile $file): array
    {
        try {
            return (array)$file->content();
        } catch (RuntimeException $e) {
            $previous = $e->getPrevious();
            if (!$previous instanceof ParseException || $file->setting('compat', true)) {
                throw $e;
            }

            try {
                return self::decode((string)$file->filename(), (string)$file->raw(), $previous);
            } catch (ParseException) {
                throw $e;
            }
        }
    }

    /**
     * The files that only loaded with the compatibility parser, sorted by name.
     *
     * A file that changed or went away since it was recorded is left out: it is read
     * again on its next use and recorded again if it still needs the fallback.
     *
     * @return list<array{file:string,line:int|null,error:string}>
     */
    public static function files(): array
    {
        $list = [];
        foreach (self::read() as $file => $entry) {
            $path = self::absolutePath($file);
            clearstatcache(true, $path);
            if (!is_file($path) || @filemtime($path) !== ($entry['modified'] ?? null) || @filesize($path) !== ($entry['size'] ?? null)) {
                continue;
            }

            $list[] = [
                'file' => $file,
                'line' => isset($entry['line']) ? (int)$entry['line'] : null,
                'error' => (string)($entry['error'] ?? ''),
            ];
        }

        return $list;
    }

    /**
     * Log the file once and add it to the list, unless it is listed already as it is now.
     *
     * @param string $filename
     * @param ParseException $e
     * @return void
     */
    private static function record(string $filename, ParseException $e): void
    {
        $path = self::resolve($filename);
        $file = self::relativePath($path);
        clearstatcache(true, $path);
        $line = $e->getParsedLine();
        $entry = [
            'line' => $line > 0 ? $line : null,
            // The message without the line and snippet Symfony appends to it.
            'error' => (string)preg_replace('/(?: in ".*?")?(?: at line -?\d+)?(?: \(near ".*"\))?\.?$/s', '', $e->getMessage()),
            'modified' => @filemtime($path) ?: null,
            'size' => is_file($path) ? @filesize($path) : null,
        ];

        $key = $file . '|' . $entry['modified'] . '|' . $entry['size'];
        if (isset(self::$recorded[$key])) {
            return;
        }
        self::$recorded[$key] = true;

        // Parallel requests after a cache clear can each record a file: take turns, or one list overwrites the other.
        $dir = CACHE_DIR . dirname(self::CACHE_FILE);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $lock = @fopen(CACHE_DIR . self::CACHE_FILE . '.lock', 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        try {
            $list = self::read();
            $old = $list[$file] ?? null;
            if (is_array($old) && ($old['modified'] ?? null) === $entry['modified'] && ($old['size'] ?? null) === $entry['size']) {
                return;
            }

            $list[$file] = $entry;
            ksort($list);
            self::write($list);
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        Grav::instance()['log']->warning(sprintf(
            'YAML: %s%s does not pass the strict YAML check (%s), so Grav loaded it with the lenient parser. Quote the value or fix the YAML.',
            $file,
            $entry['line'] ? " line {$entry['line']}" : '',
            $entry['error']
        ));
    }

    /**
     * @return array<string,array>
     */
    private static function read(): array
    {
        $filename = CACHE_DIR . self::CACHE_FILE;
        if (!is_file($filename)) {
            return [];
        }

        $list = json_decode((string)@file_get_contents($filename), true);

        return is_array($list) ? $list : [];
    }

    /**
     * Write the list in one step, so a reader never sees half of it.
     *
     * @param array<string,array> $list
     * @return void
     */
    private static function write(array $list): void
    {
        $filename = CACHE_DIR . self::CACHE_FILE;
        $tmp = $filename . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false
            || !@rename($tmp, $filename)) {
            @unlink($tmp);
        }
    }

    /**
     * @param string $filename
     * @return string Absolute path of a stream URI, or the filename as it is.
     */
    private static function resolve(string $filename): string
    {
        /** @var UniformResourceLocator $locator */
        $locator = Grav::instance()['locator'];
        if ($locator->isStream($filename)) {
            $path = $locator->findResource($filename, true);
            if (is_string($path) && $path !== '') {
                return $path;
            }
        }

        return $filename;
    }

    /**
     * @return string Path relative to the Grav root, or the absolute path of a file outside it.
     */
    private static function relativePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $root = rtrim(str_replace('\\', '/', GRAV_ROOT), '/') . '/';

        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }

    /**
     * @return string
     */
    private static function absolutePath(string $file): string
    {
        return $file !== '' && ($file[0] === '/' || preg_match('#^[A-Za-z]:/#', $file)) ? $file : GRAV_ROOT . '/' . $file;
    }
}
