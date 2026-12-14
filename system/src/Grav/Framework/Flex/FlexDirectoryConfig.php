<?php

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex;

use Grav\Framework\File\Formatter\YamlFormatter;
use Grav\Framework\Flex\Interfaces\FlexQueryableStorageInterface;
use Grav\Framework\Flex\Interfaces\FlexStorageInterface;
use Grav\Framework\Flex\Storage\AbstractFilesystemStorage;
use Grav\Framework\Flex\Storage\FolderStorage;
use Grav\Framework\Flex\Storage\SimpleStorage;
use InvalidArgumentException;
use function array_key_exists;
use function in_array;
use function is_array;
use function is_string;

/**
 * Expands a short-form Flex directory blueprint into the full `config` array.
 *
 * The rule is "fill only what is missing": every key a blueprint spells out is
 * kept as written, so full-form blueprints come out unchanged apart from the
 * defaults they never declared. The short form adds a few optional top-level
 * keys (`icon`, `label`, `export`, `translate`) and field hints (`list`, `search`,
 * `filter`, `index`, `translate`) on the fields in `form.fields`. Fields of `type: relation` add their
 * `config.relationships` entries and, with `index: true` fields, the index fields
 * of the storage.
 *
 * Storage can be picked by a registered type name (`storage: database`, see
 * {@see registerStorageType()}), at the top level of the blueprint or in
 * `config.data.storage`.
 *
 * Pure functions only: no Grav instance, no file access. The one piece of state
 * is the registry of storage types, which plugins fill.
 */
final class FlexDirectoryConfig
{
    /** Field types that only group or decorate other fields and hold no data of their own. */
    public const CONTAINER_TYPES = ['tabs', 'tab', 'section', 'fieldset', 'columns', 'column', 'conditional', 'element'];

    /** Field types that display something but store nothing. */
    public const DISPLAY_TYPES = ['spacer', 'display', 'separator', 'divider'];

    /** Field types good for a title, a link column or the edit screen heading. */
    public const TITLE_TYPES = ['text', 'email', 'url', 'tel'];

    /** Field types searched when nothing else says which fields to search. */
    public const SEARCH_TYPES = ['text', 'email', 'url', 'tel', 'textarea', 'markdown', 'editor'];

    /** Field types left out of the default list columns: hidden, secret, long or structured values. */
    public const NON_LIST_TYPES = ['hidden', 'password', '2fa_secret', 'textarea', 'markdown', 'editor', 'list', 'array', 'elements', 'frontmatter', 'key-value', 'ignore'];

    /** Flex type names that may build a file path (the default index file `user-data://flex/indexes/{type}.json`). */
    public const TYPE_NAME_REGEX = '/^[a-z0-9][a-z0-9_-]*$/';

    /** What a relation does to the objects pointing at a target that gets deleted. */
    public const ON_DELETE = ['restrict', 'nullify', 'cascade'];

    /** Names a storage type can be registered under. */
    public const STORAGE_TYPE_REGEX = '/^[a-z][a-z0-9_-]*$/';

    /** Built-in types with index and storage classes of their own, which can't use a registered or queryable storage. */
    public const OWN_STORAGE_TYPES = ['user-accounts', 'user-groups', 'pages'];

    /** @var array<string,class-string<FlexStorageInterface>> Storage types by name, see {@see registerStorageType()}. */
    private static array $storageTypes = [];

    /**
     * Register a storage type, so blueprints can pick the storage class by name: `storage: <name>` at the top level,
     * or `data.storage: <name>` (or `{ type: <name>, options: {...} }`) in the config. The flex-objects plugin
     * registers `database` this way, before it registers its directories.
     *
     * @param string $name Lowercase letters, digits, `-` and `_`, starting with a letter.
     * @param string $class A class implementing {@see FlexStorageInterface}.
     * @return void
     * @throws InvalidArgumentException When the name or the class is not valid.
     * @since 2.2.43
     */
    public static function registerStorageType(string $name, string $class): void
    {
        if (!preg_match(static::STORAGE_TYPE_REGEX, $name)) {
            throw new InvalidArgumentException(sprintf('Flex storage type name "%s" has to match %s', $name, static::STORAGE_TYPE_REGEX));
        }
        if (!is_a($class, FlexStorageInterface::class, true)) {
            throw new InvalidArgumentException(sprintf('Flex storage type "%s": class %s has to implement %s', $name, $class, FlexStorageInterface::class));
        }

        self::$storageTypes[$name] = $class;
    }

