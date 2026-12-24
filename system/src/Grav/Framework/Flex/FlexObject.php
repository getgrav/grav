<?php

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex;

use ArrayAccess;
use Exception;
use Grav\Common\Data\Blueprint;
use Grav\Common\Data\Data;
use Grav\Common\Data\ValidationException;
use Grav\Common\Debugger;
use Grav\Common\Grav;
use Grav\Common\Inflector;
use Grav\Common\Twig\Twig;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Common\Utils;
use Grav\Framework\Cache\CacheInterface;
use Grav\Framework\ContentBlock\HtmlBlock;
use Grav\Framework\Flex\Interfaces\FlexAuthorizeInterface;
use Grav\Framework\Flex\Interfaces\FlexFormInterface;
use Grav\Framework\Flex\Traits\FlexAuthorizeTrait;
use Grav\Framework\Flex\Interfaces\FlexCollectionInterface;
use Grav\Framework\Flex\Interfaces\FlexIndexInterface;
use Grav\Framework\Flex\Traits\FlexRelatedDirectoryTrait;
use Grav\Framework\Flex\Traits\FlexRelationshipsTrait;
use Grav\Framework\Flex\Traits\FlexTranslateTrait;
use Grav\Framework\Object\Access\NestedArrayAccessTrait;
use Grav\Framework\Object\Access\NestedPropertyTrait;
use Grav\Framework\Object\Access\OverloadedPropertyTrait;
use Grav\Framework\Object\Base\ObjectTrait;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use Grav\Framework\Object\Interfaces\ObjectInterface;
use Grav\Framework\Object\Property\LazyPropertyTrait;
use Psr\SimpleCache\InvalidArgumentException;
use RocketTheme\Toolbox\Event\Event;
use RuntimeException;
use Twig\Error\LoaderError;
use Twig\Error\SyntaxError;
use Twig\Template;
use Twig\TemplateWrapper;
use function array_key_exists;
use function get_class;
use function in_array;
use function is_array;
use function is_object;
use function is_scalar;
use function is_string;
use function json_encode;

/**
 * Class FlexObject
 * @package Grav\Framework\Flex
 */
class FlexObject implements FlexObjectInterface, FlexAuthorizeInterface, \Stringable
{
    use ObjectTrait;
    use LazyPropertyTrait {
        LazyPropertyTrait::__construct as private objectConstruct;
    }
    use NestedPropertyTrait;
    use OverloadedPropertyTrait;
    use NestedArrayAccessTrait;
    use FlexAuthorizeTrait;
    use FlexRelatedDirectoryTrait;
    use FlexRelationshipsTrait;
    use FlexTranslateTrait;
    /** @var FlexFormInterface[] */
    private $_forms = [];
    /** @var Blueprint[] */
    private $_blueprint = [];
    /** @var array|null */
    private $_meta;
    /** @var array|null */
    protected $_original;
    /** @var string|null */
    protected $storage_key;
    /** @var int|null */
    protected $storage_timestamp;

    /**
     * @return array
     */
    public static function getCachedMethods(): array
    {
        return [
            'getTypePrefix' => true,
            'getType' => true,
            'getFlexType' => true,
            'getFlexDirectory' => true,
            'hasFlexFeature' => true,
            'getFlexFeatures' => true,
            'getCacheKey' => true,
            'getCacheChecksum' => false,
            'getTimestamp' => true,
            'value' => true,
            'exists' => true,
            'hasProperty' => true,
            'getProperty' => true,

            // FlexAclTrait
            'isAuthorized' => 'session',
        ];
    }

