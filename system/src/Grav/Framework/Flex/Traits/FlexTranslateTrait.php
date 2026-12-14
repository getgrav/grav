<?php

declare(strict_types=1);

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex\Traits;

use Grav\Common\Data\ValidationException;
use Grav\Common\Grav;
use Grav\Framework\Flex\FlexTranslateConfig;
use InvalidArgumentException;
use RuntimeException;
use function array_key_exists;
use function is_array;
use function is_string;

/**
 * Translated content for Flex objects: fields with `translate: true` hold one value per language, stored as an
 * overlay in the object's own record (`_translations.<lang>`). See {@see FlexTranslateConfig}.
 *
 * An object read from the storage is the base object, in the source language. {@see getTranslation()} gives a
 * translated instance: a separate object whose translatable fields show the language's values (with fallback) and
 * whose shared fields are the base values. A translated instance is safe to hand to any code that saves objects:
 *
 * - its `save()` loads the stored base, writes only the translatable fields it changed into `_translations[lang]`
 *   (empty values remove a translation, the source language never gets an overlay) and saves the base, so shared
 *   fields and the other languages are never written from it;
 * - its `prepareStorage()` returns that same base row, so code that writes rows itself writes the base too;
 * - `update()` on it ignores shared fields, `delete()` on it throws, and `refresh()` refreshes the base and resolves
 *   again.
 *
 * After a translation is saved or removed, the base object it came from holds the stored overlay. A base object never
 * writes an overlay it holds only because it was loaded earlier: its `save()` writes the overlay as it is stored now,
 * except for the languages code changed on that object itself (see {@see mergeStoredTranslationOverlay()}).
 *
 * In a directory that isn't translatable every method gives a "not translated" answer and objects behave as before.
 *
 * Used by {@see \Grav\Framework\Flex\FlexObject}. Pages translate themselves (one file per language) and override all
 * of these methods with their own. FlexObject has these methods without declaring
 * {@see \Grav\Framework\Flex\Interfaces\FlexTranslateInterface}: that interface (the `flex-translate` feature) stands
 * for page-style translations, which {@see \Grav\Framework\Flex\FlexDirectory::getTranslateConfig()} leaves out and
 * the classic Admin's taxonomy field reads through a page index (`withTranslated()`). Check
 * {@see \Grav\Framework\Flex\FlexDirectory::isTranslatable()} for content translated this way.
 *
 * @since 2.2.46
 */
trait FlexTranslateTrait
{
    /** @var string|null Language of a translated instance, null for a base object. */
    private $_translationLanguage;
    /** @var bool|null Fallback setting the translated instance was resolved with. */
    private $_translationFallback;
    /** @var static|null Base object of a translated instance. */
    private $_translationBase;
    /** @var array<string,mixed> Values of the translatable fields when the instance was resolved. */
    private $_translationResolved = [];
    /** @var array<string,true> Paths set with setTranslatedValues(), stored even when equal to the resolved value. */
    private $_translationForced = [];
    /** @var array<string,array>|null Overlay of a base object as it was read from or last written to the storage. */
    private $_translationStoredOverlay;

