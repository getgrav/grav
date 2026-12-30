<?php

/**
 * @package    Grav\Common\Helpers
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Helpers;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Page\Page;
use Grav\Common\Page\PageReadRules;
use Grav\Common\Page\Pages;
use Grav\Common\Twig\Sandbox\PageWriteGuard;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;

use function count;
use function dirname;
use function explode;
use function in_array;
use function is_file;
use function is_string;
use function pathinfo;
use function rawurldecode;
use function realpath;
use function rtrim;
use function scandir;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function strlen;
use function strncmp;
use function strtolower;
use function substr;

use const DIRECTORY_SEPARATOR;
use const PATHINFO_EXTENSION;

/**
 * Reads a file via a Grav stream URI (e.g. `theme://foo.md`) and returns its
 * contents, with the same hardening regardless of who's calling — the Twig
 * `read_file()` function and the `[read-file]` shortcode both delegate here
 * so there's exactly one place to audit.
 *
 * The defence is layered:
 *   1. Reject obviously hostile inputs (null bytes, URL encoding, backslashes,
 *      `..` segments) — cheap string checks, not the security boundary.
 *   2. Require a Grav stream URI and an allow-listed scheme.
 *   3. Require an allow-listed file extension (text/content formats only).
 *   4. Resolve via the locator, then verify the file's `realpath()` is
 *      contained inside `realpath()` of one of the stream's roots — this
 *      is the actual security boundary, immune to encoding tricks because
 *      every form of traversal collapses to a single canonical path.
 *   5. When page content names the file, read a file of another page only
 *      where content could read that page.
 *   6. Enforce a max file size.
 *
 * Behaviour is configurable under `security.read_file.*` in
 * `system/config/security.yaml`.
 */
final class FileReader
{
    /**
     * Read a file by stream URI. Returns false on any rejection — never
     * throws — so callers can render a fallback without try/catch.
     *
     * Pass $page when the URI comes from a page (its content, or a form in its
     * header). Files in that page's own folder are read as usual, and files of
     * another page only when it is published and has no access rules, the rule
     * content Twig follows (see PageWriteGuard::mayRead()), and its `permissions`
     * don't deny reading it to a group that can edit $page (see PageReadRules).
     * Without $page, the URI is one a theme or plugin wrote and no page is checked.
     *
     * @param string $uri Grav stream URI, e.g. `theme://foo.md`.
     * @param PageInterface|null $page The page that names the file.
     * @return false|string  File contents on success, false on rejection.
     */
    public static function read($uri, ?PageInterface $page = null)
    {
        if (!is_string($uri) || $uri === '') {
            return false;
        }

        // (1) Cheap input hygiene. None of these are the security boundary —
        // the canonical containment check below is — but they short-circuit
        // obvious abuse early and keep error reporting clean.
        if (str_contains($uri, "\0") || str_contains($uri, '\\')) {
            return false;
        }
        // No URL encoding inside a filesystem helper. Collapses %2e%2e%2f,
        // %252e%252e%252f, etc. — every encoded `..` fails to round-trip.
        if (rawurldecode($uri) !== $uri) {
            return false;
        }

        $grav = Grav::instance();
        /** @var UniformResourceLocator $locator */
        $locator = $grav['locator'];

        // (2) Stream-only. Raw filesystem paths are never accepted.
        if (!$locator->isStream($uri)) {
            return false;
        }

        $parts = explode('://', $uri, 2);
        if (count($parts) !== 2) {
            return false;
        }
        [$scheme, $streamPath] = $parts;

        // Reject any `..` *segment*. Substring matching is fooled by `....//`,
        // mixed separators, etc.; segment-wise comparison is bypass-proof for
        // any string that already passed the URL-decode round-trip above.
        foreach (explode('/', $streamPath) as $segment) {
            if ($segment === '..') {
                return false;
            }
        }

        /** @var Config $config */
        $config = $grav['config'];

        $allowedStreams = (array) $config->get('security.read_file.allowed_streams', [
            'theme', 'themes', 'page'
        ]);
        if (!in_array($scheme, $allowedStreams, true)) {
            return false;
        }

        // (3) Extension allow-list. Default set is text/content formats only.
        $extension = strtolower((string) pathinfo($streamPath, PATHINFO_EXTENSION));
        $allowedExtensions = (array) $config->get('security.read_file.allowed_extensions', [
            'md', 'markdown', 'txt', 'html', 'htm', 'css', 'json', 'csv', 'xml', 'svg'
        ]);
        if ($extension === '' || !in_array($extension, $allowedExtensions, true)) {
            return false;
        }

        // (4) Resolve and verify canonical containment. The trailing
        // separator in the strncmp is essential — without it,
        // `/var/grav/user/themes/quark` would prefix-match
        // `/var/grav/user/themes/quark-evil`.
        $resolved = $locator->findResource($uri);
        if (!$resolved) {
            return false;
        }
        $realFile = realpath($resolved);
        if ($realFile === false || !is_file($realFile)) {
            return false;
        }

        $contained = false;
        foreach ($locator->findResources($scheme . '://', true, true) as $root) {
            $realRoot = realpath($root);
            if ($realRoot === false) {
                continue;
            }
            $realRoot = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (strncmp($realFile . DIRECTORY_SEPARATOR, $realRoot, strlen($realRoot)) === 0) {
                $contained = true;
                break;
            }
        }
        if (!$contained) {
            return false;
        }

        // (5) Files of another page.
        if ($page !== null && !self::mayReadFor($page, $realFile)) {
            return false;
        }

        // (6) Size cap (bytes). Set to 0 to disable.
        $maxSize = (int) $config->get('security.read_file.max_size', 1048576);
        if ($maxSize > 0) {
            $size = filesize($realFile);
            if ($size === false || $size > $maxSize) {
                return false;
            }
        }

        return file_get_contents($realFile);
    }

