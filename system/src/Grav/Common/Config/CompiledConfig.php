<?php

/**
 * @package    Grav\Common\Config
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Config;

use Grav\Common\Data\Blueprint;
use Grav\Common\Data\BlueprintSchema;
use Grav\Common\File\YamlFallback;
use Grav\Common\Grav;
use Grav\Framework\File\Formatter\YamlFormatter;
use RocketTheme\Toolbox\File\YamlFile;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use function array_keys;
use function array_slice;
use function count;
use function function_exists;
use function is_array;
use function is_callable;

/**
 * Class CompiledConfig
 * @package Grav\Common\Config
 */
class CompiledConfig extends CompiledBase
{
    /** @var callable  Blueprints loader. */
    protected $callable;

    /** @var bool */
    protected $withDefaults = false;

    /** @var bool Load only the blueprints for config sections that actually merge overlapping arrays. */
    protected $scopedBlueprints = false;

    /** @var array<string,BlueprintSchema> Per-section schemas cached during a single loadFiles() rebuild. */
    protected $sectionBlueprints = [];

    /**
     * CompiledConfig constructor.
     * @param string $cacheFolder
     * @param array $files
     * @param string $path
     */
    public function __construct($cacheFolder, array $files, $path)
    {
        parent::__construct($cacheFolder, $files, $path);

        $this->version = 1;
    }

    /**
     * Set blueprints for the configuration.
     *
     * @param callable $blueprints
     * @return $this
     */
    public function setBlueprints(callable $blueprints)
    {
        $this->callable = $blueprints;

        return $this;
    }

    /**
     * Allow loadFiles() to resolve only the blueprint files for sections that actually
     * merge overlapping arrays, instead of compiling every plugin/theme blueprint up front.
     *
     * @param bool $scoped
     * @return $this
     */
    public function setScopedBlueprints(bool $scoped = true)
    {
        $this->scopedBlueprints = $scoped;

        return $this;
    }

    /**
     * @param bool $withDefaults
     * @return mixed
     */
    public function load($withDefaults = false)
    {
        $this->withDefaults = $withDefaults;

        return parent::load();
    }

    /**
     * Create configuration object.
     *
     * @param  array  $data
     * @return void
     */
    protected function createObject(array $data = [])
    {
        if ($this->withDefaults && empty($data) && is_callable($this->callable)) {
            $blueprints = $this->callable;
            $data = $blueprints()->getDefaults();
        }

        $this->object = new Config($data, $this->callable);
    }

    /**
     * Finalize configuration object.
     *
     * @return void
     */
    protected function finalizeObject()
    {
        $this->sectionBlueprints = [];
        $this->object->checksum($this->checksum());
        $this->object->timestamp($this->timestamp());
    }

    /**
     * Function gets called when cached configuration is saved.
     *
     * @return void
     */
    public function modified()
    {
        $this->object->modified(true);
    }

    /**
     * Load single configuration file and append it to the correct position.
     *
     * @param  string  $name  Name of the position.
     * @param  string  $filename  File to be loaded.
     * @return void
     */
    protected function loadFile($name, $filename)
    {
        // Config files are compiled into master-{env}.php, so skip writing a separate
        // cache/compiled/files/*.yaml.php for every config file on a cold rebuild.
        $file = YamlFile::instance($filename);
        if (function_exists('yaml_parse') && $file->setting('native', true)
            && YamlFormatter::hasBooleanLikeKey((string)$file->raw())) {
            $file->settings(['native' => false]);
        }
        // The first load runs with the compatibility parser on. Config::reload() runs with strict
        // YAML, where a file only the compatibility parser accepts must still load.
        $content = YamlFallback::content($file);
        $file->free();

        if ($this->scopedBlueprints && !$this->withDefaults) {
            $old = $this->object->get($name, null, '/');
            if (is_array($old)) {
                $needsBlueprint = false;
                foreach ($content as $k => $v) {
                    if (is_array($v) && isset($old[$k]) && is_array($old[$k])
                        && !self::mergeEqualsReplacement($old[$k], $v)
                    ) {
                        $needsBlueprint = true;
                        break;
                    }
                }
                if (!$needsBlueprint) {
                    $this->object->set($name, array_replace($old, $content), '/');

                    return;
                }

                $schema = $this->getSectionBlueprint((string)$name);
                if ($schema !== null) {
                    $this->object->set($name, $schema->mergeData($old, $content, $name, '/'), '/');

                    return;
                }
            }
        }

        $this->object->join($name, $content, '/');
    }

    /**
     * Build a BlueprintSchema containing only the blueprint files for a single config section.
     *
     * @param string $name
     * @return BlueprintSchema|null
     */
    protected function getSectionBlueprint(string $name): ?BlueprintSchema
    {
        if (isset($this->sectionBlueprints[$name])) {
            return $this->sectionBlueprints[$name];
        }

        $grav = Grav::instance();
        if ($grav->initialized('blueprints')) {
            return null;
        }
        if (!$grav->initialized('locator')) {
            return null;
        }

        /** @var UniformResourceLocator $locator */
        $locator = $grav['locator'];
        $bpFiles = $locator->findResources("blueprints://config/{$name}.yaml");

        if (str_starts_with($name, 'plugins/') && substr_count($name, '/') === 1) {
            $plugin = substr($name, 8);
            $bpFiles = array_merge($bpFiles, $locator->findResources("plugins://{$plugin}/blueprints.yaml"));
        } elseif (str_starts_with($name, 'themes/') && substr_count($name, '/') === 1) {
            $theme = substr($name, 7);
            $bpFiles = array_merge($bpFiles, $locator->findResources("themes://{$theme}/blueprints.yaml"));
        }

        $types = $grav->initialized('plugins') ? ($grav['plugins']->formFieldTypes ?: []) : [];
        $schema = (new BlueprintSchema())->setTypes($types);

        if ($bpFiles) {
            $blueprint = (new Blueprint($bpFiles))->setUseCompiledCache(false);
            $schema->embed($name, $blueprint->load()->toArray(), '/', true);
        }

        return $this->sectionBlueprints[$name] = $schema;
    }

    /**
     * Check whether BlueprintSchema::mergeArrays($old, $new, $rules) is guaranteed to
     * return a result identical (===) to $new regardless of what blueprint rules exist.
     *
     * mergeArrays() starts from $old and overwrites keys from $new in $new's order,
     * recursing only when both sides are arrays and the blueprint marks a container.
     * If $old's keys are an exact prefix of $new's keys and every overlapping sub-array
     * also satisfies this property, both recursion and replacement produce $new verbatim.
     *
     * @param array $old
     * @param array $new
     * @return bool
     */
    private static function mergeEqualsReplacement(array $old, array $new): bool
    {
        if ($old === $new || $old === []) {
            return true;
        }

        $oldCount = count($old);
        if (count($new) < $oldCount) {
            return false;
        }

        if (array_slice(array_keys($new), 0, $oldCount) !== array_keys($old)) {
            return false;
        }

        foreach ($old as $k => $oldVal) {
            $newVal = $new[$k];
            if (is_array($oldVal) && is_array($newVal) && !self::mergeEqualsReplacement($oldVal, $newVal)) {
                return false;
            }
        }

        return true;
    }
}
