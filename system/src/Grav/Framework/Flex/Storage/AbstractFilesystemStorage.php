<?php

declare(strict_types=1);

/**
 * @package    Grav\Framework\Flex
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Framework\Flex\Storage;

use Grav\Common\File\CompiledJsonFile;
use Grav\Common\File\CompiledMarkdownFile;
use Grav\Common\File\CompiledYamlFile;
use Grav\Common\Grav;
use Grav\Framework\File\Formatter\JsonFormatter;
use Grav\Framework\File\Formatter\MarkdownFormatter;
use Grav\Framework\File\Formatter\YamlFormatter;
use Grav\Framework\File\Interfaces\FileFormatterInterface;
use Grav\Framework\Flex\Interfaces\FlexStorageInterface;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use RuntimeException;
use function in_array;
use function is_array;
use function strlen;

/**
 * Class AbstractFilesystemStorage
 * @package Grav\Framework\Flex\Storage
 */
abstract class AbstractFilesystemStorage implements FlexStorageInterface
{
    /** @var FileFormatterInterface */
    protected $dataFormatter;
    /** @var string */
    protected $keyField = 'storage_key';
    /** @var int */
    protected $keyLen = 32;
    /** @var bool */
    protected $caseSensitive = true;
    /** @var string[] Fields copied into every index entry (option `index_fields`). */
    protected $indexFields = [];
    /** @var string|null Index file of a directory with index fields (option `index_file`). */
    protected $indexFile;
    /** @var array<string,bool> Relation fields among the index fields: `[field => multiple]` (option `index_relations`). */
    protected $indexRelations = [];

    /**
     * @return bool
     */
    public function isIndexed(): bool
    {
        return false;
    }

    /**
     * Fields whose values are copied into every index entry: the directory's relation fields and fields with
     * `index: true`, as dotted names.
     *
     * @return string[]
     */
    public function getIndexFields(): array
    {
        return $this->indexFields;
    }

    /**
     * Relation fields among the index fields, `[field => multiple]`: their values are stored as keys (strings), see
     * {@see \Grav\Framework\Flex\FlexRelation::indexValue()}. The directory passes them to its storage.
     *
     * @return array<string,bool>
     */
    public function getIndexRelations(): array
    {
        return $this->indexRelations;
    }

    /**
     * Index file for a directory with index fields (a stream path such as `user-data://flex/indexes/books.json`),
     * or null to use the default.
     *
     * @return string|null
     */
    public function getIndexFilePath(): ?string
    {
        return $this->indexFile;
    }

    /**
     * Whether a path may be used as an index file: only a `user-data://` stream path without `..` segments. The
     * index file is written whenever the index changes, so it must never point outside the data folder.
     *
     * @param string $path
     * @return bool
     */
    public static function isAllowedIndexFile(string $path): bool
    {
        if (!str_starts_with($path, 'user-data://') || str_contains($path, "\0")) {
            return false;
        }

        $relative = substr($path, strlen('user-data://'));
        $segments = preg_split('#[/\\\\]+#', $relative) ?: [];

        return $relative !== '' && !in_array('..', $segments, true) && !str_ends_with($relative, '/');
    }

    /**
     * @param array $options
     * @return void
     * @throws \InvalidArgumentException When `index_file` is not a `user-data://` path, or has `..` segments.
     */
    protected function initIndexOptions(array $options): void
    {
        $fields = $options['index_fields'] ?? [];
        $this->indexFields = is_array($fields) ? array_values(array_unique(array_filter(array_map('strval', array_filter($fields, 'is_scalar')), static fn(string $name): bool => $name !== ''))) : [];
        $file = $options['index_file'] ?? null;
        $this->indexFile = is_string($file) && $file !== '' ? $file : null;
        if (null !== $this->indexFile && !static::isAllowedIndexFile($this->indexFile)) {
            throw new \InvalidArgumentException(sprintf('Storage option `index_file: %s` must be a user-data:// path without `..`', $this->indexFile));
        }
        $relations = $options['index_relations'] ?? [];
        $this->indexRelations = [];
        if (is_array($relations)) {
            foreach ($relations as $field => $multiple) {
                if (in_array((string)$field, $this->indexFields, true)) {
                    $this->indexRelations[(string)$field] = (bool)$multiple;
                }
            }
        }
    }

    /**
     * {@inheritdoc}
     * @see FlexStorageInterface::hasKeys()
     */
    public function hasKeys(array $keys): array
    {
        $list = [];
        foreach ($keys as $key) {
            $list[$key] = $this->hasKey((string)$key);
        }

        return $list;
    }

