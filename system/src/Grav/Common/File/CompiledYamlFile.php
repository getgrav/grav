<?php

/**
 * @package    Grav\Common\File
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\File;

use Grav\Framework\File\Formatter\YamlFormatter;
use RocketTheme\Toolbox\File\YamlFile;
use Symfony\Component\Yaml\Exception\ParseException;

/**
 * Class CompiledYamlFile
 * @package Grav\Common\File
 */
class CompiledYamlFile extends YamlFile
{
    use CompiledFile;

    /**
     * Check contents and make sure it is in correct format.
     *
     * The toolbox encoder writes a `<<` key quoted, but the decoders still read it as the
     * merge key, so the file would load differently from how it was saved. The same goes
     * for a binary string which the encoder writes in flow style.
     *
     * @param mixed $var
     * @return array
     */
    protected function check($var)
    {
        $var = parent::check($var);

        YamlFormatter::assertNoMergeKeys($var);
        // Same inline level as in YamlFile::encode().
        YamlFormatter::assertNoInlineBinary($var, (int)$this->setting('inline', 5));

        return $var;
    }

    /**
     * Decode RAW string into contents.
     *
     * A file with a plain `y:`, `yes:`, `on:` or `off:` key (or `n:`, `no:`) is parsed by Symfony, because
     * libyaml reads those keys as booleans. Configuration, blueprints and languages then get the same keys with
     * or without the yaml extension. See YamlFormatter::hasBooleanLikeKey().
     *
     * With strict YAML (`system.strict_mode.yaml_compat` off), a file the strict parser rejects is read with the
     * compatibility parser and listed for the admin, see YamlFallback. It fails as before when that parser
     * rejects it too.
     *
     * @param string $var
     * @return array
     */
    protected function decode($var)
    {
        try {
            if (function_exists('yaml_parse') && $this->setting('native', true)
                && YamlFormatter::hasBooleanLikeKey((string)$var)) {
                $settings = $this->settings;
                $this->settings = ['native' => false] + $settings;
                try {
                    return parent::decode($var);
                } finally {
                    $this->settings = $settings;
                }
            }

            return parent::decode($var);
        } catch (ParseException $e) {
            // With `compat` on, the toolbox has already tried the compatibility parser.
            if ($this->setting('compat', true)) {
                throw $e;
            }

            return YamlFallback::decode((string)$this->filename, (string)$var, $e);
        }
    }
}
