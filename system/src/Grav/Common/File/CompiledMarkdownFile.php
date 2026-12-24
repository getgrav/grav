<?php

/**
 * @package    Grav\Common\File
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\File;

use Grav\Framework\File\Formatter\YamlFormatter;
use RocketTheme\Toolbox\Compat\Yaml\Yaml as FallbackYamlParser;
use RocketTheme\Toolbox\File\MarkdownFile;
use RocketTheme\Toolbox\File\YamlFile;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml as YamlParser;
use function count;
use function function_exists;
use function ini_get;
use function is_array;
use function mb_check_encoding;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function strspn;
use function substr;

/**
 * Class CompiledMarkdownFile
 * @package Grav\Common\File
 */
class CompiledMarkdownFile extends MarkdownFile
{
    use CompiledFile {
        save as private saveCompiledFile;
    }

    /**
     * Parsed headers keyed by frontmatter hash while Pages scans the tree, null otherwise.
     *
     * 'files' and 'filesCurrent' map a page file to [mtime, size, header key, time recorded]
     * from the previous scan and this one.
     *
     * @var array{previous: array<string,array>, current: array<string,array>, parsed: int, files: array<string,array>, filesCurrent: array<string,array>, time: int}|null
     */
    private static $scan;

    /** @var bool True while this instance holds only a header reused from the previous scan, without reading the file. */
    private $headerOnly = false;

    /** @var bool Set once anything asks for more than the header, so the whole file is read. */
    private $wantsAll = false;

    /** @var string|null Header key decode() computed for the file, while a scan is running. */
    private $scanKey;

    /**
     * Parse frontmatter with libyaml when the yaml extension is installed (`system.pages.frontmatter.native_yaml`).
     *
     * Off by default: libyaml reads unquoted dates as strings and `yes`/`no` as booleans, which
     * changes existing frontmatter where the Symfony parser has always been used. A frontmatter
     * with a plain `y:`, `n:`, `yes:`, `no:`, `on:` or `off:` key is always parsed by Symfony,
     * see YamlFormatter::hasBooleanLikeKey().
     *
     * @var bool
     */
    public static $nativeYaml = false;

    /**
     * Start a pages scan.
     *
     * A scan reads every page once and Pages keeps what it needs in its own cache, so during
     * a scan page files skip the per-file compiled cache: writing one PHP file per page made a
     * cold rebuild slow, and including all of them on the next rebuild filled opcache. The
     * expensive part of reading a page is the YAML parse of its frontmatter, so headers parsed
     * by the previous scan are passed in and reused whenever the frontmatter text is identical.
     * With the file records of the previous scan, a file whose time and size are unchanged is
     * not read at all: its header comes straight from the saved headers.
     *
     * @param array<string,array> $headers Headers returned by endScan() of an earlier scan.
     * @param array<string,array> $files File records returned by endScan() of an earlier scan.
     * @return bool False if a scan is already running.
     */
    public static function beginScan(array $headers = [], array $files = []): bool
    {
        if (self::$scan !== null) {
            return false;
        }

        self::$scan = ['previous' => $headers, 'current' => [], 'parsed' => 0, 'files' => $files, 'filesCurrent' => [], 'time' => time()];

        return true;
    }

    /**
     * Fast path for Pages scan: return the reused header array directly when a file's mtime
     * and size match the previous scan, avoiding CompiledMarkdownFile instantiation and free().
     *
     * @param string $filename
     * @return array|null Cached header array on hit, or null to fall back to full file load.
     * @internal
     */
    public static function getCachedScanHeader(string $filename): ?array
    {
        if (self::$scan === null || !isset(self::$scan['files'][$filename])) {
            return null;
        }

        $stat = @stat($filename);
        if ($stat === false) {
            return null;
        }

        return self::reuseScanHeader($filename, $stat);
    }

    /**
     * Reuse a previously scanned header when the file's mtime and size still match and
     * the file was not modified in the same second the previous scan recorded it.
     *
     * @param string $filename
     * @param array $stat
     * @return array|null
     */
    private static function reuseScanHeader(string $filename, array $stat): ?array
    {
        $known = self::$scan['files'][$filename] ?? null;
        if (!is_array($known) || count($known) !== 4
            || $known[0] !== $stat['mtime'] || $known[1] !== $stat['size'] || $known[0] >= $known[3]
        ) {
            return null;
        }

        $header = self::$scan['current'][$known[2]] ?? self::$scan['previous'][$known[2]] ?? null;
        if (!is_array($header)) {
            return null;
        }

        self::$scan['current'][$known[2]] = $header;
        self::$scan['filesCurrent'][$filename] = $known;

        return $header;
    }

