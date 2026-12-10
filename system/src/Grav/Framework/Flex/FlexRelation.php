<?php

declare(strict_types=1);

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex;

use JsonSerializable;
use function array_key_exists;
use function in_array;
use function is_array;
use function is_scalar;
use function is_string;

/**
 * One relation field of a Flex directory: the objects of `sourceType` store the key (or keys) of `targetType`
 * objects in `field`.
 *
 * Built from the `config.relationships` entries that have a `field` (the normaliser adds one for every
 * `type: relation` field); entries without one (account media and avatar) are not relations between directories.
 */
final readonly class FlexRelation implements JsonSerializable
{
    /**
     * @param string $name Relation name: the key of the `config.relationships` entry (the dotted field name).
     * @param string $sourceType Type of the objects holding the field.
     * @param string $field Dotted name of the field holding the keys.
     * @param string $targetType Type the keys point at.
     * @param bool $multiple True when the field holds a list of keys.
     * @param string $onDelete `restrict`, `nullify` or `cascade`: what deleting a target does to the source objects.
     * @param string|null $inverse Name of the reverse relation on the target, null when hidden (`inverse: false`).
     */
    public function __construct(
        public string $name,
        public string $sourceType,
        public string $field,
        public string $targetType,
        public bool $multiple,
        public string $onDelete,
        public ?string $inverse,
    ) {
    }

    /**
     * @param string $sourceType
     * @param string $name
     * @param mixed $config A `config.relationships` entry.
     * @return self|null Null when the entry is not a relation between directories.
     */
    public static function fromConfig(string $sourceType, string $name, $config): ?self
    {
        if (!is_array($config)) {
            return null;
        }

        $field = $config['field'] ?? null;
        $target = $config['type'] ?? null;
        if (!is_string($field) || $field === '' || !is_string($target) || $target === '') {
            return null;
        }

        $onDelete = $config['on_delete'] ?? 'restrict';
        if (!in_array($onDelete, FlexDirectoryConfig::ON_DELETE, true)) {
            $onDelete = 'restrict';
        }

        $inverse = array_key_exists('inverse', $config) ? $config['inverse'] : $sourceType;
        if ($inverse === false || $inverse === null || $inverse === '') {
            $inverse = null;
        } elseif (!is_string($inverse)) {
            $inverse = $sourceType;
        }

        return new self($name, $sourceType, $field, $target, ($config['cardinality'] ?? 'to-one') === 'to-many', $onDelete, $inverse);
    }

    /**
     * Keys held by a stored field value, in stored order: a string (or number) for a single relation, a list for a
     * multiple one. A comma-separated string is split into a list for a multiple relation, so values from before the
     * field was a relation still work. Empty and duplicate keys are left out.
     *
     * @param mixed $value
     * @param bool $multiple
     * @return string[]
     */
    public static function keysFromValue($value, bool $multiple): array
    {
        if ($value === null || $value === '' || is_bool($value)) {
            return [];
        }

        if (is_scalar($value)) {
            $value = $multiple && is_string($value) ? explode(',', $value) : [$value];
        } elseif (!is_array($value)) {
            return [];
        }

        $keys = [];
        foreach ($value as $item) {
            if (!is_scalar($item) || is_bool($item)) {
                continue;
            }
            $item = trim((string)$item);
            if ($item !== '') {
                $keys[$item] = $item;
            }
            if (!$multiple && $keys) {
                break;
            }
        }

        return array_values($keys);
    }

    /**
     * The value of a relation field as index entries and filters compare it: the key as a string for a single
     * relation, the list of keys for a multiple one, null when the field holds no key. Built from
     * {@see keysFromValue()}, so filters, backlinks and delete plans find exactly the objects `related()` resolves.
     *
     * @param mixed $value
     * @param bool $multiple
     * @return string|string[]|null
     */
    public static function indexValue($value, bool $multiple)
    {
        $keys = static::keysFromValue($value, $multiple);
        if (!$keys) {
            return null;
        }

        return $multiple ? $keys : $keys[0];
    }

    /**
     * @return array{name:string,source:string,field:string,target:string,multiple:bool,on_delete:string,inverse:string|null}
     */
    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name,
            'source' => $this->sourceType,
            'field' => $this->field,
            'target' => $this->targetType,
            'multiple' => $this->multiple,
            'on_delete' => $this->onDelete,
            'inverse' => $this->inverse,
        ];
    }
}
