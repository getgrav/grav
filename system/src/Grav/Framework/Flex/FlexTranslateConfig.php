<?php

declare(strict_types=1);

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex;

use InvalidArgumentException;
use function array_key_exists;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_string;

/**
 * How a Flex directory translates its content: the source language, the translatable fields, the site languages and
 * the fallback chain of each language. One per directory, from {@see FlexDirectory::getTranslateConfig()}.
 *
 * A directory is translatable when at least one field has `translate: true` and the site has more than one supported
 * language. Otherwise {@see isEnabled()} is false and objects behave as if there were no translations; the fields and
 * the source are still listed, so a doctor can tell what the blueprint asks for.
 *
 * Translated values live in the object's own record, under `_translations.<lang>`, with the same nesting as the base
 * data and only for translatable fields. The base data is in the source language and an overlay for the source
 * language is never stored. `''`, `null` and `[]` mean "not translated": the fallback applies.
 *
 * Every method here is pure: it reads and returns plain arrays (an object's elements, or a stored row), so storages
 * and the plugin can use it on raw data without creating objects.
 *
 * @since 2.2.46
 */
final class FlexTranslateConfig
{
    /** The reserved key holding the overlay in a stored row. */
    public const KEY = '_translations';

    /** Status of a language: every translatable field that has a source value has an own value. */
    public const COMPLETE = 'complete';
    /** Status of a language: some own values, but not for every field that has a source value. */
    public const PARTIAL = 'partial';
    /** Status of a language: no own values. */
    public const MISSING = 'missing';

    /**
     * Field types that can never be translatable: their values are keys, secrets, files or permissions, which are
     * the same in every language. Fields with `index: true` and the key field can't be translatable either.
     */
    public const REFUSED_TYPES = ['relation', 'password', '2fa_secret', 'file', 'media', 'pagemedia', 'permissions'];

    /**
     * @param bool $enabled
     * @param string $source
     * @param string[] $fields
     * @param string[] $languages
     * @param bool $fallback
     * @param array<string,string[]> $chains
     */
    private function __construct(
        private readonly bool $enabled,
        private readonly string $source,
        private readonly array $fields,
        private readonly array $languages,
        private readonly bool $fallback,
        private readonly array $chains
    ) {
    }

    /**
     * Build the settings of a directory.
     *
     * @param string[] $fields Translatable field paths (dotted names), from the normalised `data.translate.fields`.
     * @param string $source The language the base data is written in.
     * @param string[] $languages The site's supported languages.
     * @param bool $fallback Whether a missing value falls back through other languages (`system.languages.translations_fallback`).
     * @param array<string,string[]> $chains Fallback languages per language, as {@see \Grav\Common\Language\Language::getFallbackLanguages()}
     *                                       gives them. The source language is always added at the end.
     * @return self
     */
    public static function create(array $fields, string $source, array $languages, bool $fallback = true, array $chains = []): self
    {
        $fields = array_values(array_unique(array_filter(array_map('strval', $fields), static fn(string $f): bool => $f !== '')));
        $languages = array_values(array_unique(array_filter(array_map('strval', $languages), static fn(string $l): bool => $l !== '')));
        $enabled = $fields && $source !== '' && count($languages) > 1;

        $list = [];
        foreach ($languages as $lang) {
            $list[$lang] = self::buildChain($lang, $chains[$lang] ?? [], $source);
        }

        return new self($enabled, $source, $fields, $languages, $fallback, $list);
    }

    /**
     * Settings of a directory that translates nothing.
     *
     * @return self
     */
    public static function disabled(): self
    {
        return new self(false, '', [], [], true, []);
    }

    /**
     * Whether the directory is translatable: at least one translatable field and more than one site language.
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * The language of the base data (empty when the directory has no translatable fields).
     *
     * @return string
     */
    public function getSource(): string
    {
        return $this->source;
    }

    /**
     * Translatable field paths, in form order.
     *
     * @return string[]
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * The site's supported languages, the source included.
     *
     * @return string[]
     */
    public function getLanguages(): array
    {
        return $this->languages;
    }

    /**
     * The languages a translation can be written in: the supported languages without the source.
     *
     * @return string[]
     */
    public function getTargetLanguages(): array
    {
        return array_values(array_filter($this->languages, fn(string $lang): bool => $lang !== $this->source));
    }

    /**
     * Whether missing values fall back through other languages by default.
     *
     * @return bool
     */
    public function getFallback(): bool
    {
        return $this->fallback;
    }

    /**
     * @param string $path Dotted field path.
     * @return bool
     */
    public function isField(string $path): bool
    {
        return in_array($path, $this->fields, true);
    }