    /**
     * The storage class registered under a name, or null.
     *
     * @param string $name
     * @return string|null
     * @phpstan-return class-string<FlexStorageInterface>|null
     * @since 2.2.43
     */
    public static function getStorageType(string $name): ?string
    {
        return self::$storageTypes[$name] ?? null;
    }

    /**
     * Expand a blueprint into its full `config` array.
     *
     * @param string $type Flex type (directory name).
     * @param array $blueprint The whole blueprint: `title`, `description`, `icon`, `label`, `export`, `translate`,
     *                         `config` and `form.fields` are read, everything else is ignored.
     * @param bool|null $derivePermissions Whether to add the generated `flex.<type>` group; null decides from the
     *                                     blueprint with {@see derivesPermissions()}.
     * @param string|null $defaultLanguage The site's default language: the source language of translatable content
     *                                     when the blueprint's `translate.source` doesn't name one.
     * @return array The `config` array with every missing default filled in.
     */
    public static function normalize(string $type, array $blueprint, ?bool $derivePermissions = null, ?string $defaultLanguage = null): array
    {
        $config = is_array($blueprint['config'] ?? null) ? $blueprint['config'] : [];
        $derivePermissions ??= static::derivesPermissions($blueprint);

        $title = is_string($blueprint['title'] ?? null) && $blueprint['title'] !== '' ? $blueprint['title'] : ucfirst($type);
        $fields = static::flattenFields(is_array($blueprint['form']['fields'] ?? null) ? $blueprint['form']['fields'] : []);

        // Storage: `config.data.storage` (blueprint, plugin defaults or site config) wins, then the top-level
        // `storage` key, then the derived default. The string shorthand picks SimpleStorage with the formatter from
        // the file extension; a registered storage type name picks that class.
        if (!isset($config['data']['storage'])) {
            $short = $blueprint['storage'] ?? null;
            $config['data']['storage'] = $short !== null && $short !== '' && $short !== [] ? $short : "user-data://flex-objects/{$type}.json";
        }
        $unknown = static::unknownStorageName($config['data']['storage']);
        if (null !== $unknown) {
            // An unknown storage type falls back to the default file storage, so a typo or a storage type from a
            // plugin that isn't installed doesn't take the site down. The built-in accounts, groups and pages types
            // have no safe default (an empty account list would reopen the first-account setup), so they still throw.
            if (in_array($type, static::OWN_STORAGE_TYPES, true)) {
                throw static::unknownStorageType($type, $unknown);
            }
            $config['data']['storage'] = "user-data://flex-objects/{$type}.json";
            $config['data']['storage_unknown'] = $unknown;
        }
        $config['data']['storage'] = static::resolveStorageType($type, $config['data']['storage'], $config);

        // Relations and declared index fields.
        foreach (static::deriveRelationships($type, $fields) as $name => $relationship) {
            if (!isset($config['relationships'][$name])) {
                $config['relationships'][$name] = $relationship;
            }
        }
        $indexFields = static::deriveIndexFields($fields);
        if ($indexFields) {
            $config['data']['storage'] = static::withIndexFields($type, $config['data']['storage'], $indexFields);
        }

        $admin = isset($config['admin']) && is_array($config['admin']) ? $config['admin'] : [];

        // One spelling: `admin.views.<view>` is copied to `admin.<view>` when only the old spelling exists, and sits
        // underneath a partial `admin.<view>` (what that block spells out wins, `fields` as a whole).
        // The `views` keys stay so code that reads them keeps working.
        foreach (['list', 'edit', 'configure'] as $view) {
            $legacy = $admin['views'][$view] ?? null;
            if (!is_array($legacy)) {
                continue;
            }
            if (!isset($admin[$view]) || !is_array($admin[$view])) {
                $admin[$view] = $legacy;
                continue;
            }

            $merged = array_replace_recursive($legacy, $admin[$view]);
            if (isset($admin[$view]['fields'])) {
                $merged['fields'] = $admin[$view]['fields'];
            }
            $admin[$view] = $merged;
        }

        if ($derivePermissions) {
            $admin['permissions'] = [
                "flex.{$type}" => ['type' => 'crudpl', 'label' => $title],
            ];
        }

        // List columns.
        if (!isset($admin['list']['fields'])) {
            $admin['list']['fields'] = static::deriveListFields($fields);
        }
        $listFields = is_array($admin['list']['fields'] ?? null) ? $admin['list']['fields'] : [];

        if (!isset($admin['list']['title'])) {
            foreach ($listFields as $name => $column) {
                if (is_array($column) && !empty($column['link'])) {
                    $admin['list']['title'] = (string)$name;
                    break;
                }
            }
        }

        // Search fields.
        if (!isset($config['data']['search']['fields'])) {
            $search = static::deriveSearchFields($fields, $listFields);
            if ($search) {
                $config['data']['search']['fields'] = $search;
            }
        }

        // Edit screen heading.
        if (!isset($admin['edit']['title']['template'])) {
            $label = $blueprint['label'] ?? null;
            if (is_string($label) && $label !== '') {
                $admin['edit']['title']['template'] = $label;
            } else {
                $first = static::firstTitleField($fields);
                if ($first !== null) {
                    $admin['edit']['title']['template'] = "{{ object.{$first} }}";
                }
            }
        }

        // Menu: only when the blueprint has no `admin.menu` at all, so an explicit (or empty) menu is respected.
        // A partial `admin.menu.list` block keeps what it spells out and gets the missing keys filled in.
        if (!array_key_exists('menu', $admin) || (is_array($admin['menu']) && is_array($admin['menu']['list'] ?? null))) {
            $permissions = is_array($admin['permissions'] ?? null) ? $admin['permissions'] : [];
            $prefix = $permissions ? (string)array_key_first($permissions) : 'admin.flex-object';
            $admin['menu']['list'] = ($admin['menu']['list'] ?? []) + [
                'route' => "/{$type}",
                'title' => $title,
                'icon' => static::normalizeIcon($blueprint['icon'] ?? null) ?? 'fa-list',
                'authorize' => ["{$prefix}.list", 'admin.super'],
                'priority' => 0,
            ];
        }

        if (!isset($admin['router']['path'])) {
            $admin['router']['path'] = "/{$type}";
        }

        if (!isset($admin['template'])) {
            $admin['template'] = 'default';
        }

        // Export is opt-in: never derived unless the blueprint says `export: true`.
        if (!isset($admin['export'])) {
            $export = $blueprint['export'] ?? null;
            if ($export === true || is_array($export)) {
                $admin['export'] = array_replace_recursive([
                    'enabled' => true,
                    'method' => 'jsonSerialize',
                    'formatter' => ['class' => YamlFormatter::class],
                    'filename' => $type,
                ], is_array($export) ? $export : []);
            }
        }

        $config['admin'] = $admin;

        // Translatable content: the fields with `translate: true` and the language of the base data.
        // `config.data.translate.source` (blueprint, plugin defaults or site config) wins over the top-level
        // `translate.source`, which wins over the site's default language.
        if (!isset($config['data']['translate']['fields'])) {
            $explicit = is_array($config['data']['translate'] ?? null) ? $config['data']['translate'] : [];
            $top = is_array($blueprint['translate'] ?? null) ? $blueprint['translate'] : [];
            $translate = static::deriveTranslate($fields, $config['data']['storage'], array_filter($explicit) + $top, $defaultLanguage);
            if ($translate) {
                $config['data']['translate'] = $translate + $explicit;
            }
        } elseif (is_array($config['data']['translate']) && empty($config['data']['translate']['source']) && $defaultLanguage) {
            $config['data']['translate']['source'] = $defaultLanguage;
        }

        // A queryable storage (a database) works out which values it keeps from the fields, so it gets them in its
        // options, as the rest of the config ended up. Options the config spells out win.
        $storage = $config['data']['storage'];
        if (is_array($storage) && static::isQueryableClass($storage['class'] ?? null)) {
            $options = is_array($storage['options'] ?? null) ? $storage['options'] : [];
            $options += [
                'type' => $type,
                'fields' => static::storageFields($fields),
                'index_fields' => $indexFields,
                'search_fields' => array_values(array_map('strval', (array)($config['data']['search']['fields'] ?? []))),
                'list_fields' => array_map('strval', array_keys(is_array($admin['list']['fields'] ?? null) ? $admin['list']['fields'] : [])),
            ];
            $config['data']['storage']['options'] = $options;
        }

        return $config;
    }

