<?php

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex;

use Exception;
use Grav\Common\Cache;
use Grav\Common\Config\Config;
use Grav\Common\Data\Blueprint;
use Grav\Common\Debugger;
use Grav\Common\Grav;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Common\Utils;
use Grav\Framework\Cache\Adapter\DoctrineCache;
use Grav\Framework\Cache\Adapter\MemoryCache;
use Grav\Framework\Cache\CacheInterface;
use Grav\Framework\File\Formatter\YamlFormatter;
use Grav\Framework\Filesystem\Filesystem;
use Grav\Framework\Flex\Interfaces\FlexCollectionInterface;
use Grav\Framework\Flex\Interfaces\FlexDirectoryInterface;
use Grav\Framework\Flex\Interfaces\FlexFormInterface;
use Grav\Framework\Flex\Interfaces\FlexIndexInterface;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use Grav\Framework\Flex\Interfaces\FlexQueryableStorageInterface;
use Grav\Framework\Flex\Interfaces\FlexStorageInterface;
use Grav\Framework\Flex\Interfaces\FlexTranslateInterface;
use Grav\Framework\Flex\Storage\SimpleStorage;
use Grav\Framework\Flex\Traits\FlexAuthorizeTrait;
use Psr\SimpleCache\InvalidArgumentException;
use RocketTheme\Toolbox\Event\Event;
use RocketTheme\Toolbox\File\YamlFile;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use RuntimeException;
use Symfony\Component\Cache\Psr16Cache;
use function call_user_func_array;
use function count;
use function in_array;
use function is_array;
use function is_string;
use Grav\Common\Flex\Types\Generic\GenericObject;
use Grav\Common\Flex\Types\Generic\GenericCollection;
use Grav\Common\Flex\Types\Generic\GenericIndex;
use function is_callable;

/**
 * Class FlexDirectory
 * @package Grav\Framework\Flex
 */
class FlexDirectory implements FlexDirectoryInterface
{
    use FlexAuthorizeTrait;

    /** @var string */
    protected $type;
    /** @var string */
    protected $blueprint_file;
    /** @var Blueprint[] */
    protected $blueprints;
    /**
     * @var FlexIndexInterface[]
     * @phpstan-var FlexIndexInterface<FlexObjectInterface>[]
     */
    protected $indexes = [];
    /** @var bool */
    private $indexReloadDeferred = false;
    /** @var bool */
    private $indexReloadPending = false;
    /**
     * @var FlexCollectionInterface|null
     * @phpstan-var FlexCollectionInterface<FlexObjectInterface>|null
     */
    protected $collection;
    /** @var bool */
    protected $enabled;
    /** @var array */
    protected $defaults;
    /** @var Config */
    protected $config;
    /** @var FlexStorageInterface */
    protected $storage;
    /** @var CacheInterface[] */
    protected $cache;
    /** @var FlexObjectInterface[] */
    protected $objects;
    /** @var string */
    protected $objectClassName;
    /** @var string */
    protected $collectionClassName;
    /** @var string */
    protected $indexClassName;

    /** @var string|null */
    private $_authorize;

    /** @var bool True when the permission group was generated because the blueprint has no `config.admin`. */
    private $derivedPermissions = false;
    /** @var array<string,FlexRelation>|null */
    private $relations;
    /** @var string|false|null Label template, false when the directory has none. */
    private $labelTemplate;
    /** @var FlexTranslateConfig|null */
    private $translateConfig;
    /** @var string|null Language objects load in, set with {@see setContentLanguage()}; null decides per request. */
    private $contentLanguage;
    /** @var array<string,array<string,array{0:FlexObjectInterface,1:FlexObjectInterface}>> Translated objects by language and storage key, with the base object each was made from. */
    private $translatedObjects = [];

    /**
     * FlexDirectory constructor.
     * @param string $type
     * @param string $blueprint_file
     * @param array $defaults
     */
    public function __construct(string $type, string $blueprint_file, array $defaults = [])
    {
        $this->type = $type;
        $this->blueprints = [];
        $this->blueprint_file = $blueprint_file;
        $this->defaults = $defaults;
        $this->enabled = !empty($defaults['enabled']);
        $this->objects = [];
    }

    /**
     * @return bool
     */
    public function isListed(): bool
    {
        $grav = Grav::instance();

        /** @var Flex $flex */
        $flex = $grav['flex'];
        $directory = $flex->getDirectory($this->type);

        return null !== $directory;
    }

    /**
     * @return bool
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @return string
     */
    public function getFlexType(): string
    {
        return $this->type;
    }

    /**
     * The title in the active site language: the `FLEX_<TYPE>.TITLE` translation when the site has one, else the
     * blueprint's `title`. A title written as a language key is returned as it is.
     *
     * @return string
     */
    public function getTitle(): string
    {
        return $this->getTranslatedTitle();
    }

    /**
     * The description in the active site language: the `FLEX_<TYPE>.DESCRIPTION` translation when the site has one,
     * else the blueprint's `description`. A description written as a language key is returned as it is.
     *
     * @return string
     */
    public function getDescription(): string
    {
        return $this->getTranslatedDescription();
    }

    /**
     * The title in the given languages (the active site language and its fallbacks when null), see
     * {@see FlexLabels}. A title written as a language key is returned as it is, for the caller to translate.
     *
     * @param string[]|null $languages
     * @return string
     * @since 2.2.46
     */
    public function getTranslatedTitle(?array $languages = null): string
    {
        $title = $this->getBlueprintInternal()->get('title', ucfirst($this->getFlexType()));
        if (!is_string($title) || $title === '' || FlexLabels::isKey($title)) {
            return $title;
        }

        return FlexLabels::resolve(FlexLabels::titleKey($this->type), $title, $languages);
    }

    /**
     * The description in the given languages, the same way as {@see getTranslatedTitle()}.
     *
     * @param string[]|null $languages
     * @return string
     * @since 2.2.46
     */
    public function getTranslatedDescription(?array $languages = null): string
    {
        $description = $this->getBlueprintInternal()->get('description', '');
        if (!is_string($description) || $description === '' || FlexLabels::isKey($description)) {
            return $description;
        }

        return FlexLabels::resolve(FlexLabels::descriptionKey($this->type), $description, $languages);
    }

    /**
     * @param string|null $name
     * @param mixed $default
     * @return mixed
     */
    public function getConfig(?string $name = null, $default = null)
    {
        if (null === $this->config) {
            $blueprint = $this->getBlueprintInternal();
            $config = $blueprint->get('config', []);
            if (!is_array($config)) {
                throw new RuntimeException(sprintf('Flex: Bad configuration in %s: `config` must be a list of settings', $this->describe()));
            }

            // Plugin defaults and the site's `user/config/flex/<type>.yaml` count as explicit settings: merge them into
            // the blueprint's config first, then expand the short form around what is spelled out.
            $configForm = $config['admin']['views']['configure']['form'] ?? $config['admin']['configure']['form'] ?? null;
            $generatePermissions = FlexDirectoryConfig::derivesPermissions(['config' => $config]);
            $config = array_replace_recursive($config, $this->defaults, $this->getDirectoryConfig($configForm));

            // The generated `flex.<type>` group is for a short-form blueprint, which declares no admin config or storage
            // of its own; permissions supplied by a plugin or the site config are explicit too and replace it. A
            // storage set there does not count: `migrate-storage --switch` writes one for a short-form blueprint.
            $generatePermissions = $generatePermissions && empty($config['admin']['permissions']);

            $source = [
                'title' => $blueprint->get('title'),
                'icon' => $blueprint->get('icon'),
                'label' => $blueprint->get('label'),
                'export' => $blueprint->get('export'),
                'storage' => $blueprint->get('storage'),
                'translate' => $blueprint->get('translate'),
                'config' => $config,
                'form' => ['fields' => $blueprint->fields()],
            ];
            $this->derivedPermissions = $generatePermissions;
            try {
                $config = FlexDirectoryConfig::normalize($this->type, $source, $generatePermissions, $this->getDefaultLanguage());
            } catch (\InvalidArgumentException $e) {
                throw $this->withContext($e, 'Bad configuration');
            }

            $this->config = new Config($config);
            if (isset($config['data']['storage_unknown'])) {
                $this->logUnknownStorage((string)$config['data']['storage_unknown']);
            }
        }

        return null === $name ? $this->config : $this->config->get($name, $default);
    }