    /**
     * @param array $elements
     * @param array $storage
     * @param FlexDirectory $directory
     * @param bool $validate
     * @return static
     */
    public static function createFromStorage(array $elements, array $storage, FlexDirectory $directory, bool $validate = false)
    {
        $instance = new static($elements, $storage['key'], $directory, $validate);
        $instance->setMetaData($storage);

        return $instance;
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::__construct()
     */
    public function __construct(array $elements, $key, private FlexDirectory $_flexDirectory, bool $validate = false)
    {
        if (static::class === self::class) {
            user_error('Using ' . self::class . ' directly is deprecated since Grav 1.7, use \Grav\Common\Flex\Types\Generic\GenericObject or your own class instead', E_USER_DEPRECATED);
        }

        if (isset($elements['__META'])) {
            $this->setMetaData($elements['__META']);
            unset($elements['__META']);
        }

        if ($validate) {
            // Initialize the blueprint as getBlueprint() does for update(): the directory returns it uninitialized and
            // `security@`, `scope@`, `flex-*@` and `authorize-*@` would not guard the fields of a new object.
            // This object has no state yet, so the dynamic fields are resolved against a blank object of its class.
            $blueprint = $this->getFlexDirectory()->getBlueprint();
            $blueprint->setScope('object');
            $blueprint->setObject(new static([], $key, $this->_flexDirectory));
            $blueprint->init();

            $blueprint->validate($elements, ['xss_check' => false]);

            $elements = $blueprint->filter($elements, true, true);
        }

        $this->filterElements($elements);

        $this->loadElements($elements, $key);
    }

    /**
     * Take the object's elements, as read from the storage or given to the constructor, and remember the translation
     * overlay they hold as the stored one (see {@see FlexTranslateTrait::mergeStoredTranslationOverlay()}). The
     * constructor and {@see refresh()} both load through here.
     *
     * @param array $elements
     * @param string|null $key
     * @return void
     */
    private function loadElements(array $elements, $key): void
    {
        $this->objectConstruct($elements, $key);
        $this->rememberStoredTranslationOverlay();
    }

    /**
     * {@inheritdoc}
     * @see FlexCommonInterface::hasFlexFeature()
     */
    public function hasFlexFeature(string $name): bool
    {
        return in_array($name, $this->getFlexFeatures(), true);
    }

    /**
     * {@inheritdoc}
     * @see FlexCommonInterface::hasFlexFeature()
     */
    public function getFlexFeatures(): array
    {
        $implements = class_implements($this) ?: [];

        $list = [];
        foreach ($implements as $interface) {
            if ($pos = strrpos((string) $interface, '\\')) {
                $interface = substr((string) $interface, $pos+1);
            }

            $list[] = Inflector::hyphenize(str_replace('Interface', '', $interface));
        }

        return $list;
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::getFlexType()
     */
    public function getFlexType(): string
    {
        return $this->_flexDirectory->getFlexType();
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::getFlexDirectory()
     */
    public function getFlexDirectory(): FlexDirectory
    {
        return $this->_flexDirectory;
    }

    /**
     * Refresh object from the storage.
     *
     * @param bool $keepMissing
     * @return bool True if the object was refreshed
     */
    public function refresh(bool $keepMissing = false): bool
    {
        if ($this->isTranslation()) {
            // Refresh the base and resolve the language again: the stored row is the base data.
            return $this->refreshTranslation();
        }

        $key = $this->getStorageKey();
        if ('' === $key) {
            return false;
        }

        $storage = $this->getFlexDirectory()->getStorage();
        $meta = $storage->getMetaData([$key])[$key] ?? null;

        $newChecksum = $meta['checksum'] ?? $meta['storage_timestamp'] ?? null;
        $curChecksum = $this->_meta['checksum'] ?? $this->_meta['storage_timestamp'] ?? null;

        // Check if object is up to date with the storage.
        if (null === $newChecksum || $newChecksum === $curChecksum) {
            return false;
        }

        // Get current elements (if requested).
        $current = $keepMissing ? $this->getElements() : [];
        // Get elements from the filesystem.
        $elements = $storage->readRows([$key => null])[$key] ?? null;
        if (null !== $elements) {
            $meta = $elements['__META'] ?? $meta;
            unset($elements['__META']);
            $this->filterElements($elements);
            $newKey = $meta['key'] ?? $this->getKey();
            if ($meta) {
                $this->setMetaData($meta);
            }
            // Properties which have already been loaded into their member variables would keep their old values
            // and hide the refreshed elements: unload them, so that they are loaded again from the new elements.
            foreach (array_keys($elements + $this->getArrayElements()) as $property) {
                $this->unsetObjectProperty((string)$property);
            }
            $this->loadElements($elements, $newKey);

            if ($current) {
                // Inject back elements which are missing in the filesystem. The translation overlay is not one of
                // them: it is stored data only (a translation removed in the storage stays removed).
                $data = $this->getBlueprint()->flattenData($current);
                foreach ($data as $property => $value) {
                    $property = (string)$property;
                    if ($property === FlexTranslateConfig::KEY || str_starts_with($property, FlexTranslateConfig::KEY . '.')) {
                        continue;
                    }
                    if (!str_contains($property, '.')) {
                        $this->defProperty($property, $value);
                    } else {
                        $this->defNestedProperty($property, $value);
                    }
                }
            }

            /** @var Debugger $debugger */
            $debugger = Grav::instance()['debugger'];
            $debugger->addMessage("Refreshed {$this->getFlexType()} object {$this->getKey()}", 'debug');
        }

        return true;
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::getTimestamp()
     */
    public function getTimestamp(): int
    {
        return $this->_meta['storage_timestamp'] ?? 0;
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::getCacheKey()
     */
    public function getCacheKey(): string
    {
        $key = $this->hasKey() ? $this->getTypePrefix() . $this->getFlexType() . '.' . $this->getKey() : '';

        // A translated instance shows other values than its base: it gets a cache key (and rendered output) of its own.
        return $key !== '' && $this->isTranslation() ? $key . '.' . $this->getLanguage() : $key;
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::getCacheChecksum()
     */
    public function getCacheChecksum(): string
    {
        return (string)($this->_meta['checksum'] ?? $this->getTimestamp());
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::search()
     */
    public function search(string $search, $properties = null, ?array $options = null): float
    {
        $directory = $this->getFlexDirectory();
        $properties = $directory->getSearchProperties($properties);
        $options = $directory->getSearchOptions($options);

        $weight = 0;
        foreach ($properties as $property) {
            if (strpos((string) $property, '.')) {
                $weight += $this->searchNestedProperty($property, $search, $options);
            } else {
                $weight += $this->searchProperty($property, $search, $options);
            }
        }

        return $weight > 0 ? min($weight, 1) : 0;
    }

    /**
     * {@inheritdoc}
     * @see ObjectInterface::getFlexKey()
     */
    public function getKey()
    {
        return (string)$this->_key;
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::getFlexKey()
     */
    public function getFlexKey(): string
    {
        $key = $this->_meta['flex_key'] ?? null;

        if (!$key && '' !== ($key = $this->getStorageKey())) {
            $key = $this->_flexDirectory->getFlexType() . '.obj:' . $key;
        }

        return (string)$key;
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::getStorageKey()
     */
    public function getStorageKey(): string
    {
        return (string)($this->storage_key ?? $this->_meta['storage_key'] ?? null);
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::getMetaData()
     */
    public function getMetaData(): array
    {
        return $this->_meta ?? [];
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::exists()
     */
    public function exists(): bool
    {
        $key = $this->getStorageKey();

        // Empty string means no key: '0' is a key like any other.
        return '' !== $key && $this->getFlexDirectory()->getStorage()->hasKey($key);
    }

    /**
     * @param string $property
     * @param string $search
     * @param array|null $options
     * @return float
     */
    public function searchProperty(string $property, string $search, ?array $options = null): float
    {
        $options ??= (array)$this->getFlexDirectory()->getConfig('data.search.options');
        $value = $this->getProperty($property);

        return $this->searchValue($property, $value, $search, $options);
    }

    /**
     * @param string $property
     * @param string $search
     * @param array|null $options
     * @return float
     */
    public function searchNestedProperty(string $property, string $search, ?array $options = null): float
    {
        $options ??= (array)$this->getFlexDirectory()->getConfig('data.search.options');
        if ($property === 'key') {
            $value = $this->getKey();
        } else {
            $value = $this->getNestedProperty($property);
        }

        return $this->searchValue($property, $value, $search, $options);
    }

    /**
     * @param string $name
     * @param string $search
     * @param array|null $options
     * @return float
     */
    protected function searchValue(string $name, mixed $value, string $search, ?array $options = null): float
    {
        $options ??= [];

        // Ignore empty search strings.
        $search = trim($search);
        if ($search === '') {
            return 0;
        }

        // Search only non-empty string values.
        if (!is_string($value) || $value === '') {
            return 0;
        }

        $caseSensitive = $options['case_sensitive'] ?? false;

        $tested = false;
        if (($tested |= !empty($options['same_as']))) {
            if ($caseSensitive) {
                if ($value === $search) {
                    return (float)$options['same_as'];
                }
            } elseif (mb_strtolower($value) === mb_strtolower($search)) {
                return (float)$options['same_as'];
            }
        }
        if (($tested |= !empty($options['starts_with'])) && Utils::startsWith($value, $search, $caseSensitive)) {
            return (float)$options['starts_with'];
        }
        if (($tested |= !empty($options['ends_with'])) && Utils::endsWith($value, $search, $caseSensitive)) {
            return (float)$options['ends_with'];
        }
        if ((!$tested || !empty($options['contains'])) && Utils::contains($value, $search, $caseSensitive)) {
            return (float)($options['contains'] ?? 1);
        }

        return 0;
    }

    /**
     * Get original data before update
     *
     * @return array
     */
    public function getOriginalData(): array
    {
        return $this->_original ?? [];
    }

    /**
     * Get diff array from the object.
     *
     * @return array
     */
    public function getDiff(): array
    {
        $blueprint = $this->getBlueprint();

        $flattenOriginal = $blueprint->flattenData($this->getOriginalData());
        $flattenElements = $blueprint->flattenData($this->getElements());
        $removedElements = array_diff_key($flattenOriginal, $flattenElements);
        $diff = [];

        // Include all added or changed keys.
        foreach ($flattenElements as $key => $value) {
            $orig = $flattenOriginal[$key] ?? null;
            if ($orig !== $value) {
                $diff[$key] = ['old' => $orig, 'new' => $value];
            }
        }

        // Include all removed keys.
        foreach ($removedElements as $key => $value) {
            $diff[$key] = ['old' => $value, 'new' => null];
        }

        return $diff;
    }

    /**
     * Get any changes from the object.
     *
     * @return array
     */
    public function getChanges(): array
    {
        $diff = $this->getDiff();

        $data = new Data();
        foreach ($diff as $key => $change) {
            $data->set($key, $change['new']);
        }

        return $data->toArray();
    }

    /**
     * @return string
     */
    protected function getTypePrefix(): string
    {
        return 'o.';
    }

    /**
     * Alias of getBlueprint()
     *
     * @return Blueprint
     * @deprecated 1.6 Admin compatibility
     */
    public function blueprints()
    {
        return $this->getBlueprint();
    }

    /**
     * @param string|null $namespace
     * @return CacheInterface
     */
    public function getCache(?string $namespace = null)
    {
        return $this->_flexDirectory->getCache($namespace);
    }

    /**
     * @param string|null $key
     * @return $this
     */
    public function setStorageKey($key = null)
    {
        $this->storage_key = $key ?? '';

        return $this;
    }

    /**
     * @param int $timestamp
     * @return $this
     */
    public function setTimestamp($timestamp = null)
    {
        $this->storage_timestamp = $timestamp ?? time();

        return $this;
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::render()
     */
    public function render(?string $layout = null, array $context = [])
    {
        if (!$layout) {
            $config = $this->getTemplateConfig();
            $layout = $config['object']['defaults']['layout'] ?? 'default';
        }

        $type = $this->getFlexType();

        $grav = Grav::instance();

        /** @var Debugger $debugger */
        $debugger = $grav['debugger'];
        $debugger->startTimer('flex-object-' . ($debugKey =  uniqid($type, false)), 'Render Object ' . $type . ' (' . $layout . ')');

        $key = $this->getCacheKey();

        // Disable caching if context isn't all scalars.
        if ($key) {
            foreach ($context as $value) {
                if (!is_scalar($value)) {
                    $key = '';
                    break;
                }
            }
        }

        if ($key) {
            // Create a new key which includes layout and context.
            $key = md5($key . '.' . $layout . json_encode($context));
            $cache = $this->getCache('render');
        } else {
            $cache = null;
        }

        try {
            $data = $cache ? $cache->get($key) : null;

            $block = $data ? HtmlBlock::fromArray($data) : null;
        } catch (InvalidArgumentException|\InvalidArgumentException $e) {
            $debugger->addException($e);

            $block = null;
        }

        $checksum = $this->getCacheChecksum();
        if ($block && $checksum !== $block->getChecksum()) {
            $block = null;
        }

        if (!$block) {
            $block = HtmlBlock::create($key ?: null);
            $block->setChecksum($checksum);
            if (!$cache) {
                $block->disableCache();
            }

            $event = new Event([
                'type' => 'flex',
                'directory' => $this->getFlexDirectory(),
                'object' => $this,
                'layout' => &$layout,
                'context' => &$context
            ]);
            $this->triggerEvent('onRender', $event);

            $output = $this->getTemplate($layout)->render(
                [
                    'grav' => $grav,
                    'config' => $grav['config'],
                    'block' => $block,
                    'directory' => $this->getFlexDirectory(),
                    'object' => $this,
                    'layout' => $layout
                ] + $context
            );

            if ($debugger->flexRenderHints()) {
                $name = $this->getKey() . ' (' . $type . ')';
                $output = "\n<!-- START {$name} object -->\n{$output}\n<!-- END {$name} object -->\n";
            }

            $block->setContent($output);

            try {
                $cache && $block->isCached() && $cache->set($key, $block->toArray());
            } catch (InvalidArgumentException $e) {
                $debugger->addException($e);
            }
        }

        $debugger->stopTimer('flex-object-' . $debugKey);

        return $block;
    }

    /**
     * @return array
     */
    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        return $this->getElements();
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::prepareStorage()
     */
    public function prepareStorage(): array
    {
        if ($this->isTranslation()) {
            // A translated instance is stored as its base: the stored base row with this language's values in its
            // overlay. Its own elements (shared fields included) are never written as the base data.
            return $this->buildTranslationBase()->prepareStorage();
        }

        return ['__META' => $this->getMetaData()] + $this->getElements();
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::update()
     */
    public function update(array $data, array $files = [])
    {
        // Where the object is stored is not the submitter's to choose: the storage key follows from the key field
        // or from the storage itself, as in PageObject::update() and UserObject::update().
        unset($data['storage_key'], $data['__META']);

        // The translation overlay is written through translated instances only: neither the whole value nor a dotted
        // path into it (`_translations.fr`, which update() would set as a nested property) is taken from the data.
        // The key is reserved in every directory, so this needs no look at the directory or the object.
        if ($data) {
            foreach (array_keys($data) as $name) {
                $name = (string)$name;
                if ($name === FlexTranslateConfig::KEY || str_starts_with($name, FlexTranslateConfig::KEY . '.')) {
                    unset($data[$name]);
                }
            }
        }

        if ($data) {
            // Get currently stored data.
            $elements = $this->getElements();

            // Store original version of the object.
            if ($this->_original === null) {
                $this->_original = $elements;
            }

            $blueprint = $this->getBlueprint();

            // Process updated data through the object filters.
            $this->filterElements($data);

            // Merge existing object to the test data to be validated.
            $test = $blueprint->mergeData($elements, $data);

            // Validate and filter elements and throw an error if any issues were found.
            try {
                $blueprint->validate($test + ['storage_key' => $this->getStorageKey(), 'timestamp' => $this->getTimestamp()], ['xss_check' => false]);
            } catch (ValidationException $e) {
                // A translated instance is checked only on the values it writes, see checkTranslatedUpdate().
                $this->checkTranslatedUpdate($e, $data);
            }
            $data = $blueprint->filter($this->withClearedTranslatedValues($data), true, true);

            // Finally update the object.
            $flattenData = $blueprint->flattenData($data);
            foreach ($flattenData as $key => $value) {
                if (!$this->acceptsTranslatedUpdate((string)$key)) {
                    // A translated instance takes translatable fields only: shared fields are edited in the source language.
                    continue;
                }
                if ($value === null) {
                    $this->unsetNestedProperty($key);
                } else {
                    $this->setNestedProperty($key, $value);
                }
            }
        }

        // Media is shared by every language: a translated instance takes no file changes, as it takes no shared
        // fields, so it never holds files its save() doesn't write. Files are changed in the source language.
        if ($files && !$this->isTranslation() && method_exists($this, 'setUpdatedMedia')) {
            $this->setUpdatedMedia($files);
        }

        return $this;
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::create()
     */
    public function create(?string $key = null)
    {
        if (null !== $key && '' !== $key) {
            $this->setStorageKey($key);
        }

        if ($this->exists()) {
            throw new RuntimeException('Cannot create new object (Already exists)');
        }

        return $this->save();
    }

    /**
     * @param string|null $key
     * @return FlexObject|FlexObjectInterface
     */
    public function createCopy(?string $key = null)
    {
        $this->markAsCopy();

        return $this->create($key);
    }

    /**
     * @param UserInterface|null $user
     */
    public function check(?UserInterface $user = null): void
    {
        // Check if the user has permissions to save this object. Like in isAuthorized(), missing user means the active user.
        if (!$this->isAuthorized('save', null, $user)) {
            throw new \RuntimeException('Forbidden', 403);
        }
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::save()
     */
    public function save()
    {
        if ($this->isTranslation()) {
            // Saves the base object, with this language's changed values in its overlay.
            return $this->saveTranslation();
        }

        $this->triggerEvent('onBeforeSave');

        $storage = $this->getFlexDirectory()->getStorage();

        $storageKey = $this->getStorageKey();
        if ('' === $storageKey) {
            $storageKey = '@@' . spl_object_id($this);
        }

        if ($this->needsStoredTranslationOverlay()) {
            $this->mergeStoredTranslationOverlay($storage->readRows([$storageKey => null])[$storageKey] ?? null);
        }

        $row = $this->prepareStorage();

        // A new object must not replace an existing one: being allowed to create is not being allowed to update.
        // The storage names the row after its key field whenever the row has one, so that is the key to check.
        if (!isset($row['__META']['storage_key'])) {
            $newKey = (string)($row[$storage->getKeyField()] ?? $this->getStorageKey());
            if (method_exists($storage, 'normalizeKey')) {
                $newKey = $storage->normalizeKey($newKey);
            }
            if ($newKey !== '' && $storage->hasKey($newKey)) {
                throw new RuntimeException('Cannot create new object (Already exists)');
            }
            // Tells a storage that can create atomically (a database) to insert rather than overwrite, so a create
            // that races another one with the same key fails instead of replacing it. File storages ignore it.
            $row['__META']['create'] = true;
        }

        $result = $storage->replaceRows([$storageKey => $row]);

        $this->storageWritten($result);
        $this->rememberStoredTranslationOverlay();

        // FIXME: For some reason locator caching isn't cleared for the file, investigate!
        $locator = Grav::instance()['locator'];
        $locator->clearCache();

        if (method_exists($this, 'saveUpdatedMedia')) {
            $this->saveUpdatedMedia();
        }

        try {
            $this->getFlexDirectory()->reloadIndex();
            if (method_exists($this, 'clearMediaCache')) {
                $this->clearMediaCache();
            }
        } catch (Exception $e) {
            /** @var Debugger $debugger */
            $debugger = Grav::instance()['debugger'];
            $debugger->addException($e);

            // Caching failed, but we can ignore that for now.
        }

        $this->triggerEvent('onAfterSave');

        return $this;
    }

    /**
     * Save stored objects of one directory with a single storage write, as {@see save()} saves one: each object's
     * `onBeforeSave` and `onAfterSave` fire, and its metadata, key and media are brought up to date. The index is
     * reloaded once (or marked for reload while the directory defers it), also when the write fails part way.
     *
     * @param FlexDirectory $directory
     * @param FlexObject[] $objects Objects of the directory that are already stored (their metadata has a storage
     *                              key) and that {@see save()} saves: no class with its own save().
     * @return void
     * @internal Use {@see FlexDirectory::saveObjects()}.
     */
    public static function saveStoredObjects(FlexDirectory $directory, array $objects): void
    {
        if (!$objects) {
            return;
        }

        $storage = $directory->getStorage();
        $rows = [];
        $overlays = [];
        foreach ($objects as $object) {
            $object->triggerEvent('onBeforeSave');
            if ($object->needsStoredTranslationOverlay()) {
                $overlays[$object->getStorageKey()] = null;
            }
        }
        // One read for the stored overlays, see mergeStoredTranslationOverlay().
        $stored = $overlays ? $storage->readRows($overlays) : [];
        foreach ($objects as $object) {
            $storageKey = $object->getStorageKey();
            if (array_key_exists($storageKey, $overlays)) {
                $object->mergeStoredTranslationOverlay($stored[$storageKey] ?? null);
            }
            $rows[$storageKey] = $object->prepareStorage();
        }

        // The storage writes row by row: when it fails part way, the rows before are stored. So the index and the
        // caches are rebuilt whatever happens from here on.
        try {
            $result = $storage->replaceRows($rows);

            foreach ($objects as $object) {
                $storageKey = $object->getStorageKey();
                $object->storageWritten(array_key_exists($storageKey, $result) ? [$storageKey => $result[$storageKey]] : []);
                $object->rememberStoredTranslationOverlay();
            }

            Grav::instance()['locator']->clearCache();

            foreach ($objects as $object) {
                if (method_exists($object, 'saveUpdatedMedia')) {
                    $object->saveUpdatedMedia();
                }
            }
        } finally {
            Grav::instance()['locator']->clearCache();
            try {
                $directory->reloadIndex();
                foreach ($objects as $object) {
                    if (method_exists($object, 'clearMediaCache')) {
                        $object->clearMediaCache();
                    }
                }
            } catch (Exception $e) {
                /** @var Debugger $debugger */
                $debugger = Grav::instance()['debugger'];
                $debugger->addException($e);
            }
        }

        foreach ($objects as $object) {
            $object->triggerEvent('onAfterSave');
        }
    }

    /**
     * Take what the storage answered for this object's row: its metadata, storage key and key.
     *
     * @param array $result `[storage key => row]` as the storage returned it.
     * @return void
     */
    private function storageWritten(array $result): void
    {
        if (method_exists($this, 'clearMediaCache')) {
            $this->clearMediaCache();
        }

        $value = reset($result);
        $meta = $value['__META'] ?? null;
        if ($meta) {
            /** @phpstan-var class-string $indexClass */
            $indexClass = $this->getFlexDirectory()->getIndexClass();
            $indexClass::updateObjectMeta($meta, $value, $this->getFlexDirectory()->getStorage());
            $this->_meta = $meta;
        }

        if ($value) {
            $storageKey = $meta['storage_key'] ?? (string)key($result);
            if ($storageKey !== '') {
                $this->setStorageKey($storageKey);
            }

            $newKey = $meta['key'] ?? ($this->hasKey() ? $this->getKey() : null);
            $this->setKey($newKey ?? $storageKey);
        }
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::delete()
     */
    public function delete()
    {
        if ($this->isTranslation()) {
            throw new RuntimeException(sprintf('Flex: a translated %s object can not be deleted: delete its base object, or remove the translation with removeTranslation()', $this->getFlexType()));
        }

        if (!$this->exists()) {
            return $this;
        }

        // Relations first: throws before anything is written when a `restrict` relation blocks the delete, clears
        // `nullify` references and deletes `cascade` children. A cascade of a running plan was planned already.
        if (!FlexDeletePlan::isRunning($this)) {
            FlexDeletePlan::create($this)->execute();
        }

        $this->triggerEvent('onBeforeDelete');

        $this->getFlexDirectory()->getStorage()->deleteRows([$this->getStorageKey() => $this->prepareStorage()]);

        try {
            $this->getFlexDirectory()->reloadIndex();
            if (method_exists($this, 'clearMediaCache')) {
                $this->clearMediaCache();
            }
        } catch (Exception $e) {
            /** @var Debugger $debugger */
            $debugger = Grav::instance()['debugger'];
            $debugger->addException($e);

            // Caching failed, but we can ignore that for now.
        }

        $this->triggerEvent('onAfterDelete');

        return $this;
    }

    /**
     * Identifiers for a relation, used by {@see getRelationships()}: one `FlexIdentifier` (or null) for a single
     * relation, a list in stored order for a multiple one.
     *
     * @param string $name
     * @return FlexIdentifier|FlexIdentifier[]|null
     * @internal
     */
    public function initRelationship(string $name)
    {
        $relation = $this->getFlexDirectory()->getRelation($name);
        if (null === $relation) {
            throw new \InvalidArgumentException(sprintf('%s: Relationship %s does not exist', $this->getFlexType(), $name));
        }

        $list = [];
        foreach ($this->getRelationKeys($name) as $key) {
            $list[] = new FlexIdentifier($key, $relation->targetType, 'key');
        }

        return $relation->multiple ? $list : ($list[0] ?? null);
    }

    /**
     * Keys a relation field of this object holds, in stored order.
     *
     * @param string $name Relation name (the dotted field name).
     * @return string[]
     */
    public function getRelationKeys(string $name): array
    {
        $relation = $this->getRelationOrFail($name);

        return FlexRelation::keysFromValue($this->getNestedProperty($relation->field), $relation->multiple);
    }

    /**
     * The object a relation field points at (single relation), or the objects in stored order (multiple relation).
     * Missing keys are skipped. All keys are loaded in one batch; after `preloadRelated()` on a collection this reads
     * from memory. Outside the admin the target directory's `site.filter`s apply, as in `getCollection()`.
     *
     * Permissions are not checked here, as with `$directory->getObject()`: PHP and Twig are trusted code.
     *
     * @param string $name Relation name (the dotted field name).
     * @return FlexObjectInterface|FlexCollectionInterface|null
     */
    public function related(string $name)
    {
        $relation = $this->getRelationOrFail($name);
        $keys = $this->getRelationKeys($name);

        /** @var Flex $flex */
        $flex = Grav::instance()['flex'];
        $target = $flex->getDirectory($relation->targetType);
        if (null === $target) {
            return null;
        }
        if (!$keys) {
            // Nothing to resolve: the target index isn't touched.
            return $relation->multiple ? $target->createCollection([], 'key') : null;
        }

        $collection = $target->getCollection($keys, 'key');
        if ($collection instanceof FlexIndexInterface) {
            $collection = $collection->getCollection();
        }
        // Keep the stored order whatever the site filters did.
        $collection = $collection->select($keys);

        if (!$relation->multiple) {
            return $keys ? $collection->get($keys[0]) : null;
        }

        return $collection;
    }

    /**
     * The objects pointing at this one through a reverse relation, read from the source index (no objects are
     * loaded when the field is an index field), or found by the source storage when it answers queries itself. Outside the admin the source directory's `site.filter`s apply.
     *
     * @param string $inverse Inverse name: the relation's `inverse`, by default the source type (`books`).
     * @return FlexIndexInterface
     */
    public function referencedBy(string $inverse): FlexIndexInterface
    {
        /** @var Flex $flex */
        $flex = Grav::instance()['flex'];
        $relations = $flex->getInverseRelations($this->getFlexType());
        $relation = $relations[$inverse] ?? null;
        $source = $relation ? $flex->getDirectory($relation->sourceType) : null;
        if (null === $relation || null === $source) {
            throw new \InvalidArgumentException(sprintf('%s: No relation "%s" points at this type; valid names: %s', $this->getFlexType(), $inverse, $relations ? implode(', ', array_keys($relations)) : 'none'));
        }

        // A queryable storage (a database) finds them itself; otherwise, or when it can't answer, the source index.
        $index = $source->queryIndex(new FlexStorageQuery([['field' => $relation->field, 'op' => 'eq', 'value' => (string)$this->getKey()]]))
            ?? $source->getIndex()->filterBy([$relation->field => $this->getKey()]);
        if (!Utils::isAdminPlugin()) {
            foreach ((array)$source->getConfig('site.filter', []) as $filter) {
                $index = $index->{$filter}();
            }
        }

        return $index->getIndex();
    }

    /**
     * @param string $name
     * @return FlexRelation
     */
    protected function getRelationOrFail(string $name): FlexRelation
    {
        $directory = $this->getFlexDirectory();
        $relation = $directory->getRelation($name);
        if (null === $relation) {
            $names = array_keys($directory->getRelations());
            throw new \InvalidArgumentException(sprintf('%s: Relation "%s" does not exist; valid names: %s', $this->getFlexType(), $name, $names ? implode(', ', $names) : 'none'));
        }

        return $relation;
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::getBlueprint()
     */
    public function getBlueprint(string $name = '')
    {
        if (!isset($this->_blueprint[$name])) {
            $blueprint = $this->doGetBlueprint($name);
            $blueprint->setScope('object');
            $blueprint->setObject($this);

            $this->_blueprint[$name] = $blueprint->init();
        }

        return $this->_blueprint[$name];
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::getForm()
     */
    public function getForm(string $name = '', ?array $options = null)
    {
        $hash = $name . '-' . md5(json_encode($options, JSON_THROW_ON_ERROR));
        if (!isset($this->_forms[$hash])) {
            $this->_forms[$hash] = $this->createFormObject($name, $options);
        }

        return $this->_forms[$hash];
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::getDefaultValue()
     */
    public function getDefaultValue(string $name, ?string $separator = null)
    {
        $separator = $separator ?: '.';
        $path = explode($separator, $name);
        $offset = array_shift($path);

        $current = $this->getDefaultValues();

        if (!isset($current[$offset])) {
            return null;
        }

        $current = $current[$offset];

        while ($path) {
            $offset = array_shift($path);

            if ((is_array($current) || $current instanceof ArrayAccess) && isset($current[$offset])) {
                $current = $current[$offset];
            } elseif (is_object($current) && isset($current->{$offset})) {
                $current = $current->{$offset};
            } else {
                return null;
            }
        };

        return $current;
    }

    /**
     * @return array
     */
    public function getDefaultValues(): array
    {
        return $this->getBlueprint()->getDefaults();
    }

    /**
     * {@inheritdoc}
     * @see FlexObjectInterface::getFormValue()
     */
    public function getFormValue(string $name, $default = null, ?string $separator = null)
    {
        if ($name === 'storage_key') {
            return $this->getStorageKey();
        }
        if ($name === 'storage_timestamp') {
            return $this->getTimestamp();
        }

        return $this->getNestedProperty($name, $default, $separator);
    }

    /**
     * @param FlexDirectory $directory
     */
    public function setFlexDirectory(FlexDirectory $directory): void
    {
        $this->_flexDirectory = $directory;
    }

    /**
     * Returns a string representation of this object.
     *
     * @return string
     */
    #[\ReturnTypeWillChange]
    public function __toString(): string
    {
        return $this->getFlexKey();
    }

    /**
     * @return array
     */
    #[\ReturnTypeWillChange]
    public function __debugInfo()
    {
        return [
            'type:private' => $this->getFlexType(),
            'storage_key:protected' => $this->getStorageKey(),
            'storage_timestamp:protected' => $this->getTimestamp(),
            'key:private' => $this->getKey(),
            'elements:private' => $this->getElements(),
            'storage:private' => $this->getMetaData()
        ];
    }

    /**
     * Clone object.
     */
    #[\ReturnTypeWillChange]
    public function __clone()
    {
        // Allows future compatibility as parent::__clone() works.
    }

    protected function markAsCopy(): void
    {
        $meta = $this->getMetaData();
        $meta['copy'] = true;
        $this->_meta = $meta;
    }

    /**
     * @param string $name
     * @return Blueprint
     */
    protected function doGetBlueprint(string $name = ''): Blueprint
    {
        return $this->_flexDirectory->getBlueprint($name ? '.' . $name : $name);
    }

    /**
     * @param array $meta
     */
    protected function setMetaData(array $meta): void
    {
        $this->_meta = $meta;
    }

    /**
     * @return array
     */
    protected function doSerialize(): array
    {
        $serialized = [
            'type' => $this->getFlexType(),
            'key' => $this->getKey(),
            'elements' => $this->getElements(),
            'storage' => $this->getMetaData()
        ];

        $translation = $this->serializeTranslation();
        if (null !== $translation) {
            $serialized['translation'] = $translation;
        }

        return $serialized;
    }

    /**
     * @param array $serialized
     * @param FlexDirectory|null $directory
     * @return void
     */
    protected function doUnserialize(array $serialized, ?FlexDirectory $directory = null): void
    {
        $type = $serialized['type'] ?? 'unknown';

        if (!isset($serialized['key'], $serialized['type'], $serialized['elements'])) {
            throw new \InvalidArgumentException("Cannot unserialize '{$type}': Bad data");
        }

        if (null === $directory) {
            $directory = $this->getFlexContainer()->getDirectory($type);
            if (!$directory) {
                throw new \InvalidArgumentException("Cannot unserialize Flex type '{$type}': Directory not found");
            }
        }

        $this->setFlexDirectory($directory);
        $this->setMetaData($serialized['storage']);
        $this->setKey($serialized['key']);
        $this->setElements($serialized['elements']);
        $this->unserializeTranslation($serialized['translation'] ?? null);
        $this->rememberStoredTranslationOverlay();
    }

    /**
     * @return array
     */
    protected function getTemplateConfig()
    {
        $config = $this->getFlexDirectory()->getConfig('site.templates', []);
        $defaults = array_replace($config['defaults'] ?? [], $config['object']['defaults'] ?? []);
        $config['object']['defaults'] = $defaults;

        return $config;
    }

    /**
     * @param string $layout
     * @return array
     */
    protected function getTemplatePaths(string $layout): array
    {
        $config = $this->getTemplateConfig();
        $type = $this->getFlexType();
        $defaults = $config['object']['defaults'] ?? [];

        $ext = $defaults['ext'] ?? '.html.twig';
        $types = array_unique(array_merge([$type], (array)($defaults['type'] ?? null)));
        $paths = $config['object']['paths'] ?? [
                'flex/{TYPE}/object/{LAYOUT}{EXT}',
                'flex-objects/layouts/{TYPE}/object/{LAYOUT}{EXT}'
            ];
        $table = ['TYPE' => '%1$s', 'LAYOUT' => '%2$s', 'EXT' => '%3$s'];

        $lookups = [];
        foreach ($paths as $path) {
            $path = Utils::simpleTemplate($path, $table);
            foreach ($types as $type) {
                $lookups[] = sprintf($path, $type, $layout, $ext);
            }
        }

        return array_unique($lookups);
    }

    /**
     * Filter data coming to constructor or $this->update() request.
     *
     * NOTE: The incoming data can be an arbitrary array so do not assume anything from its content.
     *
     * @param array $elements
     */
    protected function filterElements(array &$elements): void
    {
        if (isset($elements['storage_key'])) {
            $elements['storage_key'] = trim((string) $elements['storage_key']);
        }
        if (isset($elements['storage_timestamp'])) {
            $elements['storage_timestamp'] = (int)$elements['storage_timestamp'];
        }

        unset($elements['_post_entries_save']);
    }

    /**
     * This methods allows you to override form objects in child classes.
     *
     * @param string $name Form name
     * @param array|null $options Form optiosn
     * @return FlexFormInterface
     */
    protected function createFormObject(string $name, ?array $options = null)
    {
        return new FlexForm($name, $this, $options);
    }

    /**
     * @param string $action
     * @return string
     */
    protected function getAuthorizeAction(string $action): string
    {
        // Handle special action save, which can mean either update or create.
        if ($action === 'save') {
            $action = $this->exists() ? 'update' : 'create';
        }

        return $action;
    }

    /**
     * Method to reset blueprints if the type changes.
     *
     * @return void
     * @since 1.7.18
     */
    protected function resetBlueprints(): void
    {
        $this->_blueprint = [];
    }

    // DEPRECATED METHODS

    /**
     * @param bool $prefix
     * @return string
     * @deprecated 1.6 Use `->getFlexType()` instead.
     */
    public function getType($prefix = false)
    {
        user_error(__METHOD__ . '() is deprecated since Grav 1.6, use ->getFlexType() method instead', E_USER_DEPRECATED);

        $type = $prefix ? $this->getTypePrefix() : '';

        return $type . $this->getFlexType();
    }

    /**
     * @param string $name
     * @param mixed|null $default
     * @param string|null $separator
     * @return mixed
     *
     * @deprecated 1.6 Use ->getFormValue() method instead.
     */
    public function value($name, $default = null, $separator = null)
    {
        user_error(__METHOD__ . '() is deprecated since Grav 1.6, use ->getFormValue() method instead', E_USER_DEPRECATED);

        return $this->getFormValue($name, $default, $separator);
    }

    /**
     * @param string $name
     * @param object|null $event
     * @return $this
     * @deprecated 1.7 Moved to \Grav\Common\Flex\Traits\FlexObjectTrait
     */
    public function triggerEvent(string $name, $event = null)
    {
        user_error(__METHOD__ . '() is deprecated since Grav 1.7, moved to \Grav\Common\Flex\Traits\FlexObjectTrait', E_USER_DEPRECATED);

        if (null === $event) {
            $event = new Event([
                'type' => 'flex',
                'directory' => $this->getFlexDirectory(),
                'object' => $this
            ]);
        }
        if (!str_starts_with($name, 'onFlexObject') && str_starts_with($name, 'on')) {
            $name = 'onFlexObject' . substr($name, 2);
        }

        $grav = Grav::instance();
        if ($event instanceof Event) {
            $grav->fireEvent($name, $event);
        } else {
            $grav->dispatchEvent($event);
        }

        return $this;
    }

    /**
     * @param array $storage
     * @deprecated 1.7 Use `->setMetaData()` instead.
     */
    protected function setStorage(array $storage): void
    {
        user_error(__METHOD__ . '() is deprecated since Grav 1.7, use ->setMetaData() method instead', E_USER_DEPRECATED);

        $this->setMetaData($storage);
    }

    /**
     * @return array
     * @deprecated 1.7 Use `->getMetaData()` instead.
     */
    protected function getStorage(): array
    {
        user_error(__METHOD__ . '() is deprecated since Grav 1.7, use ->getMetaData() method instead', E_USER_DEPRECATED);

        return $this->getMetaData();
    }

    /**
     * @param string $layout
     * @return Template|TemplateWrapper
     * @throws LoaderError
     * @throws SyntaxError
     * @deprecated 1.7 Moved to \Grav\Common\Flex\Traits\GravTrait
     */
    protected function getTemplate($layout)
    {
        user_error(__METHOD__ . '() is deprecated since Grav 1.7, moved to \Grav\Common\Flex\Traits\GravTrait', E_USER_DEPRECATED);

        $grav = Grav::instance();

        /** @var Twig $twig */
        $twig = $grav['twig'];

        try {
            return $twig->twig()->resolveTemplate($this->getTemplatePaths($layout));
        } catch (LoaderError $e) {
            /** @var Debugger $debugger */
            $debugger = Grav::instance()['debugger'];
            $debugger->addException($e);

            return $twig->twig()->resolveTemplate(['flex/404.html.twig']);
        }
    }

    /**
     * @return Flex
     * @deprecated 1.7 Moved to \Grav\Common\Flex\Traits\GravTrait
     */
    protected function getFlexContainer(): Flex
    {
        user_error(__METHOD__ . '() is deprecated since Grav 1.7, moved to \Grav\Common\Flex\Traits\GravTrait', E_USER_DEPRECATED);

        /** @var Flex $flex */
        $flex = Grav::instance()['flex'];

        return $flex;
    }

    /**
     * @return UserInterface|null
     * @deprecated 1.7 Moved to \Grav\Common\Flex\Traits\GravTrait
     */
    protected function getActiveUser(): ?UserInterface
    {
        user_error(__METHOD__ . '() is deprecated since Grav 1.7, moved to \Grav\Common\Flex\Traits\GravTrait', E_USER_DEPRECATED);

        /** @var UserInterface|null $user */
        $user = Grav::instance()['user'] ?? null;

        return $user;
    }

    /**
     * @return string
     * @deprecated 1.7 Moved to \Grav\Common\Flex\Traits\GravTrait
     */
    protected function getAuthorizeScope(): string
    {
        user_error(__METHOD__ . '() is deprecated since Grav 1.7, moved to \Grav\Common\Flex\Traits\GravTrait', E_USER_DEPRECATED);

        return isset(Grav::instance()['admin']) ? 'admin' : 'site';
    }
}