    /**
     * `data.translate` of a directory with translatable content: `{ source, fields, refused }`, where `fields` lists
     * the fields with `translate: true` that can hold one value per language, and `refused` the ones that can't,
     * with the reason (`type`, `index` or `key`). Empty when no field asks to be translated.
     *
     * @param array<string,array> $fields Flattened data fields, see {@see flattenFields()}.
     * @param mixed $storage The resolved `data.storage`.
     * @param mixed $translate The blueprint's top-level `translate` block.
     * @param string|null $defaultLanguage
     * @return array
     */
    public static function deriveTranslate(array $fields, $storage, $translate, ?string $defaultLanguage = null): array
    {
        $keyField = is_array($storage) && is_string($storage['options']['key'] ?? null) ? $storage['options']['key'] : null;

        $list = [];
        $refused = [];
        foreach ($fields as $name => $field) {
            if (($field['translate'] ?? false) !== true) {
                continue;
            }

            $name = (string)$name;
            if (in_array($field['type'] ?? 'text', FlexTranslateConfig::REFUSED_TYPES, true)) {
                $refused[$name] = 'type';
            } elseif (($field['index'] ?? false) === true) {
                $refused[$name] = 'index';
            } elseif ($name === $keyField || $name === FlexTranslateConfig::KEY) {
                $refused[$name] = 'key';
            } else {
                $list[] = $name;
            }
        }

        if (!$list && !$refused) {
            return [];
        }

        $source = is_array($translate) && is_string($translate['source'] ?? null) && $translate['source'] !== '' ? $translate['source'] : $defaultLanguage;

        return ['source' => $source, 'fields' => $list, 'refused' => $refused];
    }