    /**
     * Log that the storage type the directory asks for isn't registered, so it uses the default file storage.
     *
     * @param string $name
     * @return void
     */
    protected function logUnknownStorage(string $name): void
    {
        try {
            $grav = Grav::instance();
            if (isset($grav['log'])) {
                $grav['log']->warning(sprintf(
                    'Flex: %s asks for storage type `%s`, which is not registered; using the default file storage user-data://flex-objects/%s.json instead',
                    $this->type,
                    $name,
                    $this->type
                ));
            }
        } catch (\Throwable) {
            // No logger yet: the doctor still reports the fallback from `data.storage_unknown`.
        }
    }

    /**
     * Fields whose values every index entry carries: the relation fields and the fields with `index: true`, as dotted
     * names. Filters, sorting, backlinks and delete checks on them read the index instead of the objects. Empty for
     * storages that can't keep them (other than the file, folder and simple storages).
     *
     * @return string[]
     */
    public function getIndexFields(): array
    {
        $storage = $this->getStorage();

        return method_exists($storage, 'getIndexFields') ? $storage->getIndexFields() : [];
    }

    /**
     * Relation fields of the directory: `[dotted field name => multiple]`, from the `config.relationships` entries
     * that have a `field`.
     *
     * @return array<string,bool>
     */
    public function getRelationFields(): array
    {
        $list = [];
        foreach ($this->getRelations() as $relation) {
            $list[$relation->field] = $relation->multiple;
        }

        return $list;
    }

    /**
     * Forward relations of the directory (its relation fields), keyed by name.
     *
     * @return array<string,FlexRelation>
     */
    public function getRelations(): array
    {
        if (null === $this->relations) {
            $list = [];
            foreach ((array)$this->getConfig('relationships', []) as $name => $config) {
                $relation = FlexRelation::fromConfig($this->type, (string)$name, $config);
                if ($relation) {
                    $list[$relation->name] = $relation;
                }
            }
            $this->relations = $list;
        }

        return $this->relations;
    }

    /**
     * @param string $name
     * @return FlexRelation|null
     */
    public function getRelation(string $name): ?FlexRelation
    {
        return $this->getRelations()[$name] ?? null;
    }

    /**
     * Display name of an object, as relations show it. Plain string substitution, never Twig, so it is cheap enough
     * for every row:
     *
     * 1. the blueprint's top-level `label`, else `admin.edit.title.template` when it only uses
     *    `{{ object.field ?? 'fallback' }}` placeholders (with filters, which are ignored; dotted fields work);
     * 2. else the value of the `admin.list.title` field;
     * 3. else the object's key.
     *
     * `$value` reads the fields instead of the object (`fn(string $field): mixed`), so a caller can leave out the
     * ones its reader may not see: a field it answers null for counts as empty.
     *
     * @param FlexObjectInterface $object
     * @param (callable(string): mixed)|null $value
     * @return string
     * @since 2.2.43 `$value`
     */
    public function getObjectLabel(FlexObjectInterface $object, ?callable $value = null): string
    {
        if (null === $this->labelTemplate) {
            $template = $this->getBlueprintInternal()->get('label');
            if (!is_string($template) || trim($template) === '') {
                $template = $this->getConfig('admin.edit.title.template');
            }
            $this->labelTemplate = is_string($template) && static::isLabelTemplate($template) ? $template : false;
        }

        $label = $this->labelTemplate !== false ? static::renderLabel($this->labelTemplate, $object, $value) : '';
        if ($label === '') {
            $field = $this->getConfig('admin.list.title');
            if (is_string($field) && $field !== '') {
                $title = $value ? $value($field) : $object->getNestedProperty($field);
                $label = is_scalar($title) && !is_bool($title) ? trim((string)$title) : '';
            }
        }

        return $label !== '' ? $label : (string)$object->getKey();
    }

    /** Placeholder of an object label: `{{ object.field ?? 'fallback' | filter }}`. */
    private const LABEL_PLACEHOLDER = '/\{\{\s*object\.([\w.]+)\s*(?:\?\?\s*\'([^\']*)\')?\s*(?:\|\s*\w+\s*)*\}\}/';

    /**
     * Whether a template only uses label placeholders (see {@see getObjectLabel()}).
     *
     * @param string $template
     * @return bool
     */
    public static function isLabelTemplate(string $template): bool
    {
        $rest = preg_replace(self::LABEL_PLACEHOLDER, '', $template, -1, $count);

        return $count > 0 && is_string($rest) && !str_contains($rest, '{{') && !str_contains($rest, '{%') && !str_contains($rest, '{#');
    }

    /**
     * Render a label template against an object. Empty when no placeholder has a value or a fallback, so literal
     * separators alone (`, `) never become a label.
     *
     * @param string $template
     * @param FlexObjectInterface $object
     * @param (callable(string): mixed)|null $value Reads a field instead of the object, see {@see getObjectLabel()}.
     * @return string
     * @since 2.2.43 `$value`
     */
    public static function renderLabel(string $template, FlexObjectInterface $object, ?callable $value = null): string
    {
        $resolved = false;
        $read = $value ?? static fn (string $field): mixed => $object->getNestedProperty($field);
        $label = preg_replace_callback(self::LABEL_PLACEHOLDER, static function (array $match) use ($read, &$resolved): string {
            $value = $read($match[1]);
            if (is_scalar($value) && !is_bool($value) && (string)$value !== '') {
                $resolved = true;

                return (string)$value;
            }

            $fallback = $match[2] ?? '';
            if ($fallback === '') {
                return '';
            }
            $resolved = true;
            if (preg_match('/^[A-Z][A-Z0-9_]*(\.[A-Z0-9_]+)+$/', $fallback)) {
                $translated = Grav::instance()['language']->translate($fallback);
                if (is_string($translated) && $translated !== '') {
                    return $translated;
                }
            }

            return $fallback;
        }, $template);

        return $resolved && is_string($label) ? trim($label) : '';
    }

    /**
     * @param string|string[]|null $properties
     * @return array
     */
    public function getSearchProperties($properties = null): array
    {
        if (null !== $properties) {
            return (array)$properties;
        }

        $properties = $this->getConfig('data.search.fields');
        if (!$properties) {
            $fields = $this->getConfig('admin.views.list.fields') ?? $this->getConfig('admin.list.fields', []);
            foreach ($fields as $property => $value) {
                if (!empty($value['link'])) {
                    $properties[] = $property;
                }
            }
        }

        return $properties;
    }

    /**
     * @param array|null $options
     * @return array
     */
    public function getSearchOptions(?array $options = null): array
    {
        if (empty($options['merge'])) {
            return $options ?? (array)$this->getConfig('data.search.options');
        }

        unset($options['merge']);

        return $options + (array)$this->getConfig('data.search.options');
    }

    /**
     * @param string|null $name
     * @param array $options
     * @return FlexFormInterface
     * @internal
     */
    public function getDirectoryForm(?string $name = null, array $options = [])
    {
        $name = $name ?: $this->getConfig('admin.views.configure.form', '') ?: $this->getConfig('admin.configure.form', '');

        return new FlexDirectoryForm($name ?? '', $this, $options);
    }

    /**
     * @return Blueprint
     * @internal
     */
    public function getDirectoryBlueprint()
    {
        $name = 'configure';

        $type = $this->getBlueprint();
        $overrides = $type->get("blueprints/{$name}");

        $path = "blueprints://flex/shared/{$name}.yaml";
        $blueprint = new Blueprint($path);
        $blueprint->load();
        if (isset($overrides['fields'])) {
            $blueprint->embed('form/fields/tabs/fields', $overrides['fields']);
        }
        $blueprint->init();

        return $blueprint;
    }

