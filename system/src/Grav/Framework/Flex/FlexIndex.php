<?php

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex;

use Closure;
use Exception;
use Grav\Common\Debugger;
use Grav\Common\File\CompiledJsonFile;
use Grav\Common\File\CompiledYamlFile;
use Grav\Common\Grav;
use Grav\Common\Inflector;
use Grav\Common\Session;
use Grav\Common\Utils;
use Grav\Framework\Cache\CacheInterface;
use Grav\Framework\Collection\CollectionInterface;
use Grav\Framework\Flex\Interfaces\FlexCollectionInterface;
use Grav\Framework\Flex\Interfaces\FlexIndexInterface;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use Grav\Framework\Flex\Interfaces\FlexQueryableStorageInterface;
use Grav\Framework\Flex\Interfaces\FlexStorageInterface;
use Grav\Framework\Flex\Storage\AbstractFilesystemStorage;
use Grav\Framework\Flex\Storage\SimpleStorage;
use Grav\Framework\Object\Interfaces\ObjectInterface;
use Grav\Framework\Object\ObjectIndex;
use Monolog\Logger;
use Psr\SimpleCache\InvalidArgumentException;
use RuntimeException;
use function count;
use function get_class;
use function in_array;
use function is_array;
use function is_scalar;
use function is_string;

/**
 * Class FlexIndex
 * @package Grav\Framework\Flex
 * @template T of FlexObjectInterface
 * @template C of FlexCollectionInterface
 * @extends ObjectIndex<string,T,C>
 * @implements FlexIndexInterface<T>
 * @mixin C
 */
class FlexIndex extends ObjectIndex implements FlexIndexInterface
{
    const VERSION = 1;
    /** @var string */
    private $_keyField = 'storage_key';
    /** @var array */
    private $_indexKeys;
    /** @var int|null Matches of the storage query this index holds a page of, see {@see getQueryTotal()}. */
    private $_queryTotal;

    /**
     * @param FlexDirectory $directory
     * @return static
     * @phpstan-return static<T,C>
     */
    public static function createFromStorage(FlexDirectory $directory)
    {
        return static::createFromArray(static::loadEntriesFromStorage($directory->getStorage()), $directory);
    }

    /**
     * {@inheritdoc}
     * @see FlexCollectionInterface::createFromArray()
     */
    public static function createFromArray(array $entries, FlexDirectory $directory, ?string $keyField = null)
    {
        $instance = new static($entries, $directory);
        $instance->setKeyField($keyField);

        return $instance;
    }

    /** @var array<class-string,bool> */
    private static $ownIndexFiles = [];

    /** Entry key listing the index fields whose stored value can't be indexed (a map, a nested list). */
    public const UNINDEXED = '__unindexed';

    /**
     * Index entries of every stored object.
     *
     * A directory with index fields (relation fields, fields with `index: true`) gets their values in every entry:
     * from its index file on file and folder storage, which re-reads only the objects that changed, or from the rows
     * already in memory on `SimpleStorage`. Without index fields this is the list of existing keys, as it always was.
     *
     * An index class that keeps its own index file (it overrides both this method and `getIndexFile()`, as accounts
     * and pages do) gets the existing keys from the parent, and its own `updateIndexFile()` call adds the index
     * fields. A subclass that only wraps this method (to filter or post-process the entries) gets the index fields
     * from the parent as any other directory.
     *
     * A queryable storage (a database) gives its entries with the index fields already in them.
     *
     * @param FlexStorageInterface $storage
     * @return array
     */
    public static function loadEntriesFromStorage(FlexStorageInterface $storage): array
    {
        if ($storage instanceof FlexQueryableStorageInterface) {
            return $storage->getExistingKeys();
        }

        $fields = static::getStorageIndexFields($storage);
        if (!$fields || static::keepsOwnIndexFile()) {
            return $storage->getExistingKeys();
        }

        if (static::getIndexFile($storage)) {
            $index = static::loadIndex($storage);
            $force = static::VERSION !== ($index['version'] ?? null);

            return static::updateIndexFile($storage, $index['index'] ?? [], $storage->getExistingKeys(), ['force_update' => $force, 'timestamp' => $index['timestamp'] ?? 0]);
        }

        if ($storage instanceof SimpleStorage) {
            // Every row is in memory already: copy the values from there.
            $entries = $storage->getExistingKeys();
            $rows = $entries ? $storage->readRows(array_fill_keys(array_keys($entries), null)) : [];
            $relations = static::getStorageIndexRelations($storage);
            foreach ($entries as $key => &$entry) {
                static::addIndexFields($entry, $rows[$key] ?? [], $fields, $relations);
            }
            unset($entry);

            return $entries;
        }

        // Folder storage with `indexed: false`: no index file to keep the values in.
        return $storage->getExistingKeys();
    }