    /**
     * @param string $lang
     * @return bool
     */
    public function isSupported(string $lang): bool
    {
        return in_array($lang, $this->languages, true);
    }

    /**
     * The languages a value is looked up in, in order, ending with the source language. With fallback, the
     * language's fallback languages come in between; without, only the language and the source.
     *
     * @param string $lang
     * @param bool|null $fallback Null uses the site setting.
     * @return string[]
     */
    public function getChain(string $lang, ?bool $fallback = null): array
    {
        $fallback ??= $this->fallback;
        if (!$fallback) {
            return array_values(array_unique([$lang, $this->source]));
        }

        return $this->chains[$lang] ?? self::buildChain($lang, [], $this->source);
    }

    /**
     * The stored overlay as it is: every language, or one.
     *
     * @param array $data Object elements or a stored row.
     * @param string|null $lang
     * @return array
     */
    public function getOverlay(array $data, ?string $lang = null): array
    {
        $overlay = is_array($data[self::KEY] ?? null) ? $data[self::KEY] : [];
        if (null === $lang) {
            return $overlay;
        }

        return is_array($overlay[$lang] ?? null) ? $overlay[$lang] : [];
    }

    /**
     * The values a language has of its own: `[path => value]` for the translatable fields with a non-empty value.
     * The source language has none (its values are the base data).
     *
     * @param array $data
     * @param string $lang
     * @return array<string,mixed>
     */
    public function getOwnValues(array $data, string $lang): array
    {
        if ($lang === $this->source) {
            return [];
        }

        $overlay = $this->getOverlay($data, $lang);
        $values = [];
        foreach ($this->fields as $path) {
            $value = self::getPath($overlay, $path);
            if (!self::isEmpty($value)) {
                $values[$path] = $value;
            }
        }

        return $values;
    }

    /**
     * @param array $data
     * @param string $lang
     * @return bool
     */
    public function hasOwnValues(array $data, string $lang): bool
    {
        return (bool)$this->getOwnValues($data, $lang);
    }

    /**
     * The value of every translatable field in a language: its own value, else the first one along the fallback
     * chain, else the source value (null when there is none).
     *
     * @param array $data
     * @param string $lang
     * @param bool|null $fallback
     * @return array<string,mixed> `[path => value]` for every translatable field.
     */
    public function resolveValues(array $data, string $lang, ?bool $fallback = null): array
    {
        $chain = $this->getChain($lang, $fallback);
        $overlay = $this->getOverlay($data);

        $values = [];
        foreach ($this->fields as $path) {
            $value = null;
            foreach ($chain as $code) {
                if ($code === $this->source) {
                    $value = self::getPath($data, $path);
                    break;
                }
                $candidate = is_array($overlay[$code] ?? null) ? self::getPath($overlay[$code], $path) : null;
                if (!self::isEmpty($candidate)) {
                    $value = $candidate;
                    break;
                }
            }
            $values[$path] = $value;
        }

        return $values;
    }

    /**
     * The data as a language shows it: translatable fields resolved with {@see resolveValues()}, shared fields as
     * they are, and no overlay.
     *
     * @param array $data
     * @param string $lang
     * @param bool|null $fallback
     * @return array
     */
    public function resolve(array $data, string $lang, ?bool $fallback = null): array
    {
        $values = $lang === $this->source ? [] : $this->resolveValues($data, $lang, $fallback);
        unset($data[self::KEY]);

        foreach ($values as $path => $value) {
            if (null === $value) {
                continue;
            }
            self::setPath($data, $path, $value);
        }

        return $data;
    }

    /**
     * Translation status of every language other than the source: `missing` when there are no own values,
     * `complete` when every translatable field that has a source value has an own value, `partial` otherwise. Empty
     * when the directory isn't translatable.
     *
     * @param array $data
     * @param string[]|null $fields Only these translatable fields (the ones a caller may read); null for all.
     * @return array<string,string>
     */
    public function getStatus(array $data, ?array $fields = null): array
    {
        if (!$this->enabled) {
            return [];
        }

        $fields = null === $fields ? $this->fields : array_values(array_intersect($this->fields, $fields));
        $required = [];
        foreach ($fields as $path) {
            if (!self::isEmpty(self::getPath($data, $path))) {
                $required[] = $path;
            }
        }

        $status = [];
        foreach ($this->getTargetLanguages() as $lang) {
            $own = array_intersect_key($this->getOwnValues($data, $lang), array_flip($fields));
            if (!$own) {
                $status[$lang] = self::MISSING;
            } elseif (array_diff($required, array_keys($own))) {
                $status[$lang] = self::PARTIAL;
            } else {
                $status[$lang] = self::COMPLETE;
            }
        }

        return $status;
    }