    /**
     * @param string $name
     * @param array $data
     * @return void
     * @throws Exception
     * @internal
     */
    public function saveDirectoryConfig(string $name, array $data)
    {
        $grav = Grav::instance();

        /** @var UniformResourceLocator $locator */
        $locator = $grav['locator'];

        $filename = $this->getDirectoryConfigUri($name);
        if (file_exists($filename)) {
            $filename = $locator->findResource($filename, true);
        } else {
            $filesystem = Filesystem::getInstance();
            $dirname = $filesystem->dirname($filename);
            $basename = $filesystem->basename($filename);
            $dirname = $locator->findResource($dirname, true) ?: $locator->findResource($dirname, true, true);
            $filename = "{$dirname}/{$basename}";
        }

        $grav->fireEvent('onFlexDirectoryConfigBeforeSave', new Event([
            'directory' => $this,
            'name' => $name,
            'data' => &$data,
        ]));

        YamlFormatter::assertNoMergeKeys($data);

        $file = YamlFile::instance($filename);
        if (!empty($data)) {
            $file->save($data);
        } else {
            $file->delete();
        }
    }

    /**
     * @param string $name
     * @return array
     * @internal
     */
    public function loadDirectoryConfig(string $name): array
    {
        $grav = Grav::instance();

        /** @var UniformResourceLocator $locator */
        $locator = $grav['locator'];
        $uri = $this->getDirectoryConfigUri($name);

        // If configuration is found in main configuration, use it.
        if (str_starts_with($uri, 'config://')) {
            $path = str_replace('/', '.', substr($uri, 9, -5));

            return (array)$grav['config']->get($path);
        }

        // Load the configuration file.
        $filename = $locator->findResource($uri, true);
        if ($filename === false) {
            return [];
        }

        $file = YamlFile::instance($filename);

        return $file->content();
    }

    /**
     * @param string|null $name
     * @return string
     */
    public function getDirectoryConfigUri(?string $name = null): string
    {
        $name = $name ?: $this->getFlexType();
        $blueprint = $this->getBlueprint();

        return $blueprint->get('blueprints/views/configure/file') ?? $blueprint->get('blueprints/configure/file') ?? "config://flex/{$name}.yaml";
    }

    /**
     * @param string|null $name
     * @return array
     */
    protected function getDirectoryConfig(?string $name = null): array
    {
        $grav = Grav::instance();

        /** @var Config $config */
        $config = $grav['config'];
        $name = $name ?: $this->getFlexType();

        return $config->get("flex.{$name}", []);
    }

    /**
     * Returns a new uninitialized instance of blueprint.
     *
     * Always use $object->getBlueprint() or $object->getForm()->getBlueprint() instead.
     *
     * @param string $type
     * @param string $context
     * @return Blueprint
     */
    public function getBlueprint(string $type = '', string $context = '')
    {
        return clone $this->getBlueprintInternal($type, $context);
    }

    /**
     * @param string $view
     * @return string
     */
    public function getBlueprintFile(string $view = ''): string
    {
        $file = $this->blueprint_file;
        if ($view !== '') {
            $file = preg_replace('/\.yaml/', "/{$view}.yaml", $file);
        }

        return (string)$file;
    }

    /**
     * Get collection. In the site this will be filtered by the default filters (published etc).
     *
     * Use $directory->getIndex() if you want unfiltered collection.
     *
     * @param array|null $keys  Array of keys.
     * @param string|null $keyField  Field to be used as the key.
     * @return FlexCollectionInterface
     * @phpstan-return FlexCollectionInterface<FlexObjectInterface>
     */
    public function getCollection(?array $keys = null, ?string $keyField = null): FlexCollectionInterface
    {
        // Get all selected entries.
        $index = $this->getIndex($keys, $keyField);

        if (!Utils::isAdminPlugin()) {
            // If not in admin, filter the list by using default filters.
            $filters = (array)$this->getConfig('site.filter', []);

            foreach ($filters as $filter) {
                $index = $index->{$filter}();
            }
        }

        return $index;
    }

    /**
     * Get the full collection of all stored objects.
     *
     * Use $directory->getCollection() if you want a filtered collection.
     *
     * @param array|null $keys  Array of keys.
     * @param string|null $keyField  Field to be used as the key.
     * @return FlexIndexInterface
     * @phpstan-return FlexIndexInterface<FlexObjectInterface>
     */
    public function getIndex(?array $keys = null, ?string $keyField = null): FlexIndexInterface
    {
        $keyField ??= '';
        if (null !== $keys && $this->usesPartialIndex($keyField)) {
            // A queryable storage reads the entries of these keys only, instead of every entry.
            return $this->loadPartialIndex($keys, $keyField);
        }

        $index = $this->indexes[$keyField] ?? $this->loadIndex($keyField);
        $index = clone $index;

        if (null !== $keys) {
            /** @var FlexIndexInterface<FlexObjectInterface> $index */
            $index = $index->select($keys);
        }

        return $index->getIndex();
    }

    /**
     * Returns an object if it exists. If no arguments are passed (or both of them are null), method creates a new empty object.
     *
     * Note: It is not safe to use the object without checking if the user can access it.
     *
     * @param string|null $key
     * @param string|null $keyField  Field to be used as the key.
     * @return FlexObjectInterface|null
     */
    public function getObject($key = null, ?string $keyField = null): ?FlexObjectInterface
    {
        if (null === $key) {
            return $this->createObject([], '');
        }

        $keyField ??= '';
        if ($this->usesPartialIndex($keyField)) {
            // A queryable storage reads the entry of this key only, instead of every entry.
            return $this->loadPartialIndex([$key], $keyField)->get($key);
        }

        $index = $this->indexes[$keyField] ?? $this->loadIndex($keyField);

        return $index->get($key);
    }

    /**
     * Ask the storage for the keys matching a query, when it can answer queries itself (a database).
     *
     * Returns null when the storage isn't queryable or can't answer this query exactly: the caller then uses the
     * full index (`getIndex()->filterBy()...`), which gives the same keys. Otherwise the index holds the result keys
     * in result order, keyed by `key` as {@see getIndex()} is, and {@see FlexIndex::getQueryTotal()} gives the
     * number of matches before offset and limit when the query asked for it.
     *
     * Permissions are not checked here, as in {@see getIndex()}: callers build the query from what their own checks
     * allow.
     *
     * @param FlexStorageQuery $query
     * @return FlexIndexInterface|null
     * @phpstan-return FlexIndexInterface<FlexObjectInterface>|null
     * @since 2.2.43
     */
    public function queryIndex(FlexStorageQuery $query): ?FlexIndexInterface
    {
        if (!$this->hasQueryableStorage()) {
            return null;
        }

        $storage = $this->getStorage();
        if (!$storage instanceof FlexQueryableStorageInterface) {
            return null;
        }

        $result = $storage->query($query);
        if (null === $result) {
            return null;
        }

        $index = $this->loadPartialIndex($result->keys, '');
        if ($index instanceof FlexIndex) {
            $index->setQueryTotal($result->total);
        }

        return $index;
    }

    /**
     * Whether the storage answers queries itself ({@see FlexQueryableStorageInterface}). Read from the configured
     * class until the storage exists, so asking never creates the storage.
     *
     * @return bool
     */
    protected function hasQueryableStorage(): bool
    {
        if (null !== $this->storage) {
            return $this->storage instanceof FlexQueryableStorageInterface;
        }

        $class = $this->getConfig('data.storage.class');

        return is_string($class) && is_a($class, FlexQueryableStorageInterface::class, true);
    }

    /**
     * Whether keys looked up by this key field load only their own entries: the storage is queryable, the full
     * index isn't in memory already, and the key field is the object key (which is the storage key there).
     *
     * @param string $keyField
     * @return bool
     */
    protected function usesPartialIndex(string $keyField): bool
    {
        return !isset($this->indexes['storage_key'])
            && in_array($keyField, ['', 'key', 'storage_key'], true)
            && $this->hasQueryableStorage();
    }

