<?php

declare(strict_types=1);

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex;

use Grav\Common\Grav;
use Grav\Common\Language\Language;
use Throwable;
use function is_string;

/**
 * Language keys for the labels of a Flex directory.
 *
 * A blueprint can keep writing plain text (`title: Books`, `label: Price`); every label also has a derived key, which
 * is looked up first, so a site can translate the label without changing the blueprint:
 *
 * - `FLEX_<TYPE>.TITLE`, `FLEX_<TYPE>.DESCRIPTION`
 * - `FLEX_<TYPE>.FIELDS.<FIELD>.LABEL`, `.HELP`, `.PLACEHOLDER`, `.COLUMN` (the `list.label` hint)
 * - `FLEX_<TYPE>.FIELDS.<FIELD>.OPTIONS.<OPTION>`
 *
 * A label that is already a language key is never wrapped in a derived one: callers check {@see isKey()} first and
 * translate such a label the way they always have.
 *
 * @since 2.2.46
 */
final class FlexLabels
{
    /**
     * `FLEX_` and the type in uppercase, every character outside `A-Z0-9` turned into `_`
     * (`user-accounts` gives `FLEX_USER_ACCOUNTS`).
     */
    public static function typeKey(string $type): string
    {
        return 'FLEX_' . (string)preg_replace('/[^A-Z0-9]/', '_', strtoupper($type));
    }

    /**
     * A dotted field name as one key segment: dots become `__`, then uppercase (`header.author` gives
     * `HEADER__AUTHOR`), so a nested field never collides with a sibling key. Any other character outside `A-Z0-9_`
     * becomes `_` (`first-name` gives `FIRST_NAME`), as language keys hold only those.
     */
    public static function fieldPart(string $name): string
    {
        return (string)preg_replace('/[^A-Z0-9_]/', '_', strtoupper(str_replace('.', '__', $name)));
    }

    /**
     * An option value as one key segment: uppercase, runs of characters outside `A-Z0-9` turned into one `_`, with
     * `_` trimmed from both ends. Null when nothing is left (an option value like `-` or `!`).
     *
     * @param string|int $value
     */
    public static function optionPart($value): ?string
    {
        $part = trim((string)preg_replace('/[^A-Z0-9]+/', '_', strtoupper((string)$value)), '_');

        return $part === '' ? null : $part;
    }

    /** `FLEX_<TYPE>.TITLE` */
    public static function titleKey(string $type): string
    {
        return static::typeKey($type) . '.TITLE';
    }

    /** `FLEX_<TYPE>.DESCRIPTION` */
    public static function descriptionKey(string $type): string
    {
        return static::typeKey($type) . '.DESCRIPTION';
    }

    /**
     * `FLEX_<TYPE>.FIELDS.<FIELD>.<PART>`, where `$part` is `LABEL`, `HELP`, `PLACEHOLDER` or `COLUMN`.
     */
    public static function fieldKey(string $type, string $field, string $part): string
    {
        return static::typeKey($type) . '.FIELDS.' . static::fieldPart($field) . '.' . strtoupper($part);
    }

    /**
     * `FLEX_<TYPE>.FIELDS.<FIELD>.OPTIONS.<OPTION>`, or null when the option value gives no key segment.
     *
     * @param string|int $value
     */
    public static function optionKey(string $type, string $field, $value): ?string
    {
        $part = static::optionPart($value);

        return $part === null ? null : static::typeKey($type) . '.FIELDS.' . static::fieldPart($field) . '.OPTIONS.' . $part;
    }

    /**
     * Whether a label is a language key: it has a dot and is all uppercase (`PLUGIN_ADMIN.TITLE`). The same test the
     * API applies before it translates a label.
     */
    public static function isKey(string $text): bool
    {
        return str_contains($text, '.') && strtoupper($text) === $text;
    }

    /**
     * Translate a derived key, falling back to the label as the blueprint writes it.
     *
     * The key is looked up in `$languages` (the active site language and its fallbacks when null). On a miss the
     * fallback is returned: translated itself when it is a language key, as it is otherwise.
     *
     * @param string $key
     * @param string $fallback
     * @param string[]|null $languages
     * @param Language|null $language The language service to ask, when the caller holds one (Grav's own by default).
     * @return string
     */
    public static function resolve(string $key, string $fallback, ?array $languages = null, ?Language $language = null): string
    {
        $language ??= static::language();
        if (null === $language) {
            return $fallback;
        }

        $translated = static::lookup($language, $key, $languages);
        if (null !== $translated) {
            return $translated;
        }

        if (static::isKey($fallback)) {
            return static::lookup($language, $fallback, $languages) ?? $fallback;
        }

        return $fallback;
    }

    /**
     * @param Language $language
     * @param string $key
     * @param string[]|null $languages
     * @return string|null The translation, or null on a miss.
     */
    protected static function lookup(Language $language, string $key, ?array $languages): ?string
    {
        try {
            // Array support on, so a key that lands on a nested namespace comes back as an array and counts as a miss.
            $translated = $language->translate([$key], $languages ?: null, true);
        } catch (Throwable) {
            return null;
        }

        return is_string($translated) && $translated !== '' && $translated !== $key ? $translated : null;
    }

    protected static function language(): ?Language
    {
        try {
            $grav = Grav::instance();
            $language = isset($grav['language']) ? $grav['language'] : null;
        } catch (Throwable) {
            return null;
        }

        return $language instanceof Language ? $language : null;
    }
}