    /**
     * Resolve a registered storage type name in `data.storage`: the string `<name>`, or `{ type: <name>, ... }`,
     * becomes `{ class: <registered class>, options: { ...given options } }`. Any other string keeps its folder
     * meaning. Unknown type names never reach this method: normalize() swaps them for the default file storage first.
     * The built-in accounts, groups and pages types, and any directory whose index class loads its entries its own
     * way, can't use a registered type or a queryable storage.
     *
     * @param string $type
     * @param mixed $storage
     * @param array $config
     * @return mixed
     * @throws InvalidArgumentException
     */
    protected static function resolveStorageType(string $type, $storage, array $config)
    {
        $alias = null;
        if (is_string($storage)) {
            $class = static::getStorageType($storage);
            if (null !== $class) {
                $alias = $storage;
                $storage = ['class' => $class, 'options' => []];
            }
        } elseif (is_array($storage) && array_key_exists('type', $storage)) {
            $name = $storage['type'];
            $class = is_string($name) ? static::getStorageType($name) : null;
            if (null === $class) {
                throw static::unknownStorageType($type, is_scalar($name) ? (string)$name : gettype($name));
            }
            $alias = $name;
            unset($storage['type']);
            $storage['class'] = $class;
            $storage['options'] = is_array($storage['options'] ?? null) ? $storage['options'] : [];
        }

        $queryable = is_array($storage) && static::isQueryableClass($storage['class'] ?? null);
        if (null === $alias && !$queryable) {
            return $storage;
        }

        $what = null !== $alias ? "storage type `{$alias}`" : 'a queryable storage';
        if (in_array($type, static::OWN_STORAGE_TYPES, true)) {
            throw new InvalidArgumentException(sprintf('Flex type "%s" can\'t use %s: accounts, groups and pages keep their own index and storage classes', $type, $what));
        }
        $index = $config['data']['index'] ?? null;
        if ($queryable && is_string($index) && is_a($index, FlexIndex::class, true)
            && (new \ReflectionMethod($index, 'loadEntriesFromStorage'))->getDeclaringClass()->getName() !== FlexIndex::class) {
            throw new InvalidArgumentException(sprintf('Flex type "%s" can\'t use %s: its index class %s loads its entries its own way', $type, $what, $index));
        }

        return $storage;
    }