    /**
     * Languages other than the source that have own values, in site order.
     *
     * @param array $data
     * @return string[]
     */
    public function getTranslatedLanguages(array $data): array
    {
        $list = [];
        foreach ($this->getTargetLanguages() as $lang) {
            if ($this->hasOwnValues($data, $lang)) {
                $list[] = $lang;
            }
        }

        return $list;
    }

    /**
     * The data with values written into a language's overlay. Only translatable fields are written (anything else
     * is ignored), an empty value removes the field's own value, and a language left with no values is removed.
     * Values of fields that are no longer translatable stay where they are.
     *
     * @param array $data
     * @param string $lang
     * @param array<string,mixed> $values `[path => value]`.
     * @return array
     * @throws InvalidArgumentException For the source language, which has no overlay.
     */
    public function withValues(array $data, string $lang, array $values): array
    {
        if ($lang === '' || $lang === $this->source) {
            throw new InvalidArgumentException(sprintf('The source language "%s" has no translation: its values are the base data', $lang));
        }

        $overlay = $this->getOverlay($data, $lang);
        foreach ($values as $path => $value) {
            $path = (string)$path;
            if (!$this->isField($path)) {
                continue;
            }
            if (self::isEmpty($value)) {
                self::unsetPath($overlay, $path);
            } else {
                self::setPath($overlay, $path, $value);
            }
        }

        return $this->withLanguageOverlay($data, $lang, $overlay);
    }

    /**
     * The data without a language's overlay.
     *
     * @param array $data
     * @param string $lang
     * @return array
     */
    public function withoutLanguage(array $data, string $lang): array
    {
        return $this->withLanguageOverlay($data, $lang, []);
    }

    /**
     * Whether a value counts as "not translated".
     *
     * @param mixed $value
     * @return bool
     */
    public static function isEmpty($value): bool
    {
        return null === $value || '' === $value || [] === $value;
    }

    /**
     * Read a dotted path from nested arrays.
     *
     * @param array $data
     * @param string $path
     * @return mixed Null when the path doesn't exist.
     */
    public static function getPath(array $data, string $path)
    {
        if (array_key_exists($path, $data)) {
            return $data[$path];
        }

        $current = $data;
        foreach (explode('.', $path) as $part) {
            if (!is_array($current) || !array_key_exists($part, $current)) {
                return null;
            }
            $current = $current[$part];
        }

        return $current;
    }

    /**
     * Write a dotted path into nested arrays.
     *
     * @param array $data
     * @param string $path
     * @param mixed $value
     * @return void
     */
    public static function setPath(array &$data, string $path, $value): void
    {
        $parts = explode('.', $path);
        $last = array_pop($parts);
        $current = &$data;
        foreach ($parts as $part) {
            if (!isset($current[$part]) || !is_array($current[$part])) {
                $current[$part] = [];
            }
            $current = &$current[$part];
        }
        $current[$last] = $value;
        unset($current);
    }

    /**
     * Remove a dotted path from nested arrays, and the parents it leaves empty.
     *
     * @param array $data
     * @param string $path
     * @return void
     */
    public static function unsetPath(array &$data, string $path): void
    {
        $parts = explode('.', $path);
        $head = array_shift($parts);
        if (!array_key_exists($head, $data)) {
            return;
        }
        if (!$parts) {
            unset($data[$head]);

            return;
        }
        if (!is_array($data[$head])) {
            return;
        }

        self::unsetPath($data[$head], implode('.', $parts));
        if ($data[$head] === []) {
            unset($data[$head]);
        }
    }

    /**
     * @param array $data
     * @param string $lang
     * @param array $overlay
     * @return array
     */
    private function withLanguageOverlay(array $data, string $lang, array $overlay): array
    {
        $all = $this->getOverlay($data);
        if ($overlay) {
            $all[$lang] = $overlay;
        } else {
            unset($all[$lang]);
        }

        if ($all) {
            $data[self::KEY] = $all;
        } else {
            unset($data[self::KEY]);
        }

        return $data;
    }

    /**
     * @param string $lang
     * @param string[] $fallbacks
     * @param string $source
     * @return string[]
     */
    private static function buildChain(string $lang, array $fallbacks, string $source): array
    {
        $chain = [$lang];
        foreach ($fallbacks as $code) {
            if (is_string($code) && $code !== '') {
                $chain[] = $code;
            }
        }
        $chain[] = $source;

        return array_values(array_unique($chain));
    }
}
