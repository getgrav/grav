<?php

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex;

use Grav\Framework\File\Formatter\YamlFormatter;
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
 * keys (`icon`, `label`, `export`) and field hints (`list`, `search`, `filter`,
 * `index`) on the fields in `form.fields`. Fields of `type: relation` add their
 * `config.relationships` entries and, with `index: true` fields, the index fields
 * of the storage.
 *
 * Pure functions only: no Grav instance, no file access.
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

    /**
     * Expand a blueprint into its full `config` array.
     *
     * @param string $type Flex type (directory name).
     * @param array $blueprint The whole blueprint: `title`, `description`, `icon`, `label`, `export`, `config`
     *                         and `form.fields` are read, everything else is ignored.
     * @param bool|null $derivePermissions Whether to add the generated `flex.<type>` group; null decides from the
     *                                     blueprint with {@see derivesPermissions()}.
     * @return array The `config` array with every missing default filled in.
     */
    public static function normalize(string $type, array $blueprint, ?bool $derivePermissions = null): array
    {
        $config = is_array($blueprint['config'] ?? null) ? $blueprint['config'] : [];
        $derivePermissions ??= static::derivesPermissions($blueprint);

        $title = is_string($blueprint['title'] ?? null) && $blueprint['title'] !== '' ? $blueprint['title'] : ucfirst($type);
        $fields = static::flattenFields(is_array($blueprint['form']['fields'] ?? null) ? $blueprint['form']['fields'] : []);

        // Storage: the string shorthand picks SimpleStorage with the formatter from the file extension.
        if (!isset($config['data']['storage'])) {
            $config['data']['storage'] = "user-data://flex-objects/{$type}.json";
        }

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

        return $config;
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
     * Whether the blueprint gets the generated `flex.<type>` permission group. Only a blueprint without any
     * `config.admin` block does: one that declares its admin config keeps exactly the permissions it declares.
     *
     * @param array $blueprint
     * @return bool
     */
    public static function derivesPermissions(array $blueprint): bool
    {
        $config = $blueprint['config'] ?? null;

        return !is_array($config) || !array_key_exists('admin', $config) || $config['admin'] === null;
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