    /**
     * The storage type name in `data.storage` when no storage type of that name is registered: a bare word (no `/`
     * and no `.`, which can't be a folder or file) or `{ type: <name> }`. Null for a path, a class or a known type.
     *
     * @param mixed $storage
     * @return string|null
     */
    public static function unknownStorageName($storage): ?string
    {
        if (is_string($storage)) {
            return $storage !== '' && !str_contains($storage, '/') && !str_contains($storage, '.') && null === static::getStorageType($storage) ? $storage : null;
        }
        if (is_array($storage) && array_key_exists('type', $storage)) {
            $name = $storage['type'];
            if (is_string($name) && $name !== '') {
                return null !== static::getStorageType($name) ? null : $name;
            }

            // Empty, null, a number or a boolean: still unknown, under a name the doctor can show.
            return is_scalar($name) || null === $name ? (string)json_encode($name) : gettype($name);
        }

        return null;
    }

    /**
     * @param string $type
     * @param string $name
     * @return InvalidArgumentException
     */
    protected static function unknownStorageType(string $type, string $name): InvalidArgumentException
    {
        if ($name === 'database') {
            return new InvalidArgumentException(sprintf('Storage type `database` of flex type "%s" needs the flex-objects plugin 2.0 or newer', $type));
        }

        $known = array_keys(self::$storageTypes);

        return new InvalidArgumentException(sprintf('Unknown storage type `%s` for flex type "%s"; registered types: %s. A folder or file needs a path, such as `user-data://flex-objects/%s.json`', $name, $type, $known ? implode(', ', $known) : 'none', $type));
    }

    /**
     * @param mixed $class
     * @return bool
     */
    protected static function isQueryableClass($class): bool
    {
        return is_string($class) && is_a($class, FlexQueryableStorageInterface::class, true);
    }

    /**
     * Data fields for a queryable storage: `[dotted name => { type, multiple }]`.
     *
     * @param array<string,array> $fields Flattened data fields, see {@see flattenFields()}.
     * @return array<string,array{type:string,multiple:bool}>
     */
    protected static function storageFields(array $fields): array
    {
        $list = [];
        foreach ($fields as $name => $field) {
            $list[(string)$name] = ['type' => (string)($field['type'] ?? 'text'), 'multiple' => !empty($field['multiple'])];
        }

        return $list;
    }