    /**
     * An index of the given keys only, in the order given, built from the storage metadata of those keys (missing
     * keys are left out). When the full index is in memory already, it is selected from that one instead.
     * Never kept as the directory's index.
     *
     * @param array $keys
     * @param string $keyField
     * @return FlexIndexInterface
     * @phpstan-return FlexIndexInterface<FlexObjectInterface>
     */
    protected function loadPartialIndex(array $keys, string $keyField): FlexIndexInterface
    {
        if (isset($this->indexes['storage_key'])) {
            return $this->getIndex($keys, $keyField);
        }

        $keys = array_values(array_unique(array_map('strval', $keys)));
        $meta = $keys ? $this->getStorage()->getMetaData($keys) : [];

        $entries = [];
        foreach ($keys as $key) {
            $entry = $meta[$key] ?? null;
            if (is_array($entry)) {
                $entries[$key] = $entry;
            }
        }

        $index = $this->createIndex($entries, 'storage_key');
        if ($keyField !== 'storage_key') {
            $index = $index->withKeyField($keyField ?: null);
        }

        return $index;
    }

    /**
     * @param string|null $namespace
     * @return CacheInterface
     */
    public function getCache(?string $namespace = null)
    {
        $namespace = $namespace ?: 'index';
        $cache = $this->cache[$namespace] ?? null;

        if (null === $cache) {
            try {
                $grav = Grav::instance();

                /** @var Cache $gravCache */
                $gravCache = $grav['cache'];
                $config = $this->getConfig('object.cache.' . $namespace);
                // A queryable storage keeps its rows in a database other servers may write to, and reading them is
                // a cheap query: a persistent index or object cache would only add staleness.
                $memoryOnly = ($namespace === 'index' || $namespace === 'object') && $this->hasQueryableStorage();
                if ($memoryOnly || empty($config['enabled'])) {
                    $cache = new MemoryCache('flex-objects-' . $this->getFlexType());
                    $cache->setValidation(false);
                } else {
                    $lifetime = $config['lifetime'] ?? 60;

                    // Rendered output keeps its own root URL namespace. The index and the objects are stored data,
                    // the same for every host name the site is requested by: a save has to clear them for all hosts.
                    $key = $namespace === 'render' ? $gravCache->getKey() : $this->getStorageCacheKey($gravCache);
                    if (Utils::isAdminPlugin()) {
                        // Admin and site share the Flex cache: drop the '$' the classic admin plugin appends to its
                        // cache key. The key has no suffix when only $grav['admin'] is registered (API, Admin2).
                        $key = rtrim($key, '$');
                    }

                    $cache = new Psr16Cache($gravCache->getCacheAdapter('flex-objects-' . $this->getFlexType() . $key, $lifetime));
                }
            } catch (Exception $e) {
                /** @var Debugger $debugger */
                $debugger = Grav::instance()['debugger'];
                $debugger->addException($e);

                $cache = new MemoryCache('flex-objects-' . $this->getFlexType());
                $cache->setValidation(false);
            }

            $this->cache[$namespace] = $cache;
        }

        return $cache;
    }

    /**
     * Cache key of the stored data: the shared cache key, kept apart by where the directory stores its objects.
     *
     * Host names which read the same storage get the same key. Sites (or environments) which have the same
     * configuration, but keep their objects somewhere else, do not.
     *
     * @param Cache $cache
     * @return string
     */
    protected function getStorageCacheKey(Cache $cache): string
    {
        $storage = $this->getStorage();
        if ($storage instanceof FlexQueryableStorageInterface) {
            // Not filesystem based: the storage names where its rows live.
            return $cache->getSharedKey() . '-' . substr(md5($storage->getStorageId()), 0, 8);
        }

        /** @var UniformResourceLocator $locator */
        $locator = Grav::instance()['locator'];

        // The same path the filesystem storages resolve their folder to.
        $folder = (string)$this->getStorageFolder();
        $path = $locator->isStream($folder) ? $locator->getResource($folder) : GRAV_ROOT . "/{$folder}";

        return $cache->getSharedKey() . '-' . substr(md5($path), 0, 8);
    }

    /**
     * Encode a storage key for use as a cache key.
     * Symfony cache reserves characters: {}()/\@:
     *
     * The escape character is encoded too, so every storage key has a cache key of
     * its own and decodeCacheKey() always returns the storage key that was encoded.
     *
     * @param string $key
     * @return string
     */
    protected function encodeCacheKey(string $key): string
    {
        return rawurlencode($key);
    }

    /**
     * Decode a cache key back to the original storage key.
     *
     * @param string $key
     * @return string
     */
    protected function decodeCacheKey(string $key): string
    {
        return rawurldecode($key);
    }

    /**
     * @return $this
     */
    public function clearCache()
    {
        $grav = Grav::instance();

        /** @var Debugger $debugger */
        $debugger = $grav['debugger'];
        $debugger->addMessage(sprintf('Flex: Clearing all %s cache', $this->type), 'debug');

        /** @var UniformResourceLocator $locator */
        $locator = $grav['locator'];
        $locator->clearCache();

        $this->getCache('index')->clear();
        $this->getCache('object')->clear();
        $this->getCache('render')->clear();

        $this->indexes = [];
        $this->objects = [];
        $this->translatedObjects = [];

        return $this;
    }

    /**
     * @param string|null $key
     * @return string|null
     */
    public function getStorageFolder(?string $key = null): ?string
    {
        return $this->getStorage()->getStoragePath($key);
    }

    /**
     * @param string|null $key
     * @return string|null
     */
    public function getMediaFolder(?string $key = null): ?string
    {
        return $this->getStorage()->getMediaPath($key);
    }

    /**
     * @return FlexStorageInterface
     */
    public function getStorage(): FlexStorageInterface
    {
        if (null === $this->storage) {
            $this->storage = $this->createStorage();
        }

        return $this->storage;
    }

    /**
     * Create a new object from its properties.
     *
     * Data may come from a request, so it cannot carry the storage metadata (`__META`): the object would otherwise
     * claim to be stored under another key and the storage would move or delete that file when the object is saved.
     *
     * @param array $data
     * @param string $key
     * @param bool $validate
     * @return FlexObjectInterface
     */
    public function createObject(array $data, string $key = '', bool $validate = false): FlexObjectInterface
    {
        unset($data['__META']);

        return $this->createObjectFromStorage($data, $key, $validate);
    }

    /**
     * Create an object from a row returned by the storage (or by `$object->prepareStorage()`), including its `__META`.
     *
     * @param array $row
     * @param string $key
     * @param bool $validate
     * @return FlexObjectInterface
     * @internal
     */
    public function createObjectFromStorage(array $row, string $key = '', bool $validate = false): FlexObjectInterface
    {
        /** @phpstan-var class-string $className */
        $className = $this->objectClassName ?: $this->getObjectClass();
        if (!is_a($className, FlexObjectInterface::class, true)) {
            throw new \RuntimeException(sprintf('Flex: Bad object class %s in %s: it must implement FlexObjectInterface', $className, $this->describe()));
        }

        return new $className($row, $key, $this, $validate);
    }

    /**
     * @param array $entries
     * @param string|null $keyField
     * @return FlexCollectionInterface
     * @phpstan-return FlexCollectionInterface<FlexObjectInterface>
     */
    public function createCollection(array $entries, ?string $keyField = null): FlexCollectionInterface
    {
        /** phpstan-var class-string $className */
        $className = $this->collectionClassName ?: $this->getCollectionClass();
        if (!is_a($className, FlexCollectionInterface::class, true)) {
            throw new \RuntimeException(sprintf('Flex: Bad collection class %s in %s: it must implement FlexCollectionInterface', $className, $this->describe()));
        }

        return $className::createFromArray($entries, $this, $keyField);
    }

    /**
     * @param array $entries
     * @param string|null $keyField
     * @return FlexIndexInterface
     * @phpstan-return FlexIndexInterface<FlexObjectInterface>
     */
    public function createIndex(array $entries, ?string $keyField = null): FlexIndexInterface
    {
        /** @phpstan-var class-string $className */
        $className = $this->indexClassName ?: $this->getIndexClass();
        if (!is_a($className, FlexIndexInterface::class, true)) {
            throw new \RuntimeException(sprintf('Flex: Bad index class %s in %s: it must implement FlexIndexInterface', $className, $this->describe()));
        }

        return $className::createFromArray($entries, $this, $keyField);
    }