    /**
     * End a pages scan.
     *
     * @param bool|null $changed Set to true when the returned headers differ from the ones
     *                           passed to beginScan(), so the caller only saves them when needed.
     * @param array|null $files Set to the page files this scan read or reused, with their time,
     *                          size and header key, for the next beginScan().
     * @return array<string,array> Headers used by this scan, keyed by frontmatter hash.
     */
    public static function endScan(?bool &$changed = null, ?array &$files = null): array
    {
        $scan = self::$scan;
        self::$scan = null;
        if ($scan === null) {
            $changed = false;
            $files = [];

            return [];
        }

        $files = $scan['filesCurrent'];
        $changed = $scan['parsed'] > 0 || count($scan['current']) !== count($scan['previous']);

        return $scan['current'];
    }

    /**
     * True when this file holds only its header, reused from the previous scan because the
     * file's time and size are unchanged. The frontmatter text and the markdown are read from
     * the file when they are asked for.
     *
     * @return bool
     * @internal
     */
    public function isHeaderOnly(): bool
    {
        return $this->headerOnly;
    }

    /**
     * @param array|null $var
     * @return array
     */
    public function header(?array $var = null)
    {
        if ($var !== null) {
            $this->loadFull();
        }

        return parent::header($var);
    }

    /**
     * @param string|null $var
     * @return string
     */
    public function markdown($var = null)
    {
        $this->loadFull();

        return parent::markdown($var);
    }

    /**
     * @param string|null $var
     * @return string
     */
    public function frontmatter($var = null)
    {
        $this->loadFull();

        return parent::frontmatter($var);
    }

    /**
     * @param mixed $data
     * @return void
     */
    public function save(mixed $data = null)
    {
        $this->loadFull();

        $this->saveCompiledFile($data);
    }

    /**
     * @return void
     */
    public function free()
    {
        $this->headerOnly = false;
        $this->wantsAll = false;

        parent::free();
    }

    /**
     * Replace a reused header with the whole file, before anything reads or writes the rest of it.
     *
     * @return void
     */
    private function loadFull(): void
    {
        $this->wantsAll = true;
        if ($this->headerOnly) {
            $this->headerOnly = false;
            $this->content = (array)$this->decode($this->raw());
        }
    }

    /**
     * Get setting.
     *
     * With `system.pages.frontmatter.native_yaml` on, and unless the file sets `native` itself,
     * frontmatter follows YamlFile::globalSettings() like the configuration files, so it is parsed
     * with libyaml when the yaml extension is installed. The `compat` fallback keeps its markdown
     * default (on), so a frontmatter that neither parser accepts still falls back to the
     * compatibility parser instead of failing the page.
     *
     * @param string $setting
     * @param mixed $default
     * @return mixed
     */
    public function setting($setting, $default = null)
    {
        if ($setting === 'native' && self::$nativeYaml && !isset($this->settings['native'])) {
            return YamlFile::globalSettings()['native'] ?? $default;
        }

        return parent::setting($setting, $default);
    }

    /**
     * Check contents and make sure it is in correct format.
     *
     * The frontmatter goes through the same YAML decoders as CompiledYamlFile, so a `<<`
     * key in the header would be read back as the merge key, and a binary string written
     * in flow style would be read back as YAML.
     *
     * @param mixed $var
     * @return array
     */
    protected function check($var)
    {
        $var = parent::check($var);

        YamlFormatter::assertNoMergeKeys($var['header']);
        // MarkdownFile::encode() dumps the header with inline level 20.
        YamlFormatter::assertNoInlineBinary($var['header'], 20);

        return $var;
    }

    /**
     * @return bool
     */
    protected function usesCompiledCache(): bool
    {
        return self::$scan === null;
    }

    /**
     * Read the file during a pages scan.
     *
     * When the previous scan recorded the file with the same modification time and size, and
     * the file was not modified in the second that scan read it, its header is reused without
     * opening the file. Otherwise the file is read and decoded, and recorded for the next scan.
     *
     * @return array
     */
    protected function readUncompiled(): array
    {
        if (self::$scan === null) {
            return (array)$this->decode($this->raw());
        }

        $filename = (string)$this->filename;
        $stat = @stat($filename);
        if ($stat !== false && !$this->wantsAll) {
            $header = self::reuseScanHeader($filename, $stat);
            if ($header !== null) {
                $this->headerOnly = true;

                return ['header' => $header, 'frontmatter' => null, 'markdown' => null];
            }
        }

        // Take the time and size before reading, so a write during the read shows up as a change next time.
        $this->scanKey = null;
        $content = (array)$this->decode($this->raw());
        if ($stat !== false && $this->scanKey !== null) {
            self::$scan['filesCurrent'][$filename] = [$stat['mtime'], $stat['size'], $this->scanKey, self::$scan['time']];
        }

        return $content;
    }

    /**
     * Encode contents into RAW string.
     *
     * MarkdownFile::encode() writes no frontmatter block when the header is empty, so a body
     * that starts with a `---` block of its own would be read back as the header. Such a body
     * gets an empty block in front of it to keep header and markdown apart.
     *
     * @param array $var
     * @return string
     */
    protected function encode($var)
    {
        $encoded = parent::encode($var);

        // decode() skips a BOM and whitespace before it looks for the frontmatter.
        if (empty($var['header']) && str_starts_with(ltrim($encoded, "\xef\xbb\xbf \n\r\t\v\0"), '---')) {
            $encoded = "---\n{  }\n---\n\n" . $encoded;
        }

        return $encoded;
    }