    /**
     * Index fields of a storage, see {@see \Grav\Framework\Flex\Storage\AbstractFilesystemStorage::getIndexFields()}.
     *
     * @param FlexStorageInterface $storage
     * @return string[]
     */
    public static function getStorageIndexFields(FlexStorageInterface $storage): array
    {
        return method_exists($storage, 'getIndexFields') ? $storage->getIndexFields() : [];
    }

    /**
     * Relation fields among the index fields of a storage, `[field => multiple]`.
     *
     * @param FlexStorageInterface $storage
     * @return array<string,bool>
     */
    public static function getStorageIndexRelations(FlexStorageInterface $storage): array
    {
        return method_exists($storage, 'getIndexRelations') ? $storage->getIndexRelations() : [];
    }

    /**
     * Whether the index class keeps its own index file: it overrides both {@see loadEntriesFromStorage()} and
     * {@see getIndexFile()} (accounts, pages), so it calls {@see updateIndexFile()} itself.
     *
     * @return bool
     */
    protected static function keepsOwnIndexFile(): bool
    {
        return self::$ownIndexFiles[static::class] ??= (new \ReflectionMethod(static::class, 'loadEntriesFromStorage'))->getDeclaringClass()->getName() !== self::class
            && (new \ReflectionMethod(static::class, 'getIndexFile'))->getDeclaringClass()->getName() !== self::class;
    }

    /**
     * Copy the index field values of a row into its index entry. A key the index class sets itself (`key`,
     * `storage_key`, `storage_timestamp`, `flex_key`, the accounts `email`...) is never overwritten.
     *
     * Values: relation fields as {@see FlexRelation::indexValue()} reads them (a string key, a list of string keys,
     * a comma-separated string split into a list), the same keys `related()` resolves. Other fields: scalars as
     * stored, a list of scalars as a list. Anything else (maps, nested lists) is stored as null and the field is
     * listed under {@see UNINDEXED}, so filters on it load the objects instead of guessing. Every entry carries every
     * field, null when the object has no value.
     *
     * @param array $entry
     * @param array $row
     * @param string[] $fields
     * @param array<string,bool> $relations Relation fields among them, `[field => multiple]`.
     * @return void
     */
    protected static function addIndexFields(array &$entry, array $row, array $fields, array $relations = []): void
    {
        $unindexed = [];
        foreach ($fields as $field) {
            if (in_array($field, ['key', 'storage_key', 'storage_timestamp', 'flex_key'], true) || array_key_exists($field, $entry)) {
                continue;
            }

            $value = Utils::getDotNotation($row, $field);
            if (isset($relations[$field])) {
                $entry[$field] = FlexRelation::indexValue($value, $relations[$field]);
                continue;
            }

            if (!static::isIndexableValue($value)) {
                $value = null;
                $unindexed[] = $field;
            }

            $entry[$field] = $value;
        }

        if ($unindexed) {
            $entry[static::UNINDEXED] = array_values(array_unique(array_merge($entry[static::UNINDEXED] ?? [], $unindexed)));
        }
    }