    /**
     * @return string
     */
    public function getObjectClass(): string
    {
        if (!$this->objectClassName) {
            $this->objectClassName = $this->getConfig('data.object', GenericObject::class);
        }

        return $this->objectClassName;
    }

    /**
     * @return string
     */
    public function getCollectionClass(): string
    {
        if (!$this->collectionClassName) {
            $this->collectionClassName = $this->getConfig('data.collection', GenericCollection::class);
        }

        return $this->collectionClassName;
    }


    /**
     * @return string
     */
    public function getIndexClass(): string
    {
        if (!$this->indexClassName) {
            $this->indexClassName = $this->getConfig('data.index', GenericIndex::class);
        }

        return $this->indexClassName;
    }

    /**
     * @param array $entries
     * @param string|null $keyField
     * @return FlexCollectionInterface
     * @phpstan-return FlexCollectionInterface<FlexObjectInterface>
     */
    public function loadCollection(array $entries, ?string $keyField = null): FlexCollectionInterface
    {
        return $this->createCollection($this->loadObjects($entries), $keyField);
    }

    /**
     * @param array $entries
     * @return FlexObjectInterface[]
     * @internal
     */
    public function loadObjects(array $entries): array
    {
        /** @var Debugger $debugger */
        $debugger = Grav::instance()['debugger'];

        $keys = [];
        $rows = [];
        $fetch = [];

        // Build lookup arrays with storage keys for the objects.
        foreach ($entries as $key => $value) {
            $k = $value['storage_key'] ?? '';
            if ($k === '') {
                continue;
            }
            $v = $this->objects[$k] ?? null;
            $keys[$k] = $key;
            $rows[$k] = $v;
            if (!$v) {
                $fetch[] = $k;
            }
        }

        // Attempt to fetch missing rows from the cache.
        if ($fetch) {
             $rows = (array)array_replace($rows, $this->loadCachedObjects($fetch));
        }

        // Read missing rows from the storage.
        $updated = [];
        $storage = $this->getStorage();
        $rows = $storage->readRows($rows, $updated);

        // Create objects from the rows.
        $isListed = $this->isListed();
        $list = [];
        foreach ($rows as $storageKey => $row) {
            $usedKey = $keys[$storageKey];

            if ($row instanceof FlexObjectInterface) {
                $object = $row;
                // Keep objects that came from the cache as well, like the ones
                // read from storage below. Otherwise every getObject() of the
                // same key unserializes a fresh copy (a page's parent() and
                // route() ask for the parent once per child).
                $this->objects[$storageKey] = $object;
            } else {
                if ($row === null) {
                    $debugger->addMessage(sprintf('Flex: Object %s was not found from %s storage', $storageKey, $this->type), 'debug');
                    continue;
                }

                if (isset($row['__ERROR'])) {
                    $message = sprintf('Flex: Object %s is broken in %s storage: %s', $storageKey, $this->type, $row['__ERROR']);
                    $debugger->addException(new RuntimeException($message));
                    $debugger->addMessage($message, 'error');
                    continue;
                }

                if (!isset($row['__META'])) {
                    $row['__META'] = [
                        'storage_key' => $storageKey,
                        'storage_timestamp' => $entries[$usedKey]['storage_timestamp'] ?? 0,
                    ];
                }

                $key = $row['__META']['key'] ?? $entries[$usedKey]['key'] ?? $usedKey;
                $object = $this->createObjectFromStorage($row, $key, false);
                $this->objects[$storageKey] = $object;
                if ($isListed) {
                    // If unserialize works for the object, serialize the object to speed up the loading.
                    $updated[$storageKey] = $object;
                }
            }

            $list[$usedKey] = $object;
        }

        // Store updated rows to the cache.
        if ($updated) {
            $cache = $this->getCache('object');
            if (!$cache instanceof MemoryCache) {
                ///** @var Debugger $debugger */
                //$debugger = Grav::instance()['debugger'];
                //$debugger->addMessage(sprintf('Flex: Caching %d %s', \count($entries), $this->type), 'debug');
            }
            try {
                // Encode storage keys for cache compatibility (Symfony cache reserves certain characters)
                $encodedUpdated = [];
                foreach ($updated as $key => $value) {
                    $encodedUpdated[$this->encodeCacheKey($key)] = $value;
                }
                $cache->setMultiple($encodedUpdated);
            } catch (InvalidArgumentException $e) {
                $debugger->addException($e);
                // TODO: log about the issue.
            }
        }

        if ($fetch) {
            $debugger->stopTimer('flex-objects');
        }

        // Objects are cached in the source language: the content language is applied after the cache read.
        $lang = $this->getContentLanguage();
        if ($lang !== '' && $lang !== $this->getTranslateConfig()->getSource()) {
            foreach ($list as $usedKey => $object) {
                $list[$usedKey] = $this->translateObject($object, $lang);
            }
        }

        return $list;
    }

    /**
     * How the directory translates its content: source language, translatable fields, site languages and fallback
     * chains. {@see FlexTranslateConfig::isEnabled()} is true when at least one field has `translate: true` and the
     * site has more than one supported language. Accounts, groups, pages and objects that translate themselves
     * (implementing {@see FlexTranslateInterface}) are never translatable this way.
     *
     * @return FlexTranslateConfig
     * @since 2.2.46
     */
    public function getTranslateConfig(): FlexTranslateConfig
    {
        if (null === $this->translateConfig) {
            $this->translateConfig = $this->buildTranslateConfig();
        }

        return $this->translateConfig;
    }

    /**
     * Whether objects of this directory hold translated content, see {@see getTranslateConfig()}.
     *
     * @return bool
     * @since 2.2.46
     */
    public function isTranslatable(): bool
    {
        return $this->getTranslateConfig()->isEnabled();
    }

    /**
     * The language objects of this directory load in: '' when the directory isn't translatable, else the language
     * set with {@see setContentLanguage()}, else the active site language on a frontend request, else the source
     * language. Admin, API and CLI requests load the source language unless code asks for another one, so a base
     * object is never replaced by a translated one behind the caller's back.
     *
     * @return string
     * @since 2.2.46
     */
    public function getContentLanguage(): string
    {
        $config = $this->getTranslateConfig();
        if (!$config->isEnabled()) {
            return '';
        }

        $lang = $this->contentLanguage ?? $this->detectContentLanguage();
        if (null === $lang || $lang === '' || !$config->isSupported($lang)) {
            return $config->getSource();
        }

        return $lang;
    }

    /**
     * Load objects in a language from now on (null: decide per request again, see {@see getContentLanguage()}).
     * Collections, indexes, filters, searches and sorting on loaded objects then use that language's values.
     * An unsupported language loads the source language.
     *
     * @param string|null $lang
     * @return void
     * @since 2.2.46
     */
    public function setContentLanguage(?string $lang): void
    {
        $this->contentLanguage = $lang;
    }

    /**
     * Run code with objects loading in a language, then go back to the language set before.
     *
     * @template T
     * @param string|null $lang
     * @param callable(FlexDirectory): T $callback
     * @return T
     * @since 2.2.46
     */
    public function withContentLanguage(?string $lang, callable $callback)
    {
        $previous = $this->contentLanguage;
        $this->contentLanguage = $lang;
        try {
            return $callback($this);
        } finally {
            $this->contentLanguage = $previous;
        }
    }

    /**
     * The language a frontend request loads objects in, or null to load the source language.
     *
     * @return string|null
     */
    protected function detectContentLanguage(): ?string
    {
        if (!$this->isSiteRequest()) {
            return null;
        }

        try {
            $language = Grav::instance()['language'];
            $active = $language->getActive();
        } catch (\Throwable) {
            return null;
        }

        return is_string($active) && $active !== '' ? $active : null;
    }

    /**
     * Whether this is a frontend request: not the admin (classic Admin, or an API request, which registers
     * `$grav['admin']`) and not the command line.
     *
     * @return bool
     */
    protected function isSiteRequest(): bool
    {
        return !defined('GRAV_CLI') && !Utils::isAdminPlugin();
    }