    /**
     * Decode RAW string into contents, reusing the header parsed by an earlier scan.
     *
     * @param string $var
     * @return array
     */
    protected function decode($var)
    {
        $var = (string)$var;

        // Remove UTF-8 BOM if present and normalize line endings in a single pass.
        if (str_starts_with($var, "\xef\xbb\xbf")) {
            $var = ltrim($var, "\xef\xbb\xbf");
        }
        if (str_contains($var, "\r")) {
            $var = str_replace(["\r\n", "\r"], "\n", $var);
        }

        $text = ltrim($var);
        if (!str_starts_with($text, "---\n")) {
            return ['header' => [], 'frontmatter' => '', 'markdown' => $var];
        }

        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new \RuntimeException('Failed to read the frontmatter: Malformed UTF-8 characters, possibly incorrectly encoded');
        }

        // Equivalent to `/^---\n(.+?)\n---\n{0,}(.*)$/uis` without backtracking over the body.
        $end = strpos($text, "\n---", 5);
        $limit = (int)ini_get('pcre.backtrack_limit');
        if ($end === false) {
            if ($limit > 0 && strlen($text) - 4 > $limit) {
                throw new \RuntimeException('Failed to read the frontmatter: Backtrack limit exhausted');
            }

            return ['header' => [], 'frontmatter' => '', 'markdown' => $var];
        }

        $frontmatterLen = $end - 4;
        if ($limit > 0 && $frontmatterLen > $limit) {
            throw new \RuntimeException('Failed to read the frontmatter: Backtrack limit exhausted');
        }

        $rawFrontmatter = substr($text, 4, $frontmatterLen);
        $bodyStart = $end + 4;
        $bodyStart += strspn($text, "\n", $bodyStart);
        $markdown = substr($text, $bodyStart);

        $frontmatter = str_contains($rawFrontmatter, "\n\t")
            ? str_replace("\n\t", "\n    ", $rawFrontmatter)
            : $rawFrontmatter;

        // libyaml reads plain `y`, `n`, `yes`, `no`, `on` and `off` keys as booleans, so `y: 20` would come
        // back (and be saved) as `1: 20`. Such a frontmatter is parsed by Symfony, as configuration is.
        $native = function_exists('yaml_parse') && $this->setting('native')
            && !YamlFormatter::hasBooleanLikeKey($frontmatter);
        $compat = (bool)$this->setting('compat', true);

        if (self::$scan !== null) {
            $key = hash('xxh128', $frontmatter) . ($native ? 'n' : 's') . ($compat ? 'c' : '');

            $header = self::$scan['current'][$key] ?? self::$scan['previous'][$key] ?? null;
            if (is_array($header)) {
                self::$scan['current'][$key] = $header;
                $this->scanKey = $key;

                return ['header' => $header, 'frontmatter' => $frontmatter, 'markdown' => $markdown];
            }

            $header = $this->parseFrontmatterYaml($frontmatter, $native, $compat);
            if (is_array($header)) {
                self::$scan['current'][$key] = $header;
                self::$scan['parsed']++;
                $this->scanKey = $key;
            }

            return ['header' => $header, 'frontmatter' => $frontmatter, 'markdown' => $markdown];
        }

        return [
            'header' => $this->parseFrontmatterYaml($frontmatter, $native, $compat),
            'frontmatter' => $frontmatter,
            'markdown' => $markdown,
        ];
    }

    /**
     * Parse already-extracted frontmatter YAML with the same parser precedence as MarkdownFile::decode(),
     * guarding single-line input against Compat\Yaml\Yaml::parse() treating it as a filename.
     *
     * @param string $frontmatter
     * @param bool $native
     * @param bool $compat
     * @return mixed
     */
    private function parseFrontmatterYaml(string $frontmatter, bool $native, bool $compat)
    {
        $header = false;

        if ($native) {
            $saved = @ini_get('yaml.decode_php');
            @ini_set('yaml.decode_php', '0');
            $header = @yaml_parse("---\n" . $frontmatter . "\n...");
            if ($saved !== false) {
                @ini_set('yaml.decode_php', $saved);
            }
        }

        if ($header === false) {
            try {
                $header = (array)YamlParser::parse($frontmatter);
            } catch (ParseException $e) {
                if (!$compat) {
                    throw $e;
                }
                // Static Compat\Yaml\Yaml::parse() treats a single-line string matching an
                // existing path as a file to read; append a newline so it is always parsed as YAML.
                $fallbackInput = str_contains($frontmatter, "\n") ? $frontmatter : $frontmatter . "\n";
                $header = (array)FallbackYamlParser::parse($fallbackInput);
            }
        }

        return $header;
    }
}