    /**
     * The `config.relationships` entries of the relation fields: `{ type, cardinality, field, on_delete, inverse }`,
     * keyed by the dotted field name.
     *
     * The reverse name (`inverse`) is the field's own `inverse` when set (`false` hides it), else the source type.
     * When two or more relation fields of the type point at the same target without an `inverse` of their own,
     * the source type would name all of them: each is named `{type}.{field}` instead and carries
     * `inverse_clash: true`, so the doctor can ask for an `inverse:`.
     *
     * @param string $type
     * @param array<string,array> $fields Flattened data fields, see {@see flattenFields()}.
     * @return array<string,array>
     * @throws InvalidArgumentException When a relation field has no `to` or an unknown `on_delete`.
     */
    public static function deriveRelationships(string $type, array $fields): array
    {
        $relations = [];
        $defaults = [];
        foreach ($fields as $name => $field) {
            if (($field['type'] ?? null) !== 'relation') {
                continue;
            }

            $name = (string)$name;
            $to = $field['to'] ?? null;
            if (!is_string($to) || $to === '') {
                throw new InvalidArgumentException(sprintf('Relation field "%s" of flex type "%s" needs `to`: the type it points at', $name, $type));
            }
            $onDelete = $field['on_delete'] ?? 'restrict';
            if (!in_array($onDelete, static::ON_DELETE, true)) {
                throw new InvalidArgumentException(sprintf('Relation field "%s" of flex type "%s" has `on_delete: %s`, use one of %s', $name, $type, is_scalar($onDelete) ? var_export($onDelete, true) : gettype($onDelete), implode(', ', static::ON_DELETE)));
            }

            $inverse = $field['inverse'] ?? null;
            if ($inverse === false) {
                $inverse = false;
            } elseif (is_string($inverse) && $inverse !== '') {
                // Explicit name.
            } else {
                $inverse = $type;
                $defaults[$to][] = $name;
            }

            $relations[$name] = [
                'type' => $to,
                'cardinality' => !empty($field['multiple']) ? 'to-many' : 'to-one',
                'field' => $name,
                'on_delete' => $onDelete,
                'inverse' => $inverse,
            ];
        }

        foreach ($defaults as $names) {
            if (count($names) > 1) {
                foreach ($names as $name) {
                    $relations[$name]['inverse'] = "{$type}.{$name}";
                    $relations[$name]['inverse_clash'] = true;
                }
            }
        }

        return $relations;
    }

    /**
     * The fields copied into every index entry: relation fields and fields with `index: true`, in form order.
     *
     * @param array<string,array> $fields Flattened data fields, see {@see flattenFields()}.
     * @return string[]
     */
    public static function deriveIndexFields(array $fields): array
    {
        $list = [];
        foreach ($fields as $name => $field) {
            if (($field['type'] ?? null) === 'relation' || ($field['index'] ?? false) === true) {
                $list[] = (string)$name;
            }
        }

        return $list;
    }

    /**
     * Add the index fields to the storage config. The string shorthand becomes `{ options: { folder: <string> } }`,
     * which picks the same storage. File and folder storages also get `indexed: true` and their own index file,
     * unless the blueprint sets them; `SimpleStorage` keeps the values with the cached index entries instead.
     *
     * @param string $type
     * @param mixed $storage
     * @param string[] $indexFields
     * @return mixed
     */
    protected static function withIndexFields(string $type, $storage, array $indexFields)
    {
        if (is_string($storage)) {
            $storage = ['options' => ['folder' => $storage]];
        }
        if (!is_array($storage)) {
            return $storage;
        }

        $options = is_array($storage['options'] ?? null) ? $storage['options'] : [];
        $explicit = is_array($options['index_fields'] ?? null) ? array_values($options['index_fields']) : [];
        $options['index_fields'] = array_values(array_unique(array_merge($explicit, $indexFields)));

        $class = $storage['class'] ?? SimpleStorage::class;
        if (is_string($class) && is_a($class, FolderStorage::class, true)) {
            if (!array_key_exists('indexed', $options)) {
                $options['indexed'] = true;
            }
            if (!isset($options['index_file'])) {
                // The type names the index file, so it may only hold characters that are safe in a file name.
                if (!preg_match(static::TYPE_NAME_REGEX, $type)) {
                    throw new InvalidArgumentException(sprintf('Flex type "%s" has index fields, so its name builds the index file name: use lowercase letters, digits, "-" and "_" only', $type));
                }
                $options['index_file'] = "user-data://flex/indexes/{$type}.json";
            }
        }
        if (isset($options['index_file']) && (!is_string($options['index_file']) || !AbstractFilesystemStorage::isAllowedIndexFile($options['index_file']))) {
            throw new InvalidArgumentException(sprintf('Storage option `index_file` of flex type "%s" must be a user-data:// path without `..`', $type));
        }

        $storage['options'] = $options;

        return $storage;
    }