    /**
     * @return FlexTranslateConfig
     */
    protected function buildTranslateConfig(): FlexTranslateConfig
    {
        $translate = $this->getConfig('data.translate');
        if (!is_array($translate) || empty($translate['fields']) || !is_array($translate['fields'])) {
            return FlexTranslateConfig::disabled();
        }

        $class = $this->getObjectClass();
        if (in_array($this->type, FlexDirectoryConfig::OWN_STORAGE_TYPES, true)
            || !is_a($class, FlexObject::class, true)
            || is_a($class, FlexTranslateInterface::class, true)
        ) {
            return FlexTranslateConfig::disabled();
        }

        $languages = [];
        $chains = [];
        $fallback = true;
        try {
            $grav = Grav::instance();
            $language = $grav['language'];
            $fallback = (bool)$grav['config']->get('system.languages.translations_fallback', true);
            if ($language->enabled()) {
                $languages = array_values(array_map('strval', (array)$language->getLanguages()));
                foreach ($languages as $code) {
                    $chains[$code] = $language->getFallbackLanguages($code);
                }
            }
        } catch (\Throwable) {
            // No language service: nothing to translate into.
        }

        $source = is_string($translate['source'] ?? null) && $translate['source'] !== '' ? $translate['source'] : ($this->getDefaultLanguage() ?? 'en');

        return FlexTranslateConfig::create($translate['fields'], $source, $languages, $fallback, $chains);
    }

    /**
     * The site's default language, or null on a site without languages.
     *
     * @return string|null
     */
    protected function getDefaultLanguage(): ?string
    {
        try {
            $default = Grav::instance()['language']->getDefault();
        } catch (\Throwable) {
            return null;
        }

        return is_string($default) && $default !== '' ? $default : null;
    }

    /**
     * The object in a language, made once per base object and language for the rest of the request.
     *
     * @param FlexObjectInterface $object
     * @param string $lang
     * @return FlexObjectInterface
     */
    protected function translateObject(FlexObjectInterface $object, string $lang): FlexObjectInterface
    {
        if (!$object instanceof FlexObject || $object->isTranslation()) {
            return $object;
        }

        $storageKey = $object->getStorageKey();
        $cached = $this->translatedObjects[$lang][$storageKey] ?? null;
        if ($cached && $cached[0] === $object) {
            return $cached[1];
        }

        $translated = $object->getTranslation($lang, true) ?? $object;
        $this->translatedObjects[$lang][$storageKey] = [$object, $translated];

        return $translated;
    }

    protected function loadCachedObjects(array $fetch): array
    {
        if (!$fetch) {
            return [];
        }

        /** @var Debugger $debugger */
        $debugger = Grav::instance()['debugger'];

        $cache = $this->getCache('object');

        // Attempt to fetch missing rows from the cache.
        $fetched = [];
        try {
            $loading = count($fetch);

            $debugger->startTimer('flex-objects', sprintf('Flex: Loading %d %s', $loading, $this->type));

            // Encode storage keys for cache compatibility (Symfony cache reserves certain characters)
            $encodedFetch = array_map([$this, 'encodeCacheKey'], $fetch);
            $encodedFetched = (array)$cache->getMultiple($encodedFetch);

            // Decode the keys back to original storage keys
            foreach ($encodedFetched as $encodedKey => $value) {
                $fetched[$this->decodeCacheKey($encodedKey)] = $value;
            }

            if ($fetched) {
                // A queryable storage checks the cached objects against the metadata of these keys, not the full index.
                $storage = $this->getStorage();
                $meta = null;
                $index = null;
                if (!isset($this->indexes['storage_key']) && $storage instanceof FlexQueryableStorageInterface) {
                    $meta = $storage->getMetaData(array_map('strval', array_keys($fetched)));
                } else {
                    $index = $this->loadIndex('storage_key');
                }

                // Make sure cached objects are up to date: compare against index checksum/timestamp.
                /**
                 * @var string $key
                 * @var mixed $value
                 */
                foreach ($fetched as $key => $value) {
                    if ($value instanceof FlexObjectInterface) {
                        $objectMeta = $value->getMetaData();
                    } else {
                        $objectMeta = $value['__META'] ?? [];
                    }
                    $indexMeta = $index ? $index->getMetaData($key) : (array)($meta[$key] ?? []);
                    if (!$indexMeta && $index && ($pos = strpos($key, '|')) !== false) {
                        // A translated page key (`folder|template.lang`) is not in the index: the folder's
                        // entry is, and its checksum covers every file in the folder, translations included.
                        $indexMeta = $index->getMetaData(substr($key, 0, $pos));
                    }

                    $indexChecksum = $indexMeta['checksum'] ?? $indexMeta['storage_timestamp'] ?? null;
                    $objectChecksum = $objectMeta['checksum'] ?? $objectMeta['storage_timestamp'] ?? null;
                    if ($indexChecksum !== $objectChecksum) {
                        unset($fetched[$key]);
                    }
                }
            }

        } catch (InvalidArgumentException $e) {
            $debugger->addException($e);
        }

        return $fetched;
    }

    /**
     * @return void
     */
    public function reloadIndex(): void
    {
        // The index and the objects share a cache namespace, rendered output has one of its own.
        $this->getCache('index')->clear();
        $this->getCache('render')->clear();
        // Objects in memory are dropped too, also while the reload is deferred: an object the storage wrote in the
        // same second has the timestamp of the one held here, so the timestamp check would not catch it. A memory
        // object cache is not the index cache's namespace, so it is cleared on its own.
        $objectCache = $this->getCache('object');
        if ($objectCache instanceof MemoryCache) {
            $objectCache->clear();
        }
        $this->objects = [];
        $this->translatedObjects = [];
        if ($this->indexReloadDeferred) {
            // Many writes in a row (a delete plan): the index is rebuilt on its next use, or once when the
            // deferral ends, instead of after every write.
            $this->indexReloadPending = true;
            $this->indexes = [];

            return;
        }
        // The index class by name: getIndex() would build the index once more when none is in memory.
        // A queryable storage has no index file to bring up to date: its index is read on its next use.
        if (!$this->hasQueryableStorage()) {
            /** @phpstan-var class-string<FlexIndexInterface> $className */
            $className = $this->getIndexClass();
            $className::loadEntriesFromStorage($this->getStorage());
        }

        $this->indexes = [];
    }

    /**
     * Defer the index rebuild that every save and delete does until the deferral ends, for code that writes many
     * objects of the directory in a row. Caches are still cleared after every write, so anything reading the index
     * meanwhile rebuilds it and sees the current data. Ending the deferral rebuilds the index once when anything was
     * written.
     *
     * @param bool $defer
     * @return void
     * @since 2.2.43
     */
    public function deferIndexReload(bool $defer): void
    {
        $this->indexReloadDeferred = $defer;
        if (!$defer && $this->indexReloadPending) {
            $this->indexReloadPending = false;
            $this->reloadIndex();
        }
    }

    /**
     * Save many objects of this directory at once: the ones already stored go to the storage in one write (one
     * `replaceRows()` call, so a single-file storage writes its file once), and the index is rebuilt once at the end.
     * Every object still fires `onFlexObjectBeforeSave` and `onFlexObjectAfterSave`, as its own `save()` would.
     *
     * New objects, objects of another directory, translated objects and objects whose class saves in its own way
     * (accounts, groups, pages) are saved one by one with their own `save()`, still with a single index rebuild.
     *
     * @param iterable<FlexObjectInterface> $objects
     * @return void
     * @since 2.2.43
     */
    public function saveObjects(iterable $objects): void
    {
        $batch = [];
        $single = [];
        foreach ($objects as $object) {
            if ($object instanceof FlexObject
                && $object->getFlexDirectory() === $this
                && !$object->isTranslation()
                && $object->getStorageKey() !== ''
                && isset($object->getMetaData()['storage_key'])
                && (new \ReflectionMethod($object, 'save'))->getDeclaringClass()->getName() === FlexObject::class
            ) {
                $batch[$object->getStorageKey()] = $object;
            } else {
                $single[] = $object;
            }
        }

        $deferred = $this->indexReloadDeferred;
        $this->deferIndexReload(true);
        try {
            FlexObject::saveStoredObjects($this, array_values($batch));
            foreach ($single as $object) {
                $object->save();
            }
        } finally {
            if (!$deferred) {
                $this->deferIndexReload(false);
            }
        }
    }