    /**
     * {@inheritDoc}
     * @see FlexStorageInterface::getKeyField()
     */
    public function getKeyField(): string
    {
        return $this->keyField;
    }

    /**
     * @param array $keys
     * @param bool $includeParams
     * @return string
     */
    public function buildStorageKey(array $keys, bool $includeParams = true): string
    {
        $key = $keys['key'] ?? '';
        $params = $includeParams ? $this->buildStorageKeyParams($keys) : '';

        return $params ? "{$key}|{$params}" : $key;
    }

    /**
     * @param array $keys
     * @return string
     */
    public function buildStorageKeyParams(array $keys): string
    {
        return '';
    }

    /**
     * @param array $row
     * @return array
     */
    public function extractKeysFromRow(array $row): array
    {
        return [
            'key' => $this->normalizeKey($row[$this->keyField] ?? '')
        ];
    }

    /**
     * @param string $key
     * @return array
     */
    public function extractKeysFromStorageKey(string $key): array
    {
        return [
            'key' => $key
        ];
    }

    /**
     * @param string|array $formatter
     * @return void
     */
    protected function initDataFormatter($formatter): void
    {
        // Initialize formatter.
        if (!is_array($formatter)) {
            $formatter = ['class' => $formatter];
        }
        $formatterClassName = $formatter['class'] ?? JsonFormatter::class;
        $formatterOptions = $formatter['options'] ?? [];

        if (!is_a($formatterClassName, FileFormatterInterface::class, true)) {
            throw new \InvalidArgumentException('Bad Data Formatter');
        }

        $this->dataFormatter = new $formatterClassName($formatterOptions);
    }

    /**
     * @param string $filename
     * @return string|null
     */
    protected function detectDataFormatter(string $filename): ?string
    {
        if (preg_match('|(\.[a-z0-9]*)$|ui', $filename, $matches)) {
            switch ($matches[1]) {
                case '.json':
                    return JsonFormatter::class;
                case '.yaml':
                    return YamlFormatter::class;
                case '.md':
                    return MarkdownFormatter::class;
            }
        }

        return null;
    }

    /**
     * @param string $filename
     * @return CompiledJsonFile|CompiledYamlFile|CompiledMarkdownFile
     */
    protected function getFile(string $filename)
    {
        $filename = $this->resolvePath($filename);

        // TODO: start using the new file classes.
        $file = match ($this->dataFormatter->getDefaultFileExtension()) {
            '.json' => CompiledJsonFile::instance($filename),
            '.yaml' => CompiledYamlFile::instance($filename),
            '.md' => CompiledMarkdownFile::instance($filename),
            default => throw new RuntimeException('Unknown extension type ' . $this->dataFormatter->getDefaultFileExtension()),
        };

        return $file;
    }

    /**
     * @param string $path
     * @return string
     */
    protected function resolvePath(string $path): string
    {
        /** @var UniformResourceLocator $locator */
        $locator = Grav::instance()['locator'];

        if (!$locator->isStream($path)) {
            return GRAV_ROOT . "/{$path}";
        }

        return $locator->getResource($path);
    }

    /**
     * Generates a random, unique key for the row.
     *
     * @return string
     */
    protected function generateKey(): string
    {
        return substr(hash('sha256', random_bytes($this->keyLen)), 0, $this->keyLen);
    }

    /**
     * @param string $key
     * @return string
     */
    public function normalizeKey(string $key): string
    {
        if ($this->caseSensitive === true) {
            return $key;
        }

        return mb_strtolower($key);
    }

    /**
     * Checks if a key is valid.
     *
     * @param  string $key
     * @return bool
     */
    protected function validateKey(string $key): bool
    {
        // Key must not be empty
        if (!$key) {
            return false;
        }

        // Key must not contain filesystem-dangerous characters: \ / ? * : ; { } or newlines
        if (!preg_match('/^[^\\/?*:;{}\\\\\\n]+$/u', $key)) {
            return false;
        }

        // Key must not contain path traversal sequences (..)
        if (str_contains($key, '..')) {
            return false;
        }

        // Key must not start with a dot (hidden files)
        if (str_starts_with($key, '.')) {
            return false;
        }

        return true;
    }

    /**
     * Validates a key and throws an exception if invalid.
     *
     * @param string $key
     * @throws \InvalidArgumentException
     */
    public function assertValidKey(string $key): void
    {
        if (!$this->validateKey($key)) {
            throw new \InvalidArgumentException(sprintf('Invalid storage key: "%s"', $key));
        }
    }
}