    /**
     * Whether the blueprint gets the generated `flex.<type>` permission group. Only a short-form blueprint does: one
     * without a `config.admin` block and without `config.data.storage`. One that declares its admin config keeps
     * exactly the permissions it declares, and a full blueprint that spells out its storage keeps the generic
     * `admin.flex-object.*` rules it has always used, so Flex Objects 1.4 still finds no permission group on it.
     *
     * @param array $blueprint
     * @return bool
     */
    public static function derivesPermissions(array $blueprint): bool
    {
        $config = $blueprint['config'] ?? null;
        if (!is_array($config)) {
            return true;
        }

        return (!array_key_exists('admin', $config) || $config['admin'] === null)
            && (!is_array($config['data'] ?? null) || ($config['data']['storage'] ?? null) === null);
    }

    /**
     * Flatten form fields into data fields, in form order, keyed by their data name.
     *
     * Containers (tabs, sections, columns...) are walked, display-only fields are skipped, and a child name that
     * starts with a dot is appended to its parent's name (`header` + `.title` = `header.title`), the same way the
     * blueprint schema names them. Form-only fields (names starting with `_`) and fields with `input@: false`
     * are skipped. A `security@` (or `@security`) on a section, tab or any other field with children applies to
     * everything inside it, so the children carry it too.
     *
     * @param array $fields
     * @param string $parent
     * @param mixed $security The `security@` of the enclosing field, if any.
     * @return array<string,array>
     */
    public static function flattenFields(array $fields, string $parent = '', $security = null): array
    {
        $list = [];
        foreach ($fields as $key => $field) {
            if (!is_array($field) || !is_string($key) || $key === '') {
                continue;
            }

            $name = $key[0] === '.' ? ($parent !== '' ? $parent . $key : ltrim($key, '.')) : $key;
            $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';
            $children = isset($field['fields']) && is_array($field['fields']) ? $field['fields'] : null;
            $guard = $field['security@'] ?? $field['@security'] ?? $security;
            if ($guard !== null && !static::isGuarded($field)) {
                $field['security@'] = $guard;
            }

            if (in_array($type, static::CONTAINER_TYPES, true)) {
                if ($children !== null) {
                    $list += static::flattenFields($children, $name, $guard);
                }
                continue;
            }

            if (in_array($type, static::DISPLAY_TYPES, true)) {
                continue;
            }

            $isData = $name[0] !== '_' && !(array_key_exists('input@', $field) && !$field['input@']);
            if ($isData) {
                $field['type'] = $type;
                $field['name'] = $name;
                $list[$name] = $field;
            }

            // A list stores its children inside its own value. Any other field with children is walked as well.
            if ($children !== null && $type !== 'list') {
                $list += static::flattenFields($children, $name, $guard);
            }
        }

        return $list;
    }

    /**
     * Whether a field has a `security@` rule, in either spelling.
     *
     * @param array $field
     * @return bool
     */
    public static function isGuarded(array $field): bool
    {
        return array_key_exists('security@', $field) || array_key_exists('@security', $field);
    }

    /**
     * Normalise a Font Awesome icon name: `book` becomes `fa-book`, `fa-book` and `fas fa-book` stay as they are.
     *
     * @param mixed $icon
     * @return string|null
     */
    public static function normalizeIcon($icon): ?string
    {
        if (!is_string($icon) || ($icon = trim($icon)) === '') {
            return null;
        }

        if (str_starts_with($icon, 'fa-') || str_contains($icon, ' ')) {
            return $icon;
        }

        return 'fa-' . $icon;
    }