    /**
     * Cache key of the index entries. Includes the declared index fields, so a blueprint that adds or removes one
     * never reads entries cached for the old list.
     *
     * @return string
     */
    protected function getIndexCacheKey(): string
    {
        $storage = $this->getStorage();
        $fields = $this->getIndexFields();
        if (!$fields) {
            return '__keys';
        }

        $relations = method_exists($storage, 'getIndexRelations') ? $storage->getIndexRelations() : [];

        return '__keys.' . substr(sha1((string)json_encode([$fields, $relations])), 0, 12);
    }

    /**
     * @param string $scope
     * @param string $action
     * @return string
     */
    public function getAuthorizeRule(string $scope, string $action): string
    {
        if (!$this->_authorize) {
            $config = $this->getConfig('admin.permissions');
            if ($config) {
                $this->_authorize = array_key_first($config) . '.%2$s';
            } else {
                $this->_authorize = '%1$s.flex-object.%2$s';
            }
        }

        return sprintf($this->_authorize, $scope, $action);
    }

    /**
     * Rule that also grants an action on a directory whose permission group was generated from the blueprint
     * (`flex.<type>`): such a directory had no permissions of its own before, so `<scope>.flex-object.<action>`
     * keeps granting what it granted. Null for directories that declare their own permissions.
     *
     * @param string $scope
     * @param string $action
     * @return string|null
     */
    public function getLegacyAuthorizeRule(string $scope, string $action): ?string
    {
        $this->getConfig();

        return $this->derivedPermissions ? "{$scope}.flex-object.{$action}" : null;
    }

    /**
     * Whether the permission group of this directory was generated because its blueprint is in short form (no
     * `config.admin` and no storage spelled out).
     *
     * @return bool
     */
    public function hasDerivedPermissions(): bool
    {
        $this->getConfig();

        return $this->derivedPermissions;
    }

    /**
     * Type and blueprint of the directory, for error messages.
     *
     * @return string
     */
    public function describe(): string
    {
        return sprintf('flex type "%s" (blueprint %s)', $this->type, $this->blueprint_file);
    }

    /**
     * @param string $type_view
     * @param string $context
     * @return Blueprint
     */
    protected function getBlueprintInternal(string $type_view = '', string $context = '')
    {
        // The flex-objects plugin contributes its own fields only in admin scope,
        // and during an API request the admin proxy is not registered until
        // routing. Anything that reaches a directory before that -- permission
        // registration does, by way of getConfig() -- would otherwise freeze the
        // un-merged blueprint here for the rest of the request, silently dropping
        // every field the plugin adds. Cache the two scopes separately.
        // (getgrav/grav-plugin-admin2#160)
        $isAdmin = isset(Grav::instance()['admin']);
        $cacheKey = $isAdmin ? $type_view . "\0admin" : $type_view;

        if (!isset($this->blueprints[$cacheKey])) {
            if (!file_exists($this->blueprint_file)) {
                throw new RuntimeException(sprintf('Flex: Blueprint file for %s is missing', $this->describe()));
            }

            $parts = explode('.', rtrim($type_view, '.'), 2);
            $type = array_shift($parts);
            $view = array_shift($parts) ?: '';

            $blueprint = new Blueprint($this->getBlueprintFile($view));
            $blueprint->addDynamicHandler('data', function (array &$field, $property, array &$call) {
                $this->dynamicDataField($field, $property, $call);
            });
            $blueprint->addDynamicHandler('flex', function (array &$field, $property, array &$call) {
                $this->dynamicFlexField($field, $property, $call);
            });
            $blueprint->addDynamicHandler('authorize', function (array &$field, $property, array &$call) {
                $this->dynamicAuthorizeField($field, $property, $call);
            });

            if ($context) {
                $blueprint->setContext($context);
            }

            try {
                $blueprint->load($type ?: null);
            } catch (RuntimeException $e) {
                throw $this->withContext($e, 'Failed to load the blueprint');
            }
            if ($isAdmin && $blueprint->get('type') === 'flex-objects') {
                $blueprintBase = (new Blueprint('plugin://flex-objects/blueprints/flex-objects.yaml'))->load();
                $blueprint->extend($blueprintBase, true);
            }

            $this->blueprints[$cacheKey] = $blueprint;
        }

        return $this->blueprints[$cacheKey];
    }

    /**
     * @param array $field
     * @param string $property
     * @param array $call
     * @return void
     */
    protected function dynamicDataField(array &$field, $property, array $call)
    {
        $params = $call['params'];
        if (is_array($params)) {
            $function = array_shift($params);
        } else {
            $function = $params;
            $params = [];
        }

        $object = $call['object'];
        if ($function === '\Grav\Common\Page\Pages::pageTypes') {
            $page = $object instanceof PageInterface ? $object : null;
            $params = [$page && $page->isModule() ? 'modular' : 'standard', $page];
        }

        // Security guard. A registered `data` handler makes Blueprint::init()
        // dispatch here instead of Blueprint::dynamicData(), so this method must
        // enforce the same guard or it becomes an unprotected bypass of that
        // fix: is_callable() alone happily accepts exec/system/... and a
        // trampoline callable smuggled in as a parameter. Reuse the exact check
        // both paths share. (GHSA-fj2p-qj2f-74v5, GHSA-c4wf-2xxc-68qm)
        if (!Blueprint::isSafeDynamicCall($function, $params, (bool)($call['trusted'] ?? false))) {
            return;
        }

        $data = null;
        if (is_callable($function)) {
            $data = call_user_func_array($function, $params);
        }

        // If function returns a value,
        if (null !== $data) {
            if (is_array($data) && isset($field[$property]) && is_array($field[$property])) {
                // Combine field and @data-field together.
                $field[$property] += $data;
            } else {
                // Or create/replace field with @data-field.
                $field[$property] = $data;
            }
        }
    }

    /**
     * @param array $field
     * @param string $property
     * @param array $call
     * @return void
     */
    protected function dynamicFlexField(array &$field, $property, array $call): void
    {
        $params = (array)$call['params'];
        $object = $call['object'] ?? null;
        $method = array_shift($params);
        $not = false;
        if (str_starts_with((string) $method, '!')) {
            $method = substr((string) $method, 1);
            $not = true;
        } elseif (str_starts_with((string) $method, 'not ')) {
            $method = substr((string) $method, 4);
            $not = true;
        }
        $method = trim((string) $method);

        // A directive written in page frontmatter is not trusted, and may only ask
        // whether the object exists. Any other method could change or remove the
        // object. A directive from a blueprint file may call any method, the same
        // rule dynamicDataField() applies to its callables.
        if (!($call['trusted'] ?? false) && (strtolower($method) !== 'exists' || $params)) {
            return;
        }

        if ($object && method_exists($object, $method)) {
            $value = $object->{$method}(...$params);
            if (is_array($value) && isset($field[$property]) && is_array($field[$property])) {
                $value = $this->mergeArrays($field[$property], $value);
            }
            $value = $not ? !$value : $value;

            if ($property === 'ignore' && $value) {
                Blueprint::addPropertyRecursive($field, 'validate', ['ignore' => true]);
            } else {
                $field[$property] = $value;
            }
        }
    }

    /**
     * @param array $field
     * @param string $property
     * @param array $call
     * @return void
     */
    protected function dynamicAuthorizeField(array &$field, $property, array $call): void
    {
        $params = (array)$call['params'];
        $object = $call['object'] ?? null;
        $permission = array_shift($params);
        $not = false;
        if (str_starts_with((string) $permission, '!')) {
            $permission = substr((string) $permission, 1);
            $not = true;
        } elseif (str_starts_with((string) $permission, 'not ')) {
            $permission = substr((string) $permission, 4);
            $not = true;
        }
        $permission = trim((string) $permission);

        if ($object) {
            $value = $object->isAuthorized($permission) ?? false;

            $field[$property] = $not ? !$value : $value;
        }
    }