    /**
     * Whether an index entry can hold the value as it is: null, a scalar, or a list of scalars.
     *
     * @param mixed $value
     * @return bool
     */
    protected static function isIndexableValue(mixed $value): bool
    {
        if (null === $value || is_scalar($value)) {
            return true;
        }
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!is_scalar($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * You can define indexes for fast lookup.
     *
     * Primary key: $meta['key']
     * Secondary keys:  $meta['my_field']
     *
     * @param array $meta
     * @param array $data
     * @param FlexStorageInterface $storage
     * @return void
     */
    public static function updateObjectMeta(array &$meta, array $data, FlexStorageInterface $storage)
    {
        // For backwards compatibility, no need to call this method when you override this method.
        static::updateIndexData($meta, $data);
    }

    /**
     * Initializes a new FlexIndex.
     *
     * @param array $entries
     * @param FlexDirectory|null $_flexDirectory
     */
    public function __construct(array $entries = [], private ?FlexDirectory $_flexDirectory = null)
    {
        // @phpstan-ignore-next-line
        if (static::class === self::class) {
            user_error('Using ' . self::class . ' directly is deprecated since Grav 1.7, use \Grav\Common\Flex\Types\Generic\GenericIndex or your own class instead', E_USER_DEPRECATED);
        }

        parent::__construct($entries);
        $this->setKeyField(null);
    }

    /**
     * @return string
     */
    public function getKey()
    {
        return $this->_key ?: $this->getFlexType() . '@@' . spl_object_id($this);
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
        $implements = class_implements($this->getFlexDirectory()->getCollectionClass()) ?: [];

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
     * @see FlexCollectionInterface::search()
     */
    public function search(string $search, $properties = null, ?array $options = null)
    {
        $directory = $this->getFlexDirectory();
        $properties = $directory->getSearchProperties($properties);
        $options = $directory->getSearchOptions($options);

        return $this->__call('search', [$search, $properties, $options]);
    }

    /**
     * {@inheritdoc}
     * @see FlexCollectionInterface::sort()
     */
    public function sort(array $orderings)
    {
        return $this->orderBy($orderings);
    }

    /**
     * {@inheritdoc}
     *
     * When every filter is on an index field, the index entries are matched and no objects are loaded. Index entries
     * hold the stored values only: a default set in the object's constructor or a getter of the same name (which
     * the collection path reads) isn't seen there. A field whose stored value can't be indexed (a map, a nested
     * list) loads the objects, so both paths give the same keys.
     *
     * @see FlexCollectionInterface::filterBy()
     */
    public function filterBy(array $filters)
    {
        if (!$filters) {
            return $this;
        }

        // Filters on index fields only: match the index entries, no objects are loaded.
        if ($this->isIndexOnly(array_keys($filters))) {
            $relations = $this->getFlexDirectory()->getRelationFields();
            $list = [];
            foreach ($this->getEntries() as $key => $entry) {
                foreach ($filters as $field => $value) {
                    if (!FlexCollection::matchesFilterValue($entry[$field] ?? null, $value, isset($relations[$field]))) {
                        continue 2;
                    }
                }
                $list[$key] = $entry;
            }

            return $this->createFrom($list);
        }

        return $this->__call('filterBy', [$filters]);
    }

    /**
     * Load the objects that relation fields of every member point at, one batch per target directory, so `related()`
     * on the members reads from memory afterwards. The keys are read from the index entries, the members are not
     * loaded (unless the directory keeps no index fields). Unknown names are ignored.
     *
     * @param string ...$names Relation names (dotted field names).
     * @return static
     */
    public function preloadRelated(string ...$names)
    {
        $directory = $this->getFlexDirectory();
        $relations = [];
        foreach ($names as $name) {
            $relation = $directory->getRelation($name);
            if (null !== $relation) {
                $relations[] = $relation;
            }
        }
        if (!$relations) {
            return $this;
        }

        $fields = array_map(static fn(FlexRelation $relation): string => $relation->field, $relations);
        if (!$this->isIndexOnly($fields)) {
            $this->loadCollection()->preloadRelated(...$names);

            return $this;
        }

        $keys = [];
        foreach ($relations as $relation) {
            foreach ($this->getIndexMap($relation->field) as $value) {
                foreach (FlexRelation::keysFromValue($value, $relation->multiple) as $key) {
                    $keys[$relation->targetType][$key] = true;
                }
            }
        }
        FlexCollection::loadRelatedKeys($keys);

        return $this;
    }

    /**
     * Whether every field is an index field of the directory that the entries carry.
     *
     * @param array $fields
     * @return bool
     */
    protected function isIndexOnly(array $fields): bool
    {
        $indexFields = $this->getFlexDirectory()->getIndexFields();
        if (!$indexFields || array_diff(array_map('strval', $fields), $indexFields)) {
            return false;
        }

        // Every entry has to carry the fields with an indexed value (entries added from objects do too).
        $fields = array_map('strval', $fields);
        foreach ($this->getEntries() as $entry) {
            foreach ($fields as $field) {
                if (!array_key_exists($field, $entry)) {
                    return false;
                }
            }
            if (isset($entry[static::UNINDEXED]) && array_intersect($fields, (array)$entry[static::UNINDEXED])) {
                return false;
            }
        }

        return true;
    }

    /**
     * {@inheritdoc}
     * @see FlexCollectionInterface::getFlexType()
     */
    public function getFlexType(): string
    {
        return $this->getFlexDirectory()->getFlexType();
    }

    /**
     * {@inheritdoc}
     * @see FlexCollectionInterface::getFlexDirectory()
     */
    public function getFlexDirectory(): FlexDirectory
    {
        if (null === $this->_flexDirectory) {
            throw new RuntimeException('Flex Directory not defined, object is not fully defined');
        }

        return $this->_flexDirectory;
    }

    /**
     * {@inheritdoc}
     * @see FlexCollectionInterface::getTimestamp()
     */
    public function getTimestamp(): int
    {
        $timestamps = $this->getTimestamps();

        return $timestamps ? max($timestamps) : time();
    }

    /**
     * {@inheritdoc}
     * @see FlexCollectionInterface::getCacheKey()
     */
    public function getCacheKey(): string
    {
        $key = $this->getTypePrefix() . $this->getFlexType() . '.' . sha1(json_encode($this->getKeys()) . $this->_keyField);

        // Objects load in the directory's content language: cached searches, sorting and values are per language.
        $lang = $this->getFlexDirectory()->getContentLanguage();

        return $lang !== '' && $lang !== $this->getFlexDirectory()->getTranslateConfig()->getSource() ? $key . '.' . $lang : $key;
    }

    /**
     * {@inheritdoc}
     * @see FlexCollectionInterface::getCacheChecksum()
     */
    public function getCacheChecksum(): string
    {
        $list = [];
        foreach ($this->getEntries() as $key => $value) {
            $list[$key] = $value['checksum'] ?? $value['storage_timestamp'];
        }

        return sha1((string)json_encode($list));
    }

    /**
     * {@inheritdoc}
     * @see FlexCollectionInterface::getTimestamps()
     */
    public function getTimestamps(): array
    {
        return $this->getIndexMap('storage_timestamp');
    }

    /**
     * {@inheritdoc}
     * @see FlexCollectionInterface::getStorageKeys()
     */
    public function getStorageKeys(): array
    {
        return $this->getIndexMap('storage_key');
    }

    /**
     * {@inheritdoc}
     * @see FlexCollectionInterface::getFlexKeys()
     */
    public function getFlexKeys(): array
    {
        // Get storage keys for the objects.
        $keys = [];
        $type = $this->getFlexDirectory()->getFlexType() . '.obj:';

        foreach ($this->getEntries() as $key => $value) {
            $keys[$key] = $value['flex_key'] ?? $type . $value['storage_key'];
        }

        return $keys;
    }

    /**
     * Number of objects matching the storage query this index came from, before its offset and limit, when the query
     * asked for it ({@see FlexDirectory::queryIndex()}). Null on every other index, including the indexes filtered,
     * sorted or sliced from this one.
     *
     * @return int|null
     */
    public function getQueryTotal(): ?int
    {
        return $this->_queryTotal;
    }

    /**
     * @param int|null $total
     * @return void
     * @internal Set by {@see FlexDirectory::queryIndex()}.
     */
    public function setQueryTotal(?int $total): void
    {
        $this->_queryTotal = $total;
    }

    /**
     * {@inheritdoc}
     * @see FlexIndexInterface::withKeyField()
     */
    public function withKeyField(?string $keyField = null)
    {
        $keyField = $keyField ?: 'key';
        if ($keyField === $this->getKeyField()) {
            return $this;
        }

        $type = $keyField === 'flex_key' ? $this->getFlexDirectory()->getFlexType() . '.obj:' : '';
        $entries = [];
        foreach ($this->getEntries() as $key => $value) {
            if (!isset($value['key'])) {
                $value['key'] = $key;
            }

            if (isset($value[$keyField])) {
                $entries[$value[$keyField]] = $value;
            } elseif ($keyField === 'flex_key') {
                $entries[$type . $value['storage_key']] = $value;
            }
        }

        return $this->createFrom($entries, $keyField);
    }

    /**
     * {@inheritdoc}
     * @see FlexCollectionInterface::getIndex()
     */
    public function getIndex()
    {
        return $this;
    }

    /**
     * @return FlexCollectionInterface
     * @phpstan-return C
     */
    public function getCollection()
    {
        return $this->loadCollection();
    }

    /**
     * {@inheritdoc}
     * @see FlexCollectionInterface::render()
     */
    public function render(?string $layout = null, array $context = [])
    {
        return $this->__call('render', [$layout, $context]);
    }

    /**
     * {@inheritdoc}
     * @see FlexIndexInterface::getFlexKeys()
     */
    public function getIndexMap(?string $indexKey = null)
    {
        if (null === $indexKey) {
            return $this->getEntries();
        }

        // Get storage keys for the objects.
        $index = [];
        foreach ($this->getEntries() as $key => $value) {
            $index[$key] = $value[$indexKey] ?? null;
        }

        return $index;
    }

    /**
     * @param string $key
     * @return array
     */
    public function getMetaData($key): array
    {
        return $this->getEntries()[$key] ?? [];
    }

    /**
     * @return string
     */
    public function getKeyField(): string
    {
        return $this->_keyField;
    }

    /**
     * @param string|null $namespace
     * @return CacheInterface
     */
    public function getCache(?string $namespace = null)
    {
        return $this->getFlexDirectory()->getCache($namespace);
    }

    /**
     * @param array $orderings
     * @return static
     * @phpstan-return static<T,C>
     */
    public function orderBy(array $orderings)
    {
        if (!$orderings || !$this->count()) {
            return $this;
        }

        // Handle primary key alias.
        $keyField = $this->getFlexDirectory()->getStorage()->getKeyField();
        if ($keyField !== 'key' && $keyField !== 'storage_key' && isset($orderings[$keyField])) {
            $orderings['key'] = $orderings[$keyField];
            unset($orderings[$keyField]);
        }

        // Check if ordering needs to load the objects.
        if (array_diff_key($orderings, $this->getIndexKeys())) {
            return $this->__call('orderBy', [$orderings]);
        }

        // An index field holding a list (multiple relation) is sorted by the objects, as before it was indexed.
        $indexFields = $this->getFlexDirectory()->getIndexFields();
        foreach (array_keys($orderings) as $field) {
            if (in_array((string)$field, $indexFields, true)) {
                foreach ($this->getEntries() as $entry) {
                    if (is_array($entry[$field] ?? null)) {
                        return $this->__call('orderBy', [$orderings]);
                    }
                }
            }
        }

        // Ordering can be done by using index only.
        $previous = null;
        foreach (array_reverse($orderings) as $field => $ordering) {
            $field = (string)$field;
            if ($this->getKeyField() === $field) {
                $keys = $this->getKeys();
                $search = array_combine($keys, $keys) ?: [];
            } elseif ($field === 'flex_key') {
                $search = $this->getFlexKeys();
            } else {
                $search = $this->getIndexMap($field);
            }

            // Update current search to match the previous ordering.
            if (null !== $previous) {
                $search = array_replace($previous, $search);
            }

            // Order by current field.
            if (strtoupper((string) $ordering) === 'DESC') {
                arsort($search, SORT_NATURAL | SORT_FLAG_CASE);
            } else {
                asort($search, SORT_NATURAL | SORT_FLAG_CASE);
            }

            $previous = $search;
        }

        return $this->createFrom(array_replace($previous ?? [], $this->getEntries()));
    }

    /**
     * {@inheritDoc}
     */
    public function call($method, array $arguments = [])
    {
        return $this->__call('call', [$method, $arguments]);
    }

    /**
     * @param string $name
     * @param array $arguments
     * @return mixed
     */
    #[\ReturnTypeWillChange]
    public function __call($name, $arguments)
    {
        /** @var Debugger $debugger */
        $debugger = Grav::instance()['debugger'];

        /** @phpstan-var class-string $className */
        $className = $this->getFlexDirectory()->getCollectionClass();
        $cachedMethods = $className::getCachedMethods();

        $flexType = $this->getFlexType();

        if (!empty($cachedMethods[$name])) {
            $type = $cachedMethods[$name];
            if ($type === 'session') {
                /** @var Session $session */
                $session = Grav::instance()['session'];
                $cacheKey = $session->getId() . ($session->user->username ?? '');
            } else {
                $cacheKey = '';
            }
            $key = "{$flexType}.idx." . sha1($name . '.' . $cacheKey . json_encode($arguments) . $this->getCacheKey());
            $checksum = $this->getCacheChecksum();

            $cache = $this->getCache('object');

            try {
                $cached = $cache->get($key);
                $test = $cached[0] ?? null;
                $result = $test === $checksum ? ($cached[1] ?? null) : null;

                // Make sure the keys aren't changed if the returned type is the same index type.
                if ($result instanceof self && $flexType === $result->getFlexType()) {
                    $result = $result->withKeyField($this->getKeyField());
                }
            } catch (InvalidArgumentException $e) {
                $debugger->addException($e);
            }

            if (!isset($result)) {
                $collection = $this->loadCollection();
                $result = $collection->{$name}(...$arguments);
                $debugger->addMessage("Cache miss: '{$flexType}::{$name}()'", 'debug');

                try {
                    // If flex collection is returned, convert it back to flex index.
                    if ($result instanceof FlexCollection) {
                        $cached = $result->getFlexDirectory()->getIndex($result->getKeys(), $this->getKeyField());
                    } else {
                        $cached = $result;
                    }

                    $cache->set($key, [$checksum, $cached]);
                } catch (InvalidArgumentException $e) {
                    $debugger->addException($e);

                    // TODO: log error.
                }
            }
        } else {
            $collection = $this->loadCollection();
            if (\is_callable([$collection, $name])) {
                $result = $collection->{$name}(...$arguments);
                if (!isset($cachedMethods[$name])) {
                    $debugger->addMessage("Call '{$flexType}:{$name}()' isn't cached", 'debug');
                }
            } else {
                $result = null;
            }
        }

        return $result;
    }

    /**
     * @return array
     */
    public function __serialize(): array
    {
        return ['type' => $this->getFlexType(), 'entries' => $this->getEntries()];
    }

    /**
     * @param array $data
     * @return void
     */
    public function __unserialize(array $data): void
    {
        $this->_flexDirectory = Grav::instance()['flex']->getDirectory($data['type']);
        $this->setEntries($data['entries']);
    }

    /**
     * @return array
     */
    #[\ReturnTypeWillChange]
    public function __debugInfo()
    {
        return [
            'type:private' => $this->getFlexType(),
            'key:private' => $this->getKey(),
            'entries_key:private' => $this->getKeyField(),
            'entries:private' => $this->getEntries()
        ];
    }

    /**
     * @param array $entries
     * @param string|null $keyField
     * @return static
     * @phpstan-return static<T,C>
     */
    protected function createFrom(array $entries, ?string $keyField = null)
    {
        $index = new static($entries, $this->getFlexDirectory());
        $index->setKeyField($keyField ?? $this->_keyField);

        return $index;
    }

    /**
     * @param string|null $keyField
     * @return void
     */
    protected function setKeyField(?string $keyField = null)
    {
        $this->_keyField = $keyField ?? 'storage_key';
    }

    /**
     * @return array
     */
    protected function getIndexKeys()
    {
        if (null === $this->_indexKeys) {
            $entries = $this->getEntries();
            $first = reset($entries);
            if ($first) {
                $keys = array_keys($first);
                $keys = array_combine($keys, $keys) ?: [];
            } else {
                $keys = [];
            }

            $this->setIndexKeys($keys);
        }

        return $this->_indexKeys;
    }

    /**
     * @param array $indexKeys
     * @return void
     */
    protected function setIndexKeys(array $indexKeys)
    {
        // Add defaults.
        $indexKeys += [
            'key' => 'key',
            'storage_key' => 'storage_key',
            'storage_timestamp' => 'storage_timestamp',
            'flex_key' => 'flex_key'
        ];


        $this->_indexKeys = $indexKeys;
    }

    /**
     * @return string
     */
    protected function getTypePrefix()
    {
        return 'i.';
    }

    /**
     * @param string $key
     * @param mixed $value
     * @return ObjectInterface|null
     * @phpstan-return T|null
     */
    protected function loadElement($key, $value): ?ObjectInterface
    {
        /** @phpstan-var T[] $objects */
        $objects = $this->getFlexDirectory()->loadObjects([$key => $value]);

        return $objects ? reset($objects): null;
    }

    /**
     * @param array|null $entries
     * @return ObjectInterface[]
     * @phpstan-return T[]
     */
    protected function loadElements(?array $entries = null): array
    {
        /** @phpstan-var T[] $objects */
        $objects = $this->getFlexDirectory()->loadObjects($entries ?? $this->getEntries());

        return $objects;
    }

    /**
     * @param array|null $entries
     * @return CollectionInterface
     * @phpstan-return C
     */
    protected function loadCollection(?array $entries = null): CollectionInterface
    {
        /** @var C $collection */
        $collection = $this->getFlexDirectory()->loadCollection($entries ?? $this->getEntries(), $this->_keyField);

        return $collection;
    }

    /**
     * @param mixed $value
     * @return bool
     */
    protected function isAllowedElement($value): bool
    {
        return $value instanceof FlexObject;
    }

    /**
     * @param FlexObjectInterface $object
     * @return mixed
     */
    protected function getElementMeta($object)
    {
        $meta = $object->getMetaData();

        // An entry made from an object carries the index fields too, like the entries read from the storage.
        $fields = $this->getFlexDirectory()->getIndexFields();
        if ($fields && $object instanceof FlexObjectInterface) {
            $row = [];
            foreach ($fields as $field) {
                $value = $object->getNestedProperty($field);
                if (null !== $value) {
                    Utils::setDotNotation($row, $field, $value);
                }
            }
            static::addIndexFields($meta, $row, $fields, static::getStorageIndexRelations($this->getFlexDirectory()->getStorage()));
        }

        return $meta;
    }

    /**
     * @param FlexObjectInterface $element
     * @return string
     */
    protected function getCurrentKey($element)
    {
        $keyField = $this->getKeyField();
        if ($keyField === 'storage_key') {
            return $element->getStorageKey();
        }
        if ($keyField === 'flex_key') {
            return $element->getFlexKey();
        }
        if ($keyField === 'key') {
            return $element->getKey();
        }

        return $element->getKey();
    }

    /**
     * @param FlexStorageInterface $storage
     * @param array $index      Saved index
     * @param array $entries    Updated index
     * @param array $options    `force_update`, `include_missing`, and `timestamp`: when the time the saved index was
     *                          written is given and the storage has index fields, objects modified in that second or
     *                          later are read again
     * @return array            Compiled list of entries
     */
    protected static function updateIndexFile(FlexStorageInterface $storage, array $index, array $entries, array $options = []): array
    {
        $indexFile = static::getIndexFile($storage);
        if (null === $indexFile) {
            return $entries;
        }

        // The time the index is written as of: taken before any row is read, so an object saved while the rows are
        // being read has a timestamp in this second or later and is read again next time.
        $now = time();

        // Calculate removed objects.
        $removed = array_diff_key($index, $entries);

        // First get rid of all removed objects.
        if ($removed) {
            $index = array_diff_key($index, $removed);
        }

        $fields = static::getStorageIndexFields($storage);
        $relations = $fields ? static::getStorageIndexRelations($storage) : [];

        // Index fields hold the object's values, so an object saved again in the second the index was written (file
        // times have one second resolution) has to be read again: a stale relation key would hide a referrer.
        $since = $fields && isset($options['timestamp']) ? (int)$options['timestamp'] : null;

        if ($entries && empty($options['force_update'])) {
            // Calculate difference between saved index and current data.
            foreach ($index as $key => $entry) {
                $storage_key = $entry['storage_key'] ?? null;
                if (isset($entries[$storage_key]) && $entries[$storage_key]['storage_timestamp'] === $entry['storage_timestamp']
                    && (null === $since || (int)$entry['storage_timestamp'] < $since)) {
                    // Entry is up to date, no update needed.
                    unset($entries[$storage_key]);
                }
            }

            if (empty($entries) && empty($removed)) {
                // No objects were added, updated or removed.
                return $index;
            }
        } elseif (!$removed) {
            // There are no objects and nothing was removed.
            return [];
        }

        // Index should be updated, lock the index file for saving.
        $indexFile->lock();

        // Read all the data rows into an array using chunks of 100.
        $keys = array_fill_keys(array_keys($entries), null);
        $chunks = array_chunk($keys, 100, true);
        $updated = $added = [];
        foreach ($chunks as $keys) {
            $rows = $storage->readRows($keys);

            $keyField = $storage->getKeyField();

            // Go through all the updated objects and refresh their index data.
            foreach ($rows as $key => $row) {
                if (null !== $row || !empty($options['include_missing'])) {
                    $entry = $entries[$key] + ['key' => $key];
                    if ($keyField !== 'storage_key' && isset($row[$keyField])) {
                        $entry['key'] = $row[$keyField];
                    }
                    static::updateObjectMeta($entry, $row ?? [], $storage);
                    if ($fields) {
                        static::addIndexFields($entry, $row ?? [], $fields, $relations);
                    }
                    if (isset($row['__ERROR'])) {
                        $entry['__ERROR'] = true;
                        static::onException(new RuntimeException(sprintf('Object failed to load: %s (%s)', $key,
                            $row['__ERROR'])));
                    }
                    if (isset($index[$key])) {
                        // Update object in the index.
                        $updated[$key] = $entry;
                    } else {
                        // Add object into the index.
                        $added[$key] = $entry;
                    }

                    // Either way, update the entry.
                    $index[$key] = $entry;
                } elseif (isset($index[$key])) {
                    // Remove object from the index.
                    $removed[$key] = $index[$key];
                    unset($index[$key]);
                }
            }
            unset($rows);
        }

        // Sort the index before saving it.
        ksort($index, SORT_NATURAL | SORT_FLAG_CASE);

        static::onChanges($index, $added, $updated, $removed);

        try {
            $header = ['version' => static::VERSION, 'timestamp' => $now, 'count' => count($index)];
            if ($fields) {
                // The field list: when the blueprint declares other fields, the stored index is rebuilt once.
                $header['fields'] = $fields;
                if ($relations) {
                    // Relation values are stored as keys; an index written without them is rebuilt once too.
                    $header['relations'] = $relations;
                }
            }
            $indexFile->save($header + ['index' => $index]);
        } catch (RuntimeException $e) {
            // The index file is only a cache of the storage: if it cannot be saved (for example a JSON index
            // with a key which is not UTF-8), report it and keep using the index which was just built.
            $e = new RuntimeException(sprintf('Index failed to save: %s', $e->getMessage()), $e->getCode(), $e);

            static::onException($e);
        } finally {
            $indexFile->unlock();
        }

        return $index;
    }

    /**
     * @param array $entry
     * @param array $data
     * @return void
     * @deprecated 1.7 Use static ::updateObjectMeta() method instead.
     */
    protected static function updateIndexData(array &$entry, array $data)
    {
    }

    /**
     * @param FlexStorageInterface $storage
     * @return array
     */
    protected static function loadIndex(FlexStorageInterface $storage)
    {
        $indexFile = static::getIndexFile($storage);

        if ($indexFile) {
            $data = [];
            try {
                $data = (array)$indexFile->content();
                $version = $data['version'] ?? null;
                if ($version !== static::VERSION) {
                    $data = [];
                } elseif (($data['fields'] ?? []) !== static::getStorageIndexFields($storage)
                    || ($data['relations'] ?? []) !== static::getStorageIndexRelations($storage)) {
                    // Index fields were added or removed (or became relations): every entry has to be read again.
                    $data = [];
                }
            } catch (Exception $e) {
                $e = new RuntimeException(sprintf('Index failed to load: %s', $e->getMessage()), $e->getCode(), $e);

                static::onException($e);
            }

            if ($data) {
                return $data;
            }
        }

        return ['version' => static::VERSION, 'timestamp' => 0, 'count' => 0, 'index' => []];
    }

    /**
     * @param FlexStorageInterface $storage
     * @return array
     */
    protected static function loadEntriesFromIndex(FlexStorageInterface $storage)
    {
        $data = static::loadIndex($storage);

        return $data['index'] ?? [];
    }

    /**
     * @param FlexStorageInterface $storage
     * @return CompiledYamlFile|CompiledJsonFile|null
     */
    protected static function getIndexFile(FlexStorageInterface $storage)
    {
        if (!method_exists($storage, 'isIndexed') || !$storage->isIndexed()) {
            return null;
        }

        $grav = Grav::instance();
        $locator = $grav['locator'];

        // A directory with index fields has its own index file (`user-data://flex/indexes/{type}.json`). Only a
        // `user-data://` path without `..` is used (the storage refuses anything else).
        $indexPath = method_exists($storage, 'getIndexFilePath') ? $storage->getIndexFilePath() : null;
        if ($indexPath) {
            $filename = AbstractFilesystemStorage::isAllowedIndexFile($indexPath) ? $locator->findResource($indexPath, true, true) : false;
            if (!is_string($filename) || $filename === '') {
                return null;
            }

            return str_ends_with(strtolower($indexPath), '.json') ? CompiledJsonFile::instance($filename) : CompiledYamlFile::instance($filename);
        }

        $path = $storage->getStoragePath();
        if (!$path) {
            return null;
        }

        // Load saved index file.
        $filename = $locator->findResource("{$path}/index.yaml", true, true);

        return CompiledYamlFile::instance($filename);
    }

    /**
     * @param Exception $e
     * @return void
     */
    protected static function onException(Exception $e)
    {
        $grav = Grav::instance();

        /** @var Logger $logger */
        $logger = $grav['log'];
        $logger->alert($e->getMessage());

        /** @var Debugger $debugger */
        $debugger = $grav['debugger'];
        $debugger->addException($e);
        $debugger->addMessage($e, 'error');
    }

    /**
     * @param array $entries
     * @param array $added
     * @param array $updated
     * @param array $removed
     * @return void
     */
    protected static function onChanges(array $entries, array $added, array $updated, array $removed)
    {
        $addedCount = count($added);
        $updatedCount = count($updated);
        $removedCount = count($removed);

        if ($addedCount + $updatedCount + $removedCount) {
            $message = sprintf('Index updated, %d objects (%d added, %d updated, %d removed).', count($entries), $addedCount, $updatedCount, $removedCount);

            $grav = Grav::instance();

            /** @var Debugger $debugger */
            $debugger = $grav['debugger'];
            $debugger->addMessage($message, 'debug');
        }
    }

    // DEPRECATED METHODS

    /**
     * @param bool $prefix
     * @return string
     * @deprecated 1.6 Use `->getFlexType()` instead.
     */
    public function getType($prefix = false)
    {
        user_error(self::class . '::' . __FUNCTION__ . '() is deprecated since Grav 1.6, use ->getFlexType() method instead', E_USER_DEPRECATED);

        $type = $prefix ? $this->getTypePrefix() : '';

        return $type . $this->getFlexType();
    }

    /**
     * {@inheritDoc}
     */
    public function findFirst(Closure $p)
    {
        return $this->loadCollection($this->getEntries())->findFirst($p);
    }

    /**
     * {@inheritDoc}
     */
    public function reduce(Closure $func, mixed $initial = null)
    {
        return $this->loadCollection($this->getEntries())->reduce($func, $initial);
    }

}