    /**
     * @param array<string,array> $fields
     * @return array<string,array|null>
     */
    protected static function deriveListFields(array $fields): array
    {
        $columns = [];
        $hinted = false;
        foreach ($fields as $name => $field) {
            $hint = $field['list'] ?? null;
            if ($hint === null || $hint === false) {
                continue;
            }

            $hinted = true;
            $column = [];
            if ($hint === 'link') {
                $column['link'] = 'edit';
            } elseif (is_array($hint)) {
                if (isset($hint['width'])) {
                    $column['width'] = $hint['width'];
                }
                if (!empty($hint['link'])) {
                    $column['link'] = is_string($hint['link']) ? $hint['link'] : 'edit';
                }
                if (isset($hint['label'])) {
                    // A column label is rendered from a field definition of its own, so it carries the field type too.
                    if (isset($field['type'])) {
                        $column['field']['type'] = $field['type'];
                    }
                    $column['field']['label'] = $hint['label'];
                }
            }

            $columns[$name] = $column ?: null;
        }

        if (!$hinted) {
            foreach ($fields as $name => $field) {
                // A field guarded with `security@` is not for every user, so it is never a default column.
                if (in_array($field['type'], static::NON_LIST_TYPES, true) || static::isGuarded($field)) {
                    continue;
                }
                $columns[$name] = null;
                if (count($columns) >= 4) {
                    break;
                }
            }
        }

        // Every list needs a way into the edit screen: link the first text-like column if nothing is linked yet.
        foreach ($columns as $column) {
            if (!empty($column['link'])) {
                return $columns;
            }
        }
        foreach ($columns as $name => $column) {
            if (in_array($fields[$name]['type'] ?? 'text', static::TITLE_TYPES, true)) {
                $columns[$name] = ['link' => 'edit'] + (array)$column;
                break;
            }
        }

        return $columns;
    }

    /**
     * Search fields: the ones hinted with `search: true`, else the list columns that link to the editor, else the
     * text-like list columns. A password, a 2FA secret or a field guarded with `security@` (its own or one from the
     * section, tab or fieldset around it) is never searched, since a search would tell who may not read it what it
     * holds.
     *
     * @param array<string,array> $fields
     * @param array $listFields
     * @return string[]
     */
    protected static function deriveSearchFields(array $fields, array $listFields): array
    {
        $searchable = static function (string $name, ?string $type = null) use ($fields): bool {
            $field = $fields[$name] ?? [];
            $type ??= $field['type'] ?? null;

            return !in_array($type, ['password', '2fa_secret'], true) && !static::isGuarded($field);
        };

        $search = [];
        foreach ($fields as $name => $field) {
            if (($field['search'] ?? false) === true && $searchable((string)$name)) {
                $search[] = (string)$name;
            }
        }
        if ($search) {
            return $search;
        }

        // The fallback FlexDirectory::getSearchProperties() has always used: list columns that link to the editor.
        foreach ($listFields as $name => $column) {
            if (is_array($column) && !empty($column['link']) && $searchable((string)$name, $column['field']['type'] ?? null)) {
                $search[] = (string)$name;
            }
        }
        if ($search) {
            return $search;
        }

        foreach ($listFields as $name => $column) {
            $type = $column['field']['type'] ?? $fields[$name]['type'] ?? null;
            if (in_array($type, static::SEARCH_TYPES, true) && $searchable((string)$name, $type)) {
                $search[] = (string)$name;
            }
        }

        return $search;
    }

    /**
     * First text-like field with a plain (undotted) name, for the edit screen heading. Admin2 renders only
     * `{{ object.<name> }}` placeholders, so a dotted name would show up as literal text.
     *
     * @param array<string,array> $fields
     * @return string|null
     */
    protected static function firstTitleField(array $fields): ?string
    {
        foreach ($fields as $name => $field) {
            if (in_array($field['type'], static::TITLE_TYPES, true) && preg_match('/^\w+$/', (string)$name)) {
                return (string)$name;
            }
        }

        return null;
    }
}