    /**
     * Whether $page may include $file (a real path): it is in no page's folder,
     * in the folder of $page, or in the folder of a page content may read.
     */
    private static function mayReadFor(PageInterface $page, string $file): bool
    {
        $grav = Grav::instance();
        /** @var UniformResourceLocator $locator */
        $locator = $grav['locator'];
        /** @var Pages $pages */
        $pages = $grav['pages'];

        foreach ($locator->findResources('page://', true, true) as $root) {
            $realRoot = realpath($root);
            if ($realRoot === false) {
                continue;
            }
            $realRoot = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (strncmp($file, $realRoot, strlen($realRoot)) !== 0) {
                continue;
            }

            // Pages are looked up by path, spelled as on disk. A file system that
            // ignores case also opens a file by another spelling: refuse that one.
            $path = $root = rtrim($root, '/\\');
            foreach (explode('/', str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($realRoot)))) as $name) {
                if (!in_array($name, scandir($path) ?: [], true)) {
                    return false;
                }
                $path .= '/' . $name;
            }

            // The file belongs to the closest folder above it that is a page.
            $reader = $pages->get($page->path()) ?? $page;
            $owner = null;
            for ($folder = dirname($path); $folder !== $root; $folder = dirname($folder)) {
                // Pages found on disk are keyed with the separator of the system below the root.
                $candidate = $pages->get($folder)
                    ?? $pages->get($root . str_replace('/', DIRECTORY_SEPARATOR, substr($folder, strlen($root))));
                if ($candidate === null) {
                    continue;
                }
                // Not written in this language, so its header is not known here.
                if ($grav->isUntranslated($candidate)) {
                    return false;
                }
                if ($candidate->isPage()) {
                    $owner = $candidate;
                    break;
                }
            }

            if ($owner !== null && $owner === $reader) {
                return true;
            }
            if ($owner !== null && (!PageWriteGuard::mayRead($owner, $reader) || PageReadRules::isDenied($owner, $reader))) {
                return false;
            }

            // A Markdown file has a header of its own, which is not the owner's
            // when it is a translation or a second file in the folder.
            if (str_ends_with(strtolower($file), '.md')) {
                $source = new Page();
                $source->init(new \SplFileInfo($file));

                return PageWriteGuard::mayRead($source) && !PageReadRules::isDenied($source, $reader);
            }

            return true;
        }

        return true;
    }
}