    /**
     * @param array $array1
     * @param array $array2
     * @return array
     */
    protected function mergeArrays(array $array1, array $array2): array
    {
        foreach ($array2 as $key => $value) {
            if (is_array($value) && isset($array1[$key]) && is_array($array1[$key])) {
                $array1[$key] = $this->mergeArrays($array1[$key], $value);
            } else {
                $array1[$key] = $value;
            }
        }

        return $array1;
    }

    /**
     * @return FlexStorageInterface
     */
    protected function createStorage(): FlexStorageInterface
    {
        $this->collection = $this->createCollection([]);

        $storage = $this->getConfig('data.storage');

        if (!is_array($storage)) {
            $storage = ['options' => ['folder' => $storage]];
        }

        $className = $storage['class'] ?? SimpleStorage::class;
        $options = $storage['options'] ?? [];

        // Relation fields among the index fields are stored as keys (strings), the way related() reads them.
        if (is_array($options) && !empty($options['index_fields']) && !isset($options['index_relations'])) {
            $options['index_relations'] = $this->getRelationFields();
        }

        // What a storage may need from its directory, read when the storage asks: `translate_config` returns the
        // directory's FlexTranslateConfig and `content_language` the language objects load in (see
        // getContentLanguage()), so a storage that keeps values per language follows the directory without looking
        // it up. Storages that don't know these options ignore them. The directory is held weakly: a storage that
        // outlives it gets the answers of a directory that isn't translatable.
        if (is_array($options)) {
            $directory = \WeakReference::create($this);
            $options['translate_config'] ??= static fn (): FlexTranslateConfig => $directory->get()?->getTranslateConfig() ?? FlexTranslateConfig::disabled();
            $options['content_language'] ??= static fn (): string => $directory->get()?->getContentLanguage() ?? '';
        }

        if (!is_a($className, FlexStorageInterface::class, true)) {
            throw new \RuntimeException(sprintf('Flex: Bad storage class %s in %s: it must implement FlexStorageInterface', $className, $this->describe()));
        }

        try {
            return new $className($options);
        } catch (\InvalidArgumentException | RuntimeException $e) {
            throw $this->withContext($e, 'Failed to create the storage');
        }
    }

    /**
     * Add the flex type and blueprint path to an exception message, keeping the exception class. Exceptions of
     * other classes than the plain SPL ones are returned unchanged, as their constructors may differ.
     *
     * @param \RuntimeException|\InvalidArgumentException $e
     * @param string $what
     * @return \RuntimeException|\InvalidArgumentException
     */
    protected function withContext(\RuntimeException|\InvalidArgumentException $e, string $what): \RuntimeException|\InvalidArgumentException
    {
        $class = get_class($e);
        if (!in_array($class, [\RuntimeException::class, \InvalidArgumentException::class], true) || str_contains($e->getMessage(), $this->describe())) {
            return $e;
        }

        return new $class(sprintf('Flex: %s of %s: %s', $what, $this->describe(), $e->getMessage()), (int)$e->getCode(), $e);
    }

    /**
     * @param string $keyField
     * @return FlexIndexInterface
     * @phpstan-return FlexIndexInterface<FlexObjectInterface>
     */
    protected function loadIndex(string $keyField): FlexIndexInterface
    {
        static $i = 0;

        $index = $this->indexes[$keyField] ?? null;
        if (null !== $index) {
            return $index;
        }

        $index = $this->indexes['storage_key'] ?? null;
        if (null === $index) {
            $i++;
            $j = $i;
            /** @var Debugger $debugger */
            $debugger = Grav::instance()['debugger'];
            $debugger->startTimer('flex-keys-' . $this->type . $j, "Flex: Loading {$this->type} index");

            $storage = $this->getStorage();
            $cache = $this->getCache('index');
            $cacheKey = $this->getIndexCacheKey();

            try {
                $keys = $cache->get($cacheKey);
            } catch (InvalidArgumentException $e) {
                $debugger->addException($e);
                $keys = null;
            }

            if (!is_array($keys)) {
                /** @phpstan-var class-string $className */
                $className = $this->getIndexClass();
                $keys = $className::loadEntriesFromStorage($storage);
                if (!$cache instanceof MemoryCache) {
                    $debugger->addMessage(
                        sprintf('Flex: Caching %s index of %d objects', $this->type, count($keys)),
                        'debug'
                    );
                }
                try {
                    $cache->set($cacheKey, $keys);
                } catch (InvalidArgumentException $e) {
                    $debugger->addException($e);
                    // TODO: log about the issue.
                }
            }

            $ordering = $this->getConfig('data.ordering', []);

            // We need to do this in two steps as orderBy() calls loadIndex() again and we do not want infinite loop.
            $this->indexes['storage_key'] = $index = $this->createIndex($keys, 'storage_key');
            if ($ordering) {
                /** @var FlexCollectionInterface<FlexObjectInterface> $collection */
                $collection = $this->indexes['storage_key']->orderBy($ordering);
                $this->indexes['storage_key'] = $index = $collection->getIndex();
            }

            $debugger->stopTimer('flex-keys-' . $this->type . $j);
        }

        if ($keyField !== 'storage_key') {
            $this->indexes[$keyField] = $index = $index->withKeyField($keyField ?: null);
        }

        return $index;
    }

    /**
     * @param string $action
     * @return string
     */
    protected function getAuthorizeAction(string $action): string
    {
        // Handle special action save, which can mean either update or create.
        if ($action === 'save') {
            $action = 'create';
        }

        return $action;
    }
    /**
     * @return UserInterface|null
     */
    protected function getActiveUser(): ?UserInterface
    {
        /** @var UserInterface|null $user */
        $user = Grav::instance()['user'] ?? null;

        return $user;
    }

    /**
     * @return string
     */
    protected function getAuthorizeScope(): string
    {
        return isset(Grav::instance()['admin']) ? 'admin' : 'site';
    }

    // DEPRECATED METHODS

    /**
     * @return string
     * @deprecated 1.6 Use ->getFlexType() method instead.
     */
    public function getType(): string
    {
        user_error(self::class . '::' . __FUNCTION__ . '() is deprecated since Grav 1.6, use ->getFlexType() method instead', E_USER_DEPRECATED);

        return $this->type;
    }

    /**
     * @param array $data
     * @param string|null $key
     * @return FlexObjectInterface
     * @deprecated 1.7 Use $object->update()->save() instead.
     */
    public function update(array $data, ?string $key = null): FlexObjectInterface
    {
        user_error(self::class . '::' . __FUNCTION__ . '() should not be used anymore: use $object->update()->save() instead.', E_USER_DEPRECATED);

        $object = null !== $key ? $this->getIndex()->get($key): null;

        $storage = $this->getStorage();

        if (null === $object) {
            $object = $this->createObject($data, $key ?? '', true);
            $key = $object->getStorageKey();

            if ($key) {
                $storage->replaceRows([$key => $object->prepareStorage()]);
            } else {
                $storage->createRows([$object->prepareStorage()]);
            }
        } else {
            $oldKey = $object->getStorageKey();
            $object->update($data);
            $newKey = $object->getStorageKey();

            if ($oldKey !== $newKey) {
                if (method_exists($object, 'triggerEvent')) {
                    $object->triggerEvent('move');
                }
                $storage->renameRow($oldKey, $newKey);
                // TODO: media support.
            }

            $object->save();
        }

        try {
            $this->clearCache();
        } catch (InvalidArgumentException $e) {
            /** @var Debugger $debugger */
            $debugger = Grav::instance()['debugger'];
            $debugger->addException($e);

            // Caching failed, but we can ignore that for now.
        }

        return $object;
    }

    /**
     * @param string $key
     * @return FlexObjectInterface|null
     * @deprecated 1.7 Use $object->delete() instead.
     */
    public function remove(string $key): ?FlexObjectInterface
    {
        user_error(self::class . '::' . __FUNCTION__ . '() should not be used anymore: use $object->delete() instead.', E_USER_DEPRECATED);

        $object = $this->getIndex()->get($key);
        if (!$object) {
            return null;
        }

        $object->delete();

        return $object;
    }
}