    /**
     * Whether the object has values of its own in a language (or, with fallback, in one of the languages it falls
     * back to before the source). The source language always has them. False when the directory isn't translatable.
     *
     * @param string|null $languageCode Null for the active site language.
     * @param bool|null $fallback Null uses `system.languages.translations_fallback`.
     * @return bool
     */
    public function hasTranslation(?string $languageCode = null, ?bool $fallback = null): bool
    {
        $config = $this->getFlexDirectory()->getTranslateConfig();
        if (!$config->isEnabled()) {
            return false;
        }

        $lang = $languageCode ?? $this->getDefaultTranslationLanguage($config);
        $source = $config->getSource();
        if ($lang === $source) {
            return true;
        }

        $data = $this->getTranslationBase()->getElements();
        foreach ($config->getChain($lang, $fallback) as $code) {
            if ($code === $source) {
                break;
            }
            if ($config->hasOwnValues($data, $code)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The object in a language: a translated instance whose translatable fields are resolved along the language's
     * fallback chain (ending with the source language), and whose shared fields are the base values. The source
     * language gives the base object. Null when `$fallback` is false and the language has no values of its own.
     *
     * Without fallback, a field the language hasn't translated shows the source value.
     *
     * A directory that isn't translatable has no translations: the object itself is returned, or null without
     * fallback.
     *
     * @param string|null $languageCode Null for the active site language.
     * @param bool|null $fallback Null uses `system.languages.translations_fallback`.
     * @return static|null
     */
    public function getTranslation(?string $languageCode = null, ?bool $fallback = null)
    {
        $config = $this->getFlexDirectory()->getTranslateConfig();
        if (!$config->isEnabled()) {
            return $fallback === false ? null : $this;
        }

        $base = $this->getTranslationBase();
        $lang = $languageCode ?? $this->getDefaultTranslationLanguage($config);
        if ($lang === '' || $lang === $config->getSource()) {
            return $base;
        }

        if (!($fallback ?? $config->getFallback()) && !$config->hasOwnValues($base->getElements(), $lang)) {
            return null;
        }

        return $base->createTranslation($lang, $fallback);
    }

    /**
     * The object in a language, always: like {@see getTranslation()} with the site's fallback setting, but a language
     * without values of its own still gives a translated instance (showing the source values), so it can be read and
     * translated in that language. The source language gives the base object; a directory that isn't translatable
     * gives the object itself. This is how objects load in a content language, and the values match the ones the
     * database storage keeps per language.
     *
     * @param string $languageCode
     * @return static
     */
    public function withLanguage(string $languageCode)
    {
        $config = $this->getFlexDirectory()->getTranslateConfig();
        if (!$config->isEnabled()) {
            return $this;
        }

        $base = $this->getTranslationBase();
        if ($languageCode === '' || $languageCode === $config->getSource()) {
            return $base;
        }

        return $base->createTranslation($languageCode, null);
    }

    /**
     * Languages the object has content in: the source language first, then every supported language with values
     * of its own. Empty when the directory isn't translatable.
     *
     * @param bool $includeDefault Unused, for {@see \Grav\Framework\Flex\Interfaces\FlexTranslateInterface}.
     * @return string[]
     */
    public function getLanguages(bool $includeDefault = false): array
    {
        $config = $this->getFlexDirectory()->getTranslateConfig();
        if (!$config->isEnabled()) {
            return [];
        }

        return array_merge([$config->getSource()], $config->getTranslatedLanguages($this->getTranslationBase()->getElements()));
    }

    /**
     * The language this instance shows: its language for a translated instance, the source language for a base
     * object, '' when the directory isn't translatable.
     *
     * @return string
     */
    public function getLanguage(): string
    {
        if (null !== $this->_translationLanguage) {
            return $this->_translationLanguage;
        }

        $config = $this->getFlexDirectory()->getTranslateConfig();

        return $config->isEnabled() ? $config->getSource() : '';
    }

    /**
     * `[lang => 'complete'|'partial'|'missing']` for every supported language other than the source, see
     * {@see FlexTranslateConfig::getStatus()}. Empty when the directory isn't translatable.
     *
     * @param string[]|null $fields Only these translatable fields (the ones a caller may read); null for all.
     * @return array<string,string>
     */
    public function getTranslationStatus(?array $fields = null): array
    {
        return $this->getFlexDirectory()->getTranslateConfig()->getStatus($this->getTranslationBase()->getElements(), $fields);
    }

    /**
     * Whether this is a translated instance (from {@see getTranslation()}), not a base object.
     *
     * @return bool
     */
    public function isTranslation(): bool
    {
        return null !== $this->_translationLanguage;
    }

    /**
     * The base object: the one a translated instance was made from, or the object itself. A translated instance
     * that was unserialized loads its base from the storage.
     *
     * @return static
     */
    public function getTranslationBase()
    {
        if (null === $this->_translationLanguage) {
            return $this;
        }

        if (null === $this->_translationBase) {
            $this->_translationBase = $this->loadStoredBase();
        }

        return $this->_translationBase;
    }

    /**
     * The stored overlay as it is (every language, or one), including values of fields that are no longer
     * translatable.
     *
     * @param string|null $lang
     * @return array
     */
    public function getTranslationOverlay(?string $lang = null): array
    {
        $base = $this->getTranslationBase();
        $data = $base->getElements();
        $overlay = is_array($data[FlexTranslateConfig::KEY] ?? null) ? $data[FlexTranslateConfig::KEY] : [];
        if (null === $lang) {
            return $overlay;
        }

        return is_array($overlay[$lang] ?? null) ? $overlay[$lang] : [];
    }

    /**
     * The value of every translatable field in a language, resolved as {@see getTranslation()} resolves it:
     * `[path => value]`. The source language gives the base values. Empty when the directory isn't translatable.
     *
     * @param string $lang
     * @param bool|null $fallback
     * @return array<string,mixed>
     */
    public function getTranslatedValues(string $lang, ?bool $fallback = null): array
    {
        $config = $this->getFlexDirectory()->getTranslateConfig();
        if (!$config->isEnabled()) {
            return [];
        }

        return $config->resolveValues($this->getTranslationBase()->getElements(), $lang, $fallback);
    }

    /**
     * Set translatable values of a translated instance, and store them on save even when a value equals the one
     * the language falls back to (a brand name that stays the same in every language). Paths that aren't
     * translatable are ignored. {@see update()} stores only the values it changed.
     *
     * @param array<string,mixed> $values `[path => value]`, an empty value removes the language's own value.
     * @return $this
     * @throws RuntimeException On a base object.
     */
    public function setTranslatedValues(array $values)
    {
        if (null === $this->_translationLanguage) {
            throw new RuntimeException('Translated values can only be set on a translated object, see getTranslation()');
        }

        $config = $this->getFlexDirectory()->getTranslateConfig();
        foreach ($values as $path => $value) {
            $path = (string)$path;
            if (!$config->isField($path)) {
                continue;
            }
            if (null === $value) {
                $this->unsetNestedProperty($path);
            } else {
                $this->setNestedProperty($path, $value);
            }
            $this->_translationForced[$path] = true;
        }

        return $this;
    }

    /**
     * Remove a language's translation (every value stored for it) and save the object. The base data and the other
     * languages stay as they are. Works for a language the site no longer supports too, and on a site with one
     * language, as long as the directory has translatable fields.
     *
     * @param string $lang
     * @return bool True when there was something to remove; false in a directory without translatable fields.
     * @throws InvalidArgumentException For the source language.
     */
    public function removeTranslation(string $lang): bool
    {
        $config = $this->getFlexDirectory()->getTranslateConfig();
        if (!$config->getFields()) {
            // Pages, accounts and directories without translatable fields have no overlay to remove.
            return false;
        }
        if ($lang === '' || $lang === $config->getSource()) {
            throw new InvalidArgumentException(sprintf('The source language "%s" has no translation to remove', $lang));
        }

        $stored = $this->loadStoredBase();
        $data = $stored->getElements();
        if (!$config->getOverlay($data, $lang)) {
            return false;
        }

        $overlay = $config->getOverlay($config->withoutLanguage($data, $lang));
        $stored->setTranslationOverlay($overlay);
        $stored->save();

        $this->takeSavedBase($stored);

        return true;
    }

    /**
     * @param string $lang
     * @param bool|null $fallback
     * @return static
     */
    protected function createTranslation(string $lang, ?bool $fallback)
    {
        $directory = $this->getFlexDirectory();
        $config = $directory->getTranslateConfig();

        $elements = $config->resolve($this->getElements(), $lang, $fallback);
        $object = $directory->createObjectFromStorage(['__META' => $this->getMetaData()] + $elements, $this->hasKey() ? $this->getKey() : '');
        if (!$object instanceof static) {
            throw new RuntimeException(sprintf('Flex: %s can not be translated', $directory->getFlexType()));
        }
        if (null !== $this->storage_key) {
            $object->setStorageKey($this->storage_key);
        }

        $object->_translationLanguage = $lang;
        $object->_translationFallback = $fallback;
        $object->_translationBase = $this;
        $object->snapshotTranslation();

        return $object;
    }

    /**
     * Save a translated instance: write the translatable values it changed into the stored base's overlay and save
     * the base.
     *
     * @return $this
     */
    protected function saveTranslation()
    {
        $stored = $this->buildTranslationBase();
        $stored->save();

        $this->takeSavedBase($stored);
        $this->_original = null;
        // Show what the language resolves to now: a cleared value falls back, shared fields are the stored ones.
        $this->resolveTranslationFrom($stored);

        return $this;
    }

    /**
     * Resolve this translated instance again from a base object: its translatable fields along the language's
     * chain, its shared fields and metadata from the base.
     *
     * @param static $base
     * @return void
     */
    private function resolveTranslationFrom($base): void
    {
        $config = $this->getFlexDirectory()->getTranslateConfig();
        $elements = $config->resolve($base->getElements(), (string)$this->_translationLanguage, $this->_translationFallback);
        foreach (array_keys($elements + $this->getArrayElements()) as $property) {
            $this->unsetObjectProperty((string)$property);
        }
        $this->objectConstruct($elements, $base->hasKey() ? $base->getKey() : $this->getKey());
        $this->setMetaData($base->getMetaData());
        $this->snapshotTranslation();
    }

    /**
     * After a translation was saved or removed through `$stored` (the base read again from the storage): the base
     * object this instance came from takes the stored overlay and metadata, so reading or saving it afterwards
     * doesn't work on the overlay it held before. Its shared fields stay as they are: the translation never changed
     * them, and the base may hold edits of its own that aren't saved yet.
     *
     * @param static $stored
     * @return void
     */
    private function takeSavedBase($stored): void
    {
        $meta = $stored->getMetaData();
        $overlay = $stored->getTranslationOverlay();

        $base = null === $this->_translationLanguage ? $this : $this->_translationBase;
        if (null === $base) {
            // An unserialized translation has no base in memory: the saved one is its base from now on.
            $this->_translationBase = $base = $stored;
        } elseif ($base !== $stored) {
            $base->setTranslationOverlay($overlay);
            $base->_translationStoredOverlay = $overlay;
            $base->setMetaData($meta);
        }
        if ($base !== $this) {
            $this->setMetaData($meta);
        }
    }

    /**
     * Whether saving this object has to read the stored overlay first, see {@see mergeStoredTranslationOverlay()}:
     * a base object that is stored, in a directory with translatable fields or with an overlay in its data. A new
     * object or a copy saved under a new key writes its own overlay.
     *
     * @return bool
     */
    protected function needsStoredTranslationOverlay(): bool
    {
        if (null !== $this->_translationLanguage) {
            return false;
        }

        return ($this->_translationStoredOverlay
                || $this->hasProperty(FlexTranslateConfig::KEY)
                || $this->getFlexDirectory()->getTranslateConfig()->getFields())
            && $this->exists();
    }

    /**
     * Before a base object is written: take the overlay as it is stored now, so a base loaded before a translation
     * was saved (in this request or another one) never writes its old copy over it. Base edits don't change the
     * overlay (`update()` drops `_translations`, translations are saved through translated instances), so the
     * stored overlay is the current one. The one exception is code that changes the overlay on the base object
     * itself (the prune command): every language it changed since the object was loaded is written as the object
     * holds it, every other language as stored.
     *
     * @param array|null $row The object's stored row; null or a row with `__ERROR` (it can't be read) leaves the
     *                        object's own overlay as it is.
     * @return void
     */
    protected function mergeStoredTranslationOverlay(?array $row): void
    {
        if (null === $row || isset($row['__ERROR'])) {
            return;
        }

        $current = self::overlayOf($this->getElements());
        $loaded = $this->_translationStoredOverlay ?? $current;
        $overlay = self::overlayOf($row);
        foreach (array_keys($current + $loaded) as $lang) {
            $value = $current[$lang] ?? [];
            if ($value === ($loaded[$lang] ?? [])) {
                continue;
            }
            if ($value) {
                $overlay[$lang] = $value;
            } else {
                unset($overlay[$lang]);
            }
        }

        $this->setTranslationOverlay($overlay);
    }

    /**
     * Remember the overlay as stored: after the object was read from the storage or written to it.
     *
     * @return void
     */
    protected function rememberStoredTranslationOverlay(): void
    {
        if (null === $this->_translationLanguage) {
            $this->_translationStoredOverlay = self::overlayOf($this->getElements());
        }
    }

    /**
     * @param array $data
     * @return array<string,array>
     */
    private static function overlayOf(array $data): array
    {
        $overlay = is_array($data[FlexTranslateConfig::KEY] ?? null) ? $data[FlexTranslateConfig::KEY] : [];

        return array_filter($overlay, 'is_array');
    }

    /**
     * The base object a translated instance saves: read again from the storage, with this instance's changed
     * translatable values in its overlay.
     *
     * @return static
     */
    protected function buildTranslationBase()
    {
        $lang = (string)$this->_translationLanguage;
        $config = $this->getFlexDirectory()->getTranslateConfig();
        if (!$config->isEnabled() || !$config->isSupported($lang) || $lang === $config->getSource()) {
            throw new RuntimeException(sprintf('Flex: %s can not save a translation in "%s"', $this->getFlexType(), $lang));
        }

        $stored = $this->loadStoredBase();
        $data = $config->withValues($stored->getElements(), $lang, $this->getChangedTranslatedValues());
        $stored->setTranslationOverlay($config->getOverlay($data));

        return $stored;
    }

    /**
     * The base object as it is stored now.
     *
     * @return static
     */
    protected function loadStoredBase()
    {
        $key = $this->getStorageKey();
        if ('' === $key) {
            throw new RuntimeException(sprintf('Flex: a translation of a new %s object can not be saved: save it in its source language first', $this->getFlexType()));
        }

        $directory = $this->getFlexDirectory();
        $storage = $directory->getStorage();
        $row = $storage->readRows([$key => null])[$key] ?? null;
        if (!is_array($row) || isset($row['__ERROR'])) {
            throw new RuntimeException(sprintf('Flex: %s object %s was not found in the storage', $this->getFlexType(), $key));
        }

        $meta = is_array($row['__META'] ?? null) ? $row['__META'] : [];
        $meta += (array)($storage->getMetaData([$key])[$key] ?? []);
        $meta['storage_key'] ??= $key;
        $row['__META'] = $meta;

        $object = $directory->createObjectFromStorage($row, (string)($meta['key'] ?? $this->getKey()));
        if (!$object instanceof static) {
            throw new RuntimeException(sprintf('Flex: %s can not be translated', $directory->getFlexType()));
        }

        return $object;
    }

    /**
     * Refresh a translated instance: refresh its base and resolve the language again.
     *
     * @return bool True if the object was refreshed.
     */
    protected function refreshTranslation(): bool
    {
        $base = $this->getTranslationBase();
        if (!$base->refresh()) {
            return false;
        }

        $this->resolveTranslationFrom($base);

        return true;
    }

    /**
     * Translatable values a translated instance changed since it was resolved (or saved), and the ones set with
     * {@see setTranslatedValues()}: `[path => value]`.
     *
     * @return array<string,mixed>
     */
    protected function getChangedTranslatedValues(): array
    {
        $config = $this->getFlexDirectory()->getTranslateConfig();

        $values = [];
        foreach ($config->getFields() as $path) {
            $value = $this->getNestedProperty($path);
            if (isset($this->_translationForced[$path])
                || !array_key_exists($path, $this->_translationResolved)
                || $this->_translationResolved[$path] !== $value
            ) {
                $values[$path] = $value;
            }
        }

        return $values;
    }

    /**
     * Whether an update path may be written to this object: a translated instance takes translatable fields only.
     *
     * @param string $path Dotted path, as the blueprint flattens the data.
     * @return bool
     */
    protected function acceptsTranslatedUpdate(string $path): bool
    {
        return null === $this->_translationLanguage || null !== $this->getTranslatedFieldOf($path);
    }

    /**
     * The translatable field a path belongs to: the field itself, or one it is inside of (`contacts.*.email` and
     * `contacts.0.email` belong to `contacts`).
     *
     * @param string $path
     * @return string|null Null for a path of a shared field.
     */
    private function getTranslatedFieldOf(string $path): ?string
    {
        foreach ($this->getFlexDirectory()->getTranslateConfig()->getFields() as $field) {
            if ($path === $field || str_starts_with($path, $field . '.')) {
                return $field;
            }
        }

        return null;
    }

    /**
     * After the blueprint refused update data: a base object rethrows the refusal as it is. A translated instance is
     * refused only for values it writes: a non-empty value of a translatable field, including the items and sub-fields
     * of a translatable list (`contacts.*.email`). Clearing a required field removes the language's own value (the
     * field falls back), and shared fields are edited in the source language, so a shared field that fails a rule (a
     * required one left empty before it became required) is not the translation's to fix.
     *
     * Used by {@see \Grav\Framework\Flex\FlexObject::update()} and by {@see \Grav\Framework\Flex\FlexForm}, which
     * validates a form's data before the update.
     *
     * @param ValidationException $e
     * @param array $data The update data, nested.
     * @return void
     * @throws ValidationException
     * @internal
     */
    public function checkTranslatedUpdate(ValidationException $e, array $data): void
    {
        $messages = $e->getMessages();
        if (null === $this->_translationLanguage || !$messages) {
            throw $e;
        }

        foreach (array_keys($messages) as $name) {
            $field = $this->getTranslatedFieldOf((string)$name);
            if (null === $field || FlexTranslateConfig::isEmpty(FlexTranslateConfig::getPath($data, $field))) {
                unset($messages[$name]);
            }
        }

        if ($messages) {
            throw (new ValidationException('', 400))->setMessages($messages);
        }
    }

    /**
     * Update data for a translated instance before the blueprint filters it: an empty value of a translatable field
     * clears the language's own value (the field falls back), so it becomes null. A required field's filter would
     * otherwise turn it into a value of its type (a datetime into now, a number into 0, a list into `['']`), stored
     * as a translation. A base object gets its data back as it is.
     *
     * Used by {@see \Grav\Framework\Flex\FlexObject::update()} and by {@see \Grav\Framework\Flex\FlexForm}, which
     * filters a form's data before the update.
     *
     * @param array $data The update data, nested or with dotted keys.
     * @return array
     * @internal
     */
    public function withClearedTranslatedValues(array $data): array
    {
        if (null === $this->_translationLanguage) {
            return $data;
        }

        foreach ($this->getFlexDirectory()->getTranslateConfig()->getFields() as $path) {
            self::clearIfEmpty($data, $path);
        }

        return $data;
    }

    /**
     * @param array $data
     * @param string $path
     * @return void
     */
    private static function clearIfEmpty(array &$data, string $path): void
    {
        if (array_key_exists($path, $data)) {
            if (FlexTranslateConfig::isEmpty($data[$path])) {
                $data[$path] = null;
            }

            return;
        }

        $parts = explode('.', $path, 2);
        if (isset($parts[1]) && is_array($data[$parts[0]] ?? null)) {
            self::clearIfEmpty($data[$parts[0]], $parts[1]);
        }
    }

    /**
     * @param array $overlay
     * @return void
     */
    protected function setTranslationOverlay(array $overlay): void
    {
        if ($overlay) {
            $this->setNestedProperty(FlexTranslateConfig::KEY, $overlay);
        } else {
            $this->unsetNestedProperty(FlexTranslateConfig::KEY);
        }
    }

    /**
     * @return array|null `['language' => ..., 'fallback' => ..., 'resolved' => ...]` for a translated instance.
     */
    protected function serializeTranslation(): ?array
    {
        if (null === $this->_translationLanguage) {
            return null;
        }

        return [
            'language' => $this->_translationLanguage,
            'fallback' => $this->_translationFallback,
            'resolved' => $this->_translationResolved,
            'forced' => $this->_translationForced,
        ];
    }

    /**
     * @param mixed $data
     * @return void
     */
    protected function unserializeTranslation($data): void
    {
        if (!is_array($data) || !is_string($data['language'] ?? null) || $data['language'] === '') {
            return;
        }

        $this->_translationLanguage = $data['language'];
        $this->_translationFallback = isset($data['fallback']) ? (bool)$data['fallback'] : null;
        $this->_translationResolved = is_array($data['resolved'] ?? null) ? $data['resolved'] : [];
        $this->_translationForced = is_array($data['forced'] ?? null) ? $data['forced'] : [];
        $this->_translationBase = null;
    }

    /**
     * @return void
     */
    private function snapshotTranslation(): void
    {
        $resolved = [];
        foreach ($this->getFlexDirectory()->getTranslateConfig()->getFields() as $path) {
            $resolved[$path] = $this->getNestedProperty($path);
        }
        $this->_translationResolved = $resolved;
        $this->_translationForced = [];
    }

    /**
     * @param FlexTranslateConfig $config
     * @return string
     */
    private function getDefaultTranslationLanguage(FlexTranslateConfig $config): string
    {
        try {
            $lang = Grav::instance()['language']->getLanguage();
        } catch (\Throwable) {
            $lang = null;
        }

        return is_string($lang) && $lang !== '' ? $lang : $config->getSource();
    }
}
