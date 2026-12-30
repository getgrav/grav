<?php

/**
 * @package    Grav\Common\Twig
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Twig\Extension;

use CallbackFilterIterator;
use Cron\CronExpression;
use Grav\Common\Config\Config;
use Grav\Common\Data\Data;
use Grav\Common\Debugger;
use Grav\Common\Grav;
use Grav\Common\Inflector;
use Grav\Common\Language\Language;
use Grav\Common\Page\Collection;
use Grav\Common\Page\Header;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Page\Markdown\MarkdownOutput;
use Grav\Common\Page\Media;
use Grav\Common\Page\Medium\GlobalMedia;
use Grav\Common\Scheduler\Cron;
use Grav\Common\Security;
use Grav\Common\Twig\TokenParser\TwigTokenParserCache;
use Grav\Common\Twig\TokenParser\TwigTokenParserLink;
use Grav\Common\Twig\TokenParser\TwigTokenParserRender;
use Grav\Common\Twig\TokenParser\TwigTokenParserScript;
use Grav\Common\Twig\TokenParser\TwigTokenParserStyle;
use Grav\Common\Twig\TokenParser\TwigTokenParserSwitch;
use Grav\Common\Twig\TokenParser\TwigTokenParserThrow;
use Grav\Common\Twig\TokenParser\TwigTokenParserTryCatch;
use Grav\Common\Twig\TokenParser\TwigTokenParserMarkdown;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Common\Utils;
use Grav\Common\Yaml;
use Grav\Common\Helpers\Base32;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use Grav\Framework\Psr7\Response;
use Iterator;
use JsonSerializable;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;
use Throwable;
use Traversable;
use Grav\Common\Twig\Sandbox\GravSecurityPolicy;
use Grav\Common\Twig\Sandbox\PageWriteGuard;
use Grav\Common\Twig\Sandbox\SandboxConfig;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use Twig\Environment;
use Twig\Error\RuntimeError;
use Twig\Extension\AbstractExtension;
use Twig\Extension\CoreExtension;
use Twig\Extension\GlobalsInterface;
use Twig\Extension\SandboxExtension;
use Twig\Markup;
use Twig\Sandbox\SecurityNotAllowedFilterError;
use Twig\TwigFilter;
use Twig\TwigFunction;
use function array_slice;
use function count;
use function func_get_args;
use function func_num_args;
use function get_class;
use function gettype;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_object;
use function is_scalar;
use function is_string;
use function strlen;

/**
 * Class GravExtension
 * @package Grav\Common\Twig\Extension
 */
class GravExtension extends AbstractExtension implements GlobalsInterface
{
    /** @var Grav */
    protected $grav;
    /** @var Debugger|null */
    protected $debugger;
    /** @var Config */
    protected $config;

    /**
     * GravExtension constructor.
     */
    public function __construct()
    {
        $this->grav     = Grav::instance();
        $this->debugger = $this->grav['debugger'] ?? null;
        $this->config   = $this->grav['config'];
    }

    /**
     * Register some standard globals
     *
     * @return array
     */
    public function getGlobals(): array
    {
        return [
            'grav' => $this->grav,
        ];
    }

    /**
     * @return array{}
     */
    public function getSandboxSignatureEntries(): array
    {
        return [];
    }

    /**
     * Return a list of all filters.
     *
     * @return array
     */
    public function getFilters(): array
    {
        return [
            new TwigFilter('*ize', $this->inflectorFilter(...)),
            new TwigFilter('absolute_url', $this->absoluteUrlFilter(...)),
            new TwigFilter('html_to_markdown', $this->htmlToMarkdownFilter(...)),
            new TwigFilter('contains', $this->containsFilter(...)),
            new TwigFilter('chunk_split', $this->chunkSplitFilter(...)),
            new TwigFilter('nicenumber', $this->niceNumberFunc(...)),
            new TwigFilter('nicefilesize', $this->niceFilesizeFunc(...)),
            new TwigFilter('nicetime', $this->nicetimeFunc(...)),
            new TwigFilter('defined', $this->definedDefaultFilter(...)),
            new TwigFilter('ends_with', $this->endsWithFilter(...)),
            new TwigFilter('fieldName', $this->fieldNameFilter(...)),
            new TwigFilter('parent_field', $this->fieldParentFilter(...)),
            new TwigFilter('ksort', $this->ksortFilter(...)),
            new TwigFilter('ltrim', $this->ltrimFilter(...)),
            new TwigFilter('markdown', $this->markdownFunction(...), ['needs_context' => true, 'is_safe' => ['html']]),
            new TwigFilter('md5', $this->md5Filter(...)),
            new TwigFilter('base32_encode', $this->base32EncodeFilter(...)),
            new TwigFilter('base32_decode', $this->base32DecodeFilter(...)),
            new TwigFilter('base64_encode', $this->base64EncodeFilter(...)),
            new TwigFilter('base64_decode', $this->base64DecodeFilter(...)),
            new TwigFilter('randomize', $this->randomizeFilter(...)),
            new TwigFilter('modulus', $this->modulusFilter(...)),
            new TwigFilter('rtrim', $this->rtrimFilter(...)),
            new TwigFilter('pad', $this->padFilter(...)),
            new TwigFilter('regex_replace', $this->regexReplace(...)),
            new TwigFilter('safe_email', $this->safeEmailFilter(...), ['is_safe' => ['html']]),
            new TwigFilter('safe_truncate', Utils::safeTruncate(...)),
            new TwigFilter('safe_truncate_html', Utils::safeTruncateHTML(...)),
            new TwigFilter('sort_by_key', $this->sortByKeyGuarded(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
            new TwigFilter('starts_with', $this->startsWithFilter(...)),
            new TwigFilter('truncate', Utils::truncate(...)),
            new TwigFilter('truncate_html', Utils::truncateHTML(...)),
            new TwigFilter('wordcount', [$this, 'wordCountFilter']),
            new TwigFilter('json_decode', $this->jsonDecodeFilter(...)),
            new TwigFilter('array_unique', 'array_unique'),
            new TwigFilter('array_group_by', $this->arrayGroupByFilter(...), ['needs_is_sandboxed' => true]),
            new TwigFilter('basename', 'basename'),
            new TwigFilter('dirname', 'dirname'),
            new TwigFilter('print_r', $this->printRGuarded(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
            new TwigFilter('yaml_encode', $this->yamlEncodeGuarded(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
            // Overrides Twig core's `json_encode` filter so the sandbox guard
            // applies; the override wins because GravExtension is registered
            // after CoreExtension. (GHSA-mc5q-6hpj-rp7j)
            new TwigFilter('json_encode', $this->jsonEncodeGuarded(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
            new TwigFilter('yaml_decode', $this->yamlDecodeFilter(...)),
            new TwigFilter('nicecron', $this->niceCronFilter(...)),
            new TwigFilter('replace_last', $this->replaceLastFilter(...)),

            // Translations
            new TwigFilter('t', $this->translate(...), ['needs_environment' => true]),
            new TwigFilter('tl', $this->translateLanguage(...)),
            new TwigFilter('ta', $this->translateArray(...)),

            // Casting values
            new TwigFilter('string', $this->stringGuarded(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
            new TwigFilter('int', $this->intFilter(...), ['is_safe' => ['all']]),
            new TwigFilter('bool', $this->boolFilter(...)),
            new TwigFilter('float', $this->floatFilter(...), ['is_safe' => ['all']]),
            new TwigFilter('array', $this->arrayGuarded(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
            new TwigFilter('yaml', $this->yamlGuarded(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),

            // Object Types
            new TwigFilter('get_type', $this->getTypeFunc(...)),
            new TwigFilter('of_type', $this->ofTypeFunc(...)),

            // PHP methods
            new TwigFilter('count', 'count'),
            new TwigFilter('array_diff', 'array_diff'),

            // Security fixes
            new TwigFilter('filter', $this->filterFunc(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
            new TwigFilter('map', $this->mapFunc(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
            new TwigFilter('reduce', $this->reduceFunc(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
            new TwigFilter('find', $this->findFunc(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
            new TwigFilter('sort', $this->sortFunc(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
        ];
    }

    /**
     * Return a list of all functions.
     *
     * @return array
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('array', $this->arrayGuarded(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
            new TwigFunction('array_key_value', $this->arrayKeyValueFunc(...)),
            new TwigFunction('array_key_exists', 'array_key_exists'),
            new TwigFunction('array_unique', 'array_unique'),
            new TwigFunction('array_group_by', $this->arrayGroupByFilter(...), ['needs_is_sandboxed' => true]),
            new TwigFunction('array_intersect', $this->arrayIntersectFunc(...)),
            new TwigFunction('array_diff', 'array_diff'),
            new TwigFunction('authorize', $this->authorize(...)),
            new TwigFunction('debug', $this->dump(...), ['needs_context' => true, 'needs_environment' => true]),
            new TwigFunction('dump', $this->dump(...), ['needs_context' => true, 'needs_environment' => true]),
            new TwigFunction('vardump', $this->vardumpGuarded(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
            new TwigFunction('print_r', $this->printRGuarded(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
            new TwigFunction('http_response_code', 'http_response_code'),
            new TwigFunction('evaluate', $this->evaluateStringFunc(...), ['needs_context' => true]),
            new TwigFunction('evaluate_twig', $this->evaluateTwigFunc(...), ['needs_context' => true]),
            new TwigFunction('gist', $this->gistFunc(...)),
            new TwigFunction('markdown_output', $this->markdownOutputFunc(...)),
            new TwigFunction('markdown_frontmatter', $this->markdownFrontmatterFunc(...)),
            new TwigFunction('markdown_body', $this->markdownBodyFunc(...)),
            new TwigFunction('markdown_links', $this->markdownLinksFunc(...)),
            new TwigFunction('markdown_url', $this->markdownUrlFunc(...)),
            new TwigFunction('nonce_field', $this->nonceFieldFunc(...)),
            new TwigFunction('pathinfo', 'pathinfo'),
            new TwigFunction('parseurl', 'parse_url'),
            new TwigFunction('random_string', $this->randomStringFunc(...)),
            new TwigFunction('repeat', $this->repeatFunc(...)),
            new TwigFunction('regex_replace', $this->regexReplace(...)),
            new TwigFunction('regex_filter', $this->regexFilter(...)),
            new TwigFunction('regex_match', $this->regexMatch(...)),
            new TwigFunction('regex_split', $this->regexSplit(...)),
            new TwigFunction('string', $this->stringGuarded(...), ['needs_environment' => true, 'needs_is_sandboxed' => true]),
            new TwigFunction('md5', $this->md5Filter(...)),
            new TwigFunction('url', $this->urlGuarded(...), ['needs_is_sandboxed' => true]),
            new TwigFunction('json_decode', $this->jsonDecodeFilter(...)),
            new TwigFunction('get_cookie', $this->getCookie(...)),
            new TwigFunction('redirect_me', $this->redirectFunc(...)),
            new TwigFunction('range', $this->rangeFunc(...)),
            new TwigFunction('isajaxrequest', $this->isAjaxFunc(...)),
            new TwigFunction('exif', $this->exifFunc(...)),
            new TwigFunction('media_directory', $this->mediaDirFunc(...)),
            new TwigFunction('body_class', $this->bodyClassGuarded(...), ['needs_context' => true, 'needs_is_sandboxed' => true]),
            new TwigFunction('theme_var', $this->themeVarGuarded(...), ['needs_context' => true, 'needs_is_sandboxed' => true]),
            new TwigFunction('header_var', $this->pageHeaderVarGuarded(...), ['needs_context' => true, 'needs_is_sandboxed' => true]),
            new TwigFunction('read_file', $this->readFileFunc(...)),
            new TwigFunction('nicenumber', $this->niceNumberFunc(...)),
            new TwigFunction('nicefilesize', $this->niceFilesizeFunc(...)),
            new TwigFunction('nicetime', $this->nicetimeFunc(...)),
            new TwigFunction('cron', $this->cronFunc(...)),
            new TwigFunction('svg_image', $this->svgImageFunction(...)),
            new TwigFunction('xss', $this->xssFunc(...)),
            new TwigFunction('unique_id', $this->uniqueId(...)),

            // Translations
            new TwigFunction('t', $this->translate(...), ['needs_environment' => true]),
            new TwigFunction('tl', $this->translateLanguage(...)),
            new TwigFunction('ta', $this->translateArray(...)),

            // Object Types
            new TwigFunction('get_type', $this->getTypeFunc(...)),
            new TwigFunction('of_type', $this->ofTypeFunc(...)),

            // PHP methods
            new TwigFunction('is_numeric', 'is_numeric'),
            new TwigFunction('is_iterable', 'is_iterable'),
            new TwigFunction('is_countable', 'is_countable'),
            new TwigFunction('is_null', 'is_null'),
            new TwigFunction('is_string', 'is_string'),
            new TwigFunction('is_array', 'is_array'),
            new TwigFunction('is_object', 'is_object'),
            new TwigFunction('count', 'count'),
            new TwigFunction('array_diff', 'array_diff'),
            new TwigFunction('parse_url', 'parse_url'),

            // Security fixes
            new TwigFunction('filter', $this->filterFunc(...), ['needs_environment' => true]),
            new TwigFunction('map', $this->mapFunc(...), ['needs_environment' => true]),
            new TwigFunction('reduce', $this->reduceFunc(...), ['needs_environment' => true]),
        ];
    }

    /**
     * @return array
     */
    public function getTokenParsers(): array
    {
        return [
            new TwigTokenParserRender(),
            new TwigTokenParserThrow(),
            new TwigTokenParserTryCatch(),
            new TwigTokenParserScript(),
            new TwigTokenParserStyle(),
            new TwigTokenParserLink(),
            new TwigTokenParserMarkdown(),
            new TwigTokenParserSwitch(),
            new TwigTokenParserCache(),
        ];
    }

    /**
     * @return string
     */
    public function print_r(mixed $var)
    {
        return print_r($var, true);
    }

    /**
     * Sandbox guard for the dump/serialize filters (print_r, vardump,
     * json_encode, yaml_encode, string).
     *
     * These bypass the Twig sandbox member gate: print_r/vardump reflect an
     * object's private and protected state directly, while json_encode/
     * yaml_encode/string serialize it — none of them route member access through
     * GravSecurityPolicy::checkMethodAllowed/checkPropertyAllowed. So a content
     * author can dump an object that leaked into scope (e.g. the redacting
     * `config` facade, which holds the real Config in a private property, or a
     * raw Config reached via the container) and exfiltrate every value the
     * sandbox is supposed to hide. (GHSA-mc5q-6hpj-rp7j)
     *
     * Two tiers, applied recursively (arrays are walked):
     *  - $reflective true (print_r, vardump): these expose all private/protected
     *    state, so the only object they may receive is a plain stdClass (pure
     *    data, e.g. a page header built from YAML). Any other object is refused.
     *  - $reflective false (json_encode, yaml_encode, string): the object's
     *    class must be allow-listed by the active policy. This keeps the
     *    redacting SandboxConfig facade usable (json_encode sees no public
     *    props; yaml_encode routes through its redacting toArray) while refusing
     *    a raw Config/Data or any other non-allow-listed object.
     *
     * A page is an allow-listed class, and serializing one prints its header
     * and body, so it passes only where content could read `page.header` and
     * `page.content` (see PageWriteGuard::mayRead()).
     *
     * No-op outside a sandboxed render, so trusted theme/plugin/modular Twig is
     * unaffected.
     *
     * @param Environment $env
     * @param bool $isSandboxed
     * @param mixed $var
     * @param string $filter
     * @param bool $reflective
     * @return void
     */
    protected function assertSandboxDumpSafe(Environment $env, bool $isSandboxed, mixed $var, string $filter, bool $reflective): void
    {
        // $isSandboxed comes from Twig's `needs_is_sandboxed` flag, which resolves
        // the CALLING TEMPLATE's sandbox state. That matters because Grav never
        // turns the sandbox on globally — GravSourcePolicy decides per template,
        // so SandboxExtension::isSandboxed() with no Source argument is false for
        // every render Grav performs, and asking it that way made this whole guard
        // a no-op in production.
        if (!$isSandboxed) {
            return;
        }

        // The SandboxExtension is only registered when security.twig_sandbox.enabled
        // is true. With the sandbox off there is nothing to enforce, so these dump
        // filters behave like their unguarded Twig counterparts. Calling
        // getExtension() here without this guard throws "extension is not enabled"
        // and breaks any trusted template that uses json_encode/print_r/yaml_encode/
        // string — e.g. the Form plugin's form.html.twig — the moment an operator
        // turns the sandbox off (getgrav/grav#4175).
        if (!$env->hasExtension(SandboxExtension::class)) {
            return;
        }

        /** @var SandboxExtension $sandbox */
        $sandbox = $env->getExtension(SandboxExtension::class);
        $policy = $sandbox->getSecurityPolicy();
        $this->scanSandboxDump($policy instanceof GravSecurityPolicy ? $policy : null, $var, $filter, $reflective);
    }

    /**
     * Recursive worker for assertSandboxDumpSafe(). Throws
     * SecurityNotAllowedFilterError on the first object that is not permitted, so
     * the sandboxed render soft-fails and logs the violation like any other
     * sandbox block.
     *
     * @param GravSecurityPolicy|null $policy
     * @param mixed $var
     * @param string $filter
     * @param bool $reflective
     * @param int $depth
     * @return void
     */
    private function scanSandboxDump(?GravSecurityPolicy $policy, mixed $var, string $filter, bool $reflective, int $depth = 0): void
    {
        if ($depth > 16) {
            // Pathological nesting / cycles: refuse rather than recurse forever.
            throw new SecurityNotAllowedFilterError(
                sprintf('Filter "%s" is not allowed on deeply nested data inside sandboxed content.', $filter),
                $filter
            );
        }

        if (is_array($var)) {
            foreach ($var as $item) {
                $this->scanSandboxDump($policy, $item, $filter, $reflective, $depth + 1);
            }
            return;
        }

        if (!is_object($var)) {
            return;
        }

        $allowed = $reflective
            ? $var instanceof \stdClass
            : ($policy !== null && $policy->isClassAllowed($var));

        if (!$allowed) {
            throw new SecurityNotAllowedFilterError(
                sprintf('Filter "%s" is not allowed on a "%s" object inside sandboxed content.', $filter, $var::class),
                $filter
            );
        }

        if ($var instanceof PageInterface && !PageWriteGuard::mayRead($var)) {
            throw new SecurityNotAllowedFilterError(
                sprintf('Filter "%s" is not allowed on a page that is unpublished or has access rules inside sandboxed content.', $filter),
                $filter
            );
        }

        if ($var instanceof \stdClass) {
            // A stdClass is plain data only as far as its properties are: a page
            // header is YAML, but PHP code can put an object in it.
            foreach (get_object_vars($var) as $item) {
                $this->scanSandboxDump($policy, $item, $filter, $reflective, $depth + 1);
            }
        }
    }

    /**
     * @param Environment $env
     * @param mixed $var
     * @return string
     */
    public function printRGuarded(Environment $env, bool $isSandboxed, mixed $var)
    {
        $this->assertSandboxDumpSafe($env, $isSandboxed, $var, 'print_r', true);
        return $this->print_r($var);
    }

    /**
     * @param Environment $env
     * @param mixed $var
     * @return void
     */
    public function vardumpGuarded(Environment $env, bool $isSandboxed, mixed $var)
    {
        $this->assertSandboxDumpSafe($env, $isSandboxed, $var, 'vardump', true);
        $this->vardumpFunc($var);
    }

    /**
     * @param Environment $env
     * @param mixed $data
     * @param int $inline
     * @return string
     */
    public function yamlEncodeGuarded(Environment $env, bool $isSandboxed, $data, $inline = 10)
    {
        $this->assertSandboxDumpSafe($env, $isSandboxed, $data, 'yaml_encode', false);
        return $this->yamlEncodeFilter($data, $inline);
    }

    /**
     * Guarded override of the `array` filter and its identical function form.
     *
     * arrayFilter() converts an object without ever asking the sandbox: it calls
     * toArray() directly, or falls back to `(array)`, which exposes private and
     * protected state. Both routes walk past GravSecurityPolicy::checkMethodAllowed(),
     * and `toarray` on a raw Config or Data object is deliberately absent from the
     * allowlist (see SandboxDefaults::methods()). The `grav` global is the raw DI
     * container, so `grav|array` returned Pimple's private $values — every resolved
     * service, including the un-redacted Config that buildSandboxVars() replaces with
     * a filtered facade for exactly this reason. (GHSA-59qm-58v5-gvc5)
     *
     * @param Environment $env
     * @param bool $isSandboxed
     * @param mixed $input
     * @return array
     */
    public function arrayGuarded(Environment $env, bool $isSandboxed, mixed $input)
    {
        $this->assertSandboxCastSafe($env, $isSandboxed, $input);

        return $this->arrayFilter($input);
    }

    /**
     * Guarded override of the `yaml` filter.
     *
     * The serializing twin of `yaml_encode` and it needs the same guard: without one
     * it prints whatever the casts above hand it. On its own it cannot leak an object
     * (Symfony's dumper refuses object serialization outright), but it is the natural
     * printer for an already-cast array. (GHSA-59qm-58v5-gvc5)
     *
     * @param Environment $env
     * @param bool $isSandboxed
     * @param array|object $value
     * @param int|null $inline
     * @param int|null $indent
     * @return string
     */
    public function yamlGuarded(Environment $env, bool $isSandboxed, $value, $inline = null, $indent = null): string
    {
        $this->assertSandboxDumpSafe($env, $isSandboxed, $value, 'yaml', false);

        return $this->yamlFilter($value, $inline, $indent);
    }

    /**
     * Decide whether an object may be cast to an array inside sandboxed content.
     *
     * Unlike assertSandboxDumpSafe(), this asks the question the cast actually poses.
     * isClassAllowed() only tests whether the CLASS appears in the method allowlist,
     * and Grav\Common\Grav does appear there (for offsetexists / getversion / theme),
     * so reusing that helper would let the container straight through. What matters is
     * whether toArray() itself is permitted on this object, which is the same question
     * Twig would ask for `{{ obj.toArray }}`.
     *
     * Permitted inside a sandboxed template:
     *  - anything that is not an object;
     *  - stdClass, whose `(array)` cast cannot expose state the policy meant to hide;
     *  - an object whose toArray() the policy allows (the SandboxConfig facade, Uri);
     *  - an allow-listed Iterator, where the cast is iterator_to_array().
     *
     * Everything else is refused, which soft-fails the render and logs the violation
     * like any other sandbox block. A site that needs the cast on a particular class
     * can re-add `toarray` for it under security.twig_sandbox.allowed_methods, which
     * is additive over the shipped defaults.
     *
     * @param Environment $env
     * @param bool $isSandboxed
     * @param mixed $input
     * @return void
     */
    protected function assertSandboxCastSafe(Environment $env, bool $isSandboxed, mixed $input): void
    {
        if (!$isSandboxed || !is_object($input) || $input instanceof \stdClass) {
            return;
        }

        // See assertSandboxDumpSafe(): the SandboxExtension is only registered when
        // security.twig_sandbox.enabled is true, and with the sandbox off there is
        // nothing to enforce (getgrav/grav#4175).
        if (!$env->hasExtension(SandboxExtension::class)) {
            return;
        }

        /** @var SandboxExtension $sandbox */
        $sandbox = $env->getExtension(SandboxExtension::class);
        $policy = $sandbox->getSecurityPolicy();

        if (method_exists($input, 'toArray')) {
            $policy->checkMethodAllowed($input, 'toArray');

            return;
        }

        if ($input instanceof Iterator && $policy instanceof GravSecurityPolicy && $policy->isClassAllowed($input)) {
            return;
        }

        throw new SecurityNotAllowedFilterError(
            sprintf('Filter "array" is not allowed on a "%s" object inside sandboxed content.', $input::class),
            'array'
        );
    }

    /**
     * Guarded override of Twig core's `json_encode` filter.
     *
     * @param Environment $env
     * @param mixed $value
     * @param int $flags
     * @param int $depth
     * @return string|false
     */
    public function jsonEncodeGuarded(Environment $env, bool $isSandboxed, mixed $value, int $flags = 0, int $depth = 512)
    {
        $this->assertSandboxDumpSafe($env, $isSandboxed, $value, 'json_encode', false);
        return json_encode($value, $flags, $depth);
    }

    /**
     * @param Environment $env
     * @param mixed $value
     * @return string
     */
    public function stringGuarded(Environment $env, bool $isSandboxed, mixed $value)
    {
        $this->assertSandboxDumpSafe($env, $isSandboxed, $value, 'string', false);
        return $this->stringFilter($value);
    }

    /**
     * Filters field name by changing dot notation into array notation.
     *
     * @param  string $str
     * @return string
     */
    public function fieldNameFilter($str)
    {
        $path = explode('.', rtrim($str, '.'));

        return array_shift($path) . ($path ? '[' . implode('][', $path) . ']' : '');
    }

    /**
     * Filters field name by changing dot notation into array notation.
     *
     * @param  string $str
     * @return string
     */
    public function fieldParentFilter($str)
    {
        $path = explode('.', rtrim($str, '.'));
        array_pop($path);

        return implode('.', $path);
    }

    /**
     * Protects email address.
     *
     * @param  string $str
     * @return string
     */
    public function safeEmailFilter($str)
    {
        static $list = [
            '"' => '&#34;',
            "'" => '&#39;',
            '&' => '&amp;',
            '<' => '&lt;',
            '>' => '&gt;',
            '@' => '&#64;'
        ];

        // mb_str_split() sizes each character from its lead byte alone, so a broken sequence would take
        // the bytes after it (a `<` or a quote) along in one chunk that matches nothing in the list above.
        $characters = mb_str_split(mb_scrub($str, 'UTF-8'), 1, 'UTF-8');

        $encoded = '';
        foreach ($characters as $chr) {
            $encoded .= $list[$chr] ?? (random_int(0, 1) ? '&#' . mb_ord($chr) . ';' : $chr);
        }

        return $encoded;
    }

    /**
     * Returns array in a random order.
     *
     * @param  array|Traversable $original
     * @param  int   $offset Can be used to return only slice of the array.
     * @return array
     */
    public function randomizeFilter($original, $offset = 0)
    {
        if ($original instanceof Traversable) {
            $original = iterator_to_array($original, false);
        }

        if (!is_array($original)) {
            return $original;
        }

        $sorted = [];
        $random = array_slice($original, $offset);
        shuffle($random);

        $sizeOf = count($original);
        for ($x = 0; $x < $sizeOf; $x++) {
            if ($x < $offset) {
                $sorted[] = $original[$x];
            } else {
                $sorted[] = array_shift($random);
            }
        }

        return $sorted;
    }

    /**
     * Returns the modulus of an integer
     *
     * @param  string|int   $number
     * @param  int          $divider
     * @param  array|null   $items array of items to select from to return
     * @return int
     */
    public function modulusFilter($number, $divider, $items = null)
    {
        if (is_string($number)) {
            $number = strlen($number);
        }

        $remainder = $number % $divider;

        if (is_array($items)) {
            return $items[$remainder] ?? $items[0];
        }

        return $remainder;
    }

    /**
     * Inflector supports following notations:
     *
     * `{{ 'person'|pluralize }} => people`
     * `{{ 'shoes'|singularize }} => shoe`
     * `{{ 'welcome page'|titleize }} => "Welcome Page"`
     * `{{ 'send_email'|camelize }} => SendEmail`
     * `{{ 'CamelCased'|underscorize }} => camel_cased`
     * `{{ 'Something Text'|hyphenize }} => something-text`
     * `{{ 'something_text_to_read'|humanize }} => "Something text to read"`
     * `{{ '181'|monthize }} => 5`
     * `{{ '10'|ordinalize }} => 10th`
     *
     * @param string $action
     * @param string $data
     * @param int|null $count
     * @return string
     */
    public function inflectorFilter($action, $data, $count = null)
    {
        $action .= 'ize';

        /** @var Inflector $inflector */
        $inflector = $this->grav['inflector'];

        if (in_array(
            $action,
            ['titleize', 'camelize', 'underscorize', 'hyphenize', 'humanize', 'ordinalize', 'monthize'],
            true
        )) {
            return $inflector->{$action}($data);
        }

        if (in_array($action, ['pluralize', 'singularize'], true)) {
            return $count ? $inflector->{$action}($data, $count) : $inflector->{$action}($data);
        }

        return $data;
    }

    /**
     * Return MD5 hash from the input.
     *
     * @param  string $str
     * @return string
     */
    public function md5Filter($str)
    {
        return md5($str);
    }

    /**
     * Return Base32 encoded string
     *
     * @param string $str
     * @return string
     */
    public function base32EncodeFilter($str)
    {
        return Base32::encode($str);
    }

    /**
     * Return Base32 decoded string
     *
     * @param string $str
     * @return string
     */
    public function base32DecodeFilter($str)
    {
        return Base32::decode($str);
    }

    /**
     * Return Base64 encoded string
     *
     * @param string $str
     * @return string
     */
    public function base64EncodeFilter($str)
    {
        return base64_encode((string) $str);
    }

    /**
     * Return Base64 decoded string
     *
     * @param string $str
     * @return string|false
     */
    public function base64DecodeFilter($str)
    {
        return base64_decode($str);
    }

    /**
     * Sorts a collection by key
     *
     * @param  array    $input
     * @param  string   $filter
     * @param  int      $direction
     * @param  int      $sort_flags
     * @return array
     */
    public function sortByKeyFilter($input, $filter, $direction = SORT_ASC, $sort_flags = SORT_REGULAR)
    {
        return Utils::sortArrayByKey($input, $filter, $direction, $sort_flags);
    }

    /**
     * `sort_by_key` as registered in Twig. Utils::sortArrayByKey() reads
     * `$row[$key]` from every row, which on an ArrayAccess object is an
     * offsetGet() from PHP. In sandboxed templates each object row is first
     * checked the way Twig checks `row[key]`, as Twig's own `column` filter does.
     *
     * @param Environment $env
     * @param bool $isSandboxed Whether the current render is sandboxed (injected by Twig)
     * @param  array    $input
     * @param  string   $filter
     * @param  int      $direction
     * @param  int      $sort_flags
     * @return array
     */
    public function sortByKeyGuarded(Environment $env, bool $isSandboxed, $input, $filter, $direction = SORT_ASC, $sort_flags = SORT_REGULAR)
    {
        // See assertSandboxDumpSafe() for why hasExtension() is asked as well.
        if ($isSandboxed && is_array($input) && $env->hasExtension(SandboxExtension::class)) {
            $policy = $env->getExtension(SandboxExtension::class)->getSecurityPolicy();
            foreach ($input as $row) {
                if (is_object($row)) {
                    $policy->checkPropertyAllowed($row, (string) $filter);
                }
            }
        }

        return $this->sortByKeyFilter($input, $filter, $direction, $sort_flags);
    }

    /**
     * Return ksorted collection.
     *
     * @param  array|null $array
     * @return array
     */
    public function ksortFilter($array)
    {
        if (null === $array) {
            $array = [];
        }
        ksort($array);

        return $array;
    }

    /**
     * Wrapper for chunk_split() function
     *
     * @param string $value
     * @param int $chars
     * @param string $split
     * @return string
     */
    public function chunkSplitFilter($value, $chars, $split = '-')
    {
        return chunk_split($value, $chars, $split);
    }

    /**
     * determine if a string contains another
     *
     * @param string $haystack
     * @param string $needle
     * @return string|bool
     * @todo returning $haystack here doesn't make much sense
     */
    public function containsFilter($haystack, $needle)
    {
        if (empty($needle)) {
            return $haystack;
        }

        return (str_contains($haystack, (string) $needle));
    }

    /**
     * Gets a human readable output for cron syntax
     *
     * @param string $at
     * @return string
     */
    public function niceCronFilter($at)
    {
        $cron = new Cron($at);
        return $cron->getText('en');
    }

    /**
     * @param string|mixed $str
     * @param string $search
     * @param string $replace
     * @return string|mixed
     */
    public function replaceLastFilter($str, $search, $replace)
    {
        if (is_string($str) && ($pos = mb_strrpos($str, $search)) !== false) {
            $str = mb_substr($str, 0, $pos) . $replace . mb_substr($str, $pos + mb_strlen($search));
        }

        return $str;
    }

    /**
     * Count words in text with improved accuracy for multiple languages
     *
     * @param string $text The text to count words from
     * @param string $locale Optional locale for language-specific counting (default: 'en')
     * @return int Number of words
     */
    public function wordCountFilter($text, string $locale = 'en'): int
    {
        if (empty($text)) {
            return 0;
        }

        // Strip HTML tags and decode entities
        $cleanText = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
        // The patterns below use the `u` modifier, which fails on a single invalid
        // UTF-8 byte; replace such bytes so the rest of the text is still counted.
        $cleanText = mb_scrub($cleanText, 'UTF-8');

        // Remove extra whitespace and normalize
        $cleanText = trim(preg_replace('/\s+/u', ' ', $cleanText) ?? '');

        if (empty($cleanText)) {
            return 0;
        }

        // Handle different languages
        switch (strtolower($locale)) {
            case 'zh':
            case 'zh-cn':
            case 'zh-tw':
            case 'chinese':
                // Chinese: count characters (excluding spaces and punctuation)
                return mb_strlen(preg_replace('/[\s\p{P}]/u', '', $cleanText), 'UTF-8');

            case 'ja':
            case 'japanese':
                // Japanese: count characters (excluding spaces)
                return mb_strlen(preg_replace('/\s/', '', $cleanText), 'UTF-8');

            case 'ko':
            case 'korean':
                // Korean: count characters (excluding spaces)
                return mb_strlen(preg_replace('/\s/', '', $cleanText), 'UTF-8');

            default:
                // Western languages: use improved word counting
                // Handle contractions, hyphenated words, and numbers better
                $words = preg_split('/\s+/', $cleanText, -1, PREG_SPLIT_NO_EMPTY);

                // Filter out pure punctuation
                $words = array_filter($words, function($word) {
                    return preg_match('/[\p{L}\p{N}]/u', $word);
                });

                return count($words);
        }
    }

    /**
     * Get Cron object for a crontab 'at' format
     *
     * @param string $at
     * @return CronExpression|null
     */
    public function cronFunc($at)
    {
        try {
            return new CronExpression($at);
        } catch (\InvalidArgumentException $e) {
            // Invalid cron expression - return null to prevent DoS
            return null;
        }
    }

    /**
     * displays a facebook style 'time ago' formatted date/time
     *
     * @param string $date
     * @param bool $long_strings
     * @param bool $show_tense
     * @return string
     */
    public function nicetimeFunc($date, $long_strings = true, $show_tense = true)
    {
        if (empty($date)) {
            return $this->grav['language']->translate('GRAV.NICETIME.NO_DATE_PROVIDED');
        }

        if ($long_strings) {
            $periods = [
                'NICETIME.SECOND',
                'NICETIME.MINUTE',
                'NICETIME.HOUR',
                'NICETIME.DAY',
                'NICETIME.WEEK',
                'NICETIME.MONTH',
                'NICETIME.YEAR',
                'NICETIME.DECADE'
            ];
        } else {
            $periods = [
                'NICETIME.SEC',
                'NICETIME.MIN',
                'NICETIME.HR',
                'NICETIME.DAY',
                'NICETIME.WK',
                'NICETIME.MO',
                'NICETIME.YR',
                'NICETIME.DEC'
            ];
        }

        $lengths = ['60', '60', '24', '7', '4.35', '12', '10'];

        $now = time();

        // check if unix timestamp
        if ((string)(int)$date === (string)$date) {
            $unix_date = $date;
        } else {
            $unix_date = Utils::strtotime($date);
        }

        // check validity of date
        if (empty($unix_date)) {
            return $this->grav['language']->translate('GRAV.NICETIME.BAD_DATE');
        }

        // is it future date or past date
        if ($now > $unix_date) {
            $difference = $now - $unix_date;
            $tense      = $this->grav['language']->translate('GRAV.NICETIME.AGO');
        } elseif ($now == $unix_date) {
            $difference = $now - $unix_date;
            $tense      = $this->grav['language']->translate('GRAV.NICETIME.JUST_NOW');
        } else {
            $difference = $unix_date - $now;
            $tense      = $this->grav['language']->translate('GRAV.NICETIME.FROM_NOW');
        }

        for ($j = 0; $difference >= $lengths[$j] && $j < count($lengths) - 1; $j++) {
            $difference /= $lengths[$j];
        }

        $difference = round($difference);

        if ($difference != 1) {
            $periods[$j] .= '_PLURAL';
        }

        if ($this->grav['language']->getTranslation(
            $this->grav['language']->getLanguage(),
            $periods[$j] . '_MORE_THAN_TWO'
        )
        ) {
            if ($difference > 2) {
                $periods[$j] .= '_MORE_THAN_TWO';
            }
        }

        $periods[$j] = $this->grav['language']->translate('GRAV.'.$periods[$j]);

        if ($now == $unix_date) {
            return $tense;
        }

        $time = "{$difference} {$periods[$j]}";
        $time .= $show_tense ? " {$tense}" : '';

        return $time;
    }

    /**
     * Allow quick check of a string for XSS Vulnerabilities
     *
     * @param string|array $data
     * @return bool|string|array
     */
    public function xssFunc($data)
    {
        if (!is_array($data)) {
            return Security::detectXss($data);
        }

        $results = Security::detectXssFromArray($data);
        $results_parts = array_map(static fn($value, $key) => $key.': \''.$value . '\'', array_values($results), array_keys($results));

        return implode(', ', $results_parts);
    }

    /**
     * Generates a random string with configurable length, prefix and suffix.
     * Unlike the built-in `uniqid()`, this string is non-conflicting and safe
     *
     * @param int $length
     * @param array $options
     * @return string
     * @throws \Exception
     */
    public function uniqueId(int $length = 9, array $options = ['prefix' => '', 'suffix' => '']): string
    {
        return Utils::uniqueId($length, $options);
    }

    /**
     * @param string $string
     * @return string
     */
    public function absoluteUrlFilter($string)
    {
        $url    = $this->grav['uri']->base();
        // Only root-relative URLs: `mailto:`, `#anchor`, `//host` and others are complete without the host.
        $string = preg_replace('/((?:href|src) *= *[\'"])(?=\/(?!\/))/i', "$1$url", $string);

        return $string;
    }

    /**
     * @param array $context
     * @param string $string
     * @param bool $block  Block or Line processing
     * @return string
     */
    public function markdownFunction($context, $string, $block = true)
    {
        $page = $context['page'] ?? null;
        return Utils::processMarkdown($string, $block, $page);
    }

    /**
     * @param string $haystack
     * @param string $needle
     * @return bool
     */
    public function startsWithFilter($haystack, $needle)
    {
        return Utils::startsWith($haystack, $needle);
    }

    /**
     * @param string $haystack
     * @param string $needle
     * @return bool
     */
    public function endsWithFilter($haystack, $needle)
    {
        return Utils::endsWith($haystack, $needle);
    }

    /**
     * @param null $default
     * @return mixed|null
     */
    public function definedDefaultFilter(mixed $value, $default = null)
    {
        return $value ?? $default;
    }

    /**
     * @param string $value
     * @param string|null $chars
     * @return string
     */
    public function rtrimFilter($value, $chars = null)
    {
        return null !== $chars ? rtrim($value, $chars) : rtrim($value);
    }

    /**
     * @param string $value
     * @param string|null $chars
     * @return string
     */
    public function ltrimFilter($value, $chars = null)
    {
        return  null !== $chars ? ltrim($value, $chars) : ltrim($value);
    }

    /**
     * Returns a string from a value. If the value is array, return it json encoded
     *
     * @return string
     */
    public function stringFilter(mixed $value)
    {
        // Format the array as a string
        if (is_array($value)) {
            return json_encode($value);
        }

        // Boolean becomes '1' or '0'
        if (is_bool($value)) {
            $value = (int)$value;
        }

        // Cast the other values to string.
        return (string)$value;
    }

    /**
     * Casts input to int.
     *
     * @return int
     */
    public function intFilter(mixed $input)
    {
        return (int) $input;
    }

    /**
     * Casts input to bool.
     *
     * @return bool
     */
    public function boolFilter(mixed $input)
    {
        return (bool) $input;
    }

    /**
     * Casts input to float.
     *
     * @return float
     */
    public function floatFilter(mixed $input)
    {
        return (float) $input;
    }

    /**
     * Casts input to array.
     *
     * @return array
     */
    public function arrayFilter(mixed $input)
    {
        if (is_array($input)) {
            return $input;
        }

        if (is_object($input)) {
            if (method_exists($input, 'toArray')) {
                return $input->toArray();
            }

            if ($input instanceof Iterator) {
                return iterator_to_array($input);
            }
        }

        return (array)$input;
    }

    /**
     * @param array|object $value
     * @param int|null $inline
     * @param int|null $indent
     * @return string
     */
    public function yamlFilter($value, $inline = null, $indent = null): string
    {
        return Yaml::dump($value, $inline, $indent);
    }

    /**
     * @param Environment $twig
     * @return string
     */
    public function translate(Environment $twig, ...$args)
    {
        // If admin and tu filter provided, use it
        if (isset($this->grav['admin'])) {
            $numargs = count($args);
            $lang = null;

            if (($numargs === 3 && is_array($args[1])) || ($numargs === 2 && !is_array($args[1]))) {
                $lang = array_pop($args);
                /** @var Language $language */
                $language = $this->grav['language'];
                if (is_string($lang) && !$language->getLanguageCode($lang)) {
                    $args[] = $lang;
                    $lang = null;
                }
            } elseif ($numargs === 2 && is_array($args[1])) {
                $subs = array_pop($args);
                $args = array_merge($args, $subs);
            }

            return $this->grav['admin']->translate($args, $lang);
        }

        $translation = $this->grav['language']->translate($args);

        if ($this->config->get('system.languages.debug', false)) {
            $debugger = $this->grav['debugger'];
            $debugger->addMessage("$args[0] -> $translation", 'debug');
        }

        return $translation;
    }

    /**
     * Translate Strings
     *
     * @param string|array $args
     * @param array|null $languages
     * @param bool $array_support
     * @param bool $html_out
     * @return string
     */
    public function translateLanguage($args, ?array $languages = null, $array_support = false, $html_out = false)
    {
        /** @var Language $language */
        $language = $this->grav['language'];

        return $language->translate($args, $languages, $array_support, $html_out);
    }

    /**
     * @param string $key
     * @param string $index
     * @param array|null $lang
     * @return string
     */
    public function translateArray($key, $index, $lang = null)
    {
        /** @var Language $language */
        $language = $this->grav['language'];

        return $language->translateArray($key, $index, $lang);
    }

    /**
     * Repeat given string x times.
     *
     * @param  string $input
     * @param  int    $multiplier
     *
     * @return string
     */
    public function repeatFunc($input, $multiplier)
    {
        return str_repeat($input, (int) $multiplier);
    }

    /**
     * Return URL to the resource.
     *
     * @example {{ url('theme://images/logo.png')|default('http://www.placehold.it/150x100/f4f4f4') }}
     *
     * @param  string $input  Resource to be located.
     * @param  bool   $domain True to include domain name.
     * @param  bool   $failGracefully If true, return URL even if the file does not exist.
     * @param  string|bool|null $lang Language prefix for path input. Omit (or `false`) to keep the URL
     *                                language-neutral, which is what assets need; `true` uses the active language;
     *                                a language code such as `'de'` uses that one. Use it when linking to a
     *                                language-sensitive route that isn't a page, e.g. `{{ url('/search', lang=true) }}`.
     * @return string|false      Returns url to the resource or null if resource was not found.
     */
    public function urlFunc($input, $domain = false, $failGracefully = false, $lang = null)
    {
        return Utils::url($input, $domain, $failGracefully, $lang);
    }

    /**
     * url() as registered for templates. In sandboxed page content a stream URI
     * is resolved only inside the media folders (`security.media.allowed_roots`,
     * the same rule as stream images and media_directory()), and any other
     * stream location gets `false` whether or not the file exists. Trusted theme
     * and plugin templates are unaffected.
     *
     * @param  bool   $isSandboxed Whether the current render is sandboxed (injected by Twig)
     * @param  string $input
     * @param  bool   $domain
     * @param  bool   $failGracefully
     * @param  string|bool|null $lang
     * @return string|false
     */
    public function urlGuarded(bool $isSandboxed, $input, $domain = false, $failGracefully = false, $lang = null)
    {
        return Utils::url($input, $domain, $failGracefully, $lang, $isSandboxed);
    }

    /**
     * Render a Twig source string and return the result.
     *
     * Goes through Twig::processString() so the same `@Var:` source-policy
     * sandbox and SandboxConfig facade apply as anywhere else editor-derivable
     * content is parsed. The previous implementation built a fresh
     * `Twig\Environment` with no SandboxExtension or SourcePolicy, which
     * meant any call like `{{ evaluate_twig(page.content|raw, ...) }}` from
     * a trusted theme would render editor-authored Twig with the full
     * unrestricted Twig surface — a complete sandbox bypass.
     *
     * @param array $context   Parent template context (auto-injected because
     *                         the function is registered with `needs_context`).
     * @param string $twig     Twig source to render.
     * @param array $variables Caller-supplied variables, merged over the parent
     *                         context. Caller wins. Without this parameter the
     *                         second argument was silently dropped — the docs
     *                         example `{{ evaluate_twig('{{ foo }}', {foo: 'bar'}) }}`
     *                         relies on it.
     * @return mixed
     */
    public function evaluateTwigFunc($context, $twig, array $variables = [])
    {
        return $this->grav['twig']->processString($twig, $variables + $context);
    }

    /**
     * Evaluate a Twig expression with the surrounding context.
     *
     * Wraps the expression in `{{ ... }}` and delegates to
     * {@see evaluateTwigFunc()} so the same sandboxed path is used.
     *
     * @param array $context   Parent template context (auto-injected).
     * @param string $string   Twig expression (no braces).
     * @param array $variables Caller-supplied variables, merged over the
     *                         parent context. Caller wins.
     * @return mixed
     */
    public function evaluateStringFunc($context, $string, array $variables = [])
    {
        return $this->evaluateTwigFunc($context, "{{ $string }}", $variables);
    }

    /**
     * Based on Twig\Extension\Debug / twig_var_dump
     * (c) 2011 Fabien Potencier
     *
     * @param Environment $env
     * @param array $context
     */
    public function dump(Environment $env, $context)
    {
        if (!$env->isDebug() || !$this->debugger) {
            return;
        }

        $count = func_num_args();
        if (2 === $count) {
            $data = [];
            foreach ($context as $key => $value) {
                if (is_object($value)) {
                    if (method_exists($value, 'toArray')) {
                        $data[$key] = $value->toArray();
                    } else {
                        $data[$key] = 'Object (' . $value::class . ')';
                    }
                } else {
                    $data[$key] = $value;
                }
            }
            $this->debugger->addMessage($data, 'debug');
        } else {
            for ($i = 2; $i < $count; $i++) {
                $var = func_get_arg($i);
                $this->debugger->addMessage($var, 'debug');
            }
        }
    }

    /**
     * Output a Gist
     *
     * @param  string $id
     * @param  string|false $file
     * @return string
     */
    public function gistFunc($id, $file = false)
    {
        $url = 'https://gist.github.com/' . $id . '.js';
        if ($file) {
            $url .= '?file=' . $file;
        }
        return '<script src="' . $url . '"></script>';
    }

    /**
     * Generate a random string
     *
     * @param int $count
     * @return string
     */
    public function randomStringFunc($count = 5)
    {
        return Utils::generateRandomString($count);
    }

    /**
     * Pad a string to a certain length with another string
     *
     * @param string $input
     * @param int    $pad_length
     * @param string $pad_string
     * @param int    $pad_type
     * @return string
     */
    public static function padFilter($input, $pad_length, $pad_string = ' ', $pad_type = STR_PAD_RIGHT)
    {
        return str_pad($input, (int)$pad_length, $pad_string, $pad_type);
    }

    /**
     * Workaround for twig associative array initialization
     * Returns a key => val array
     *
     * @param string $key           key of item
     * @param string $val           value of item
     * @param array|null $current_array optional array to add to
     * @return array
     */
    public function arrayKeyValueFunc($key, $val, $current_array = null)
    {
        // Only ever extend a real array: on an ArrayAccess object the assignment
        // below would be an offsetSet() call the sandbox policy never sees.
        if (!is_array($current_array)) {
            return [$key => $val];
        }

        $current_array[$key] = $val;

        return $current_array;
    }

    /**
     * Wrapper for array_intersect() method
     *
     * @param array|Collection $array1
     * @param array|Collection $array2
     * @return array|Collection
     */
    public function arrayIntersectFunc($array1, $array2)
    {
        if ($array1 instanceof Collection && $array2 instanceof Collection) {
            // Intersect a copy: the collection passed in from the template stays as it was.
            return $array1->copy()->intersect($array2)->toArray();
        }

        return array_intersect($array1, $array2);
    }

    /**
     * Group items in an array by the results of a callback function
     *
     * Registered with 'needs_is_sandboxed' so this follows the same pattern
     * Twig core uses for its own callback filters (sort/map/filter/column/
     * reduce/find — see CoreExtension::checkArrow()). In sandbox mode only a
     * real \Closure — i.e. an arrow function compiled from the sandboxed
     * template itself — is accepted as $callback. A Closure's own attribute/
     * property access is already routed through GravSecurityPolicy by Twig's
     * normal attribute compilation, so nothing extra is needed for that case.
     *
     * A string $callback would let sandboxed content call an arbitrary
     * method on each item by name ($item->$callback()), and any other PHP
     * callable would let it invoke an arbitrary global function via
     * call_user_func() — neither goes through the sandbox, so both are
     * refused while sandboxed. Outside the sandbox both keep working exactly
     * as before.
     *
     * @param bool $isSandboxed Whether the current render is sandboxed (injected by Twig)
     * @param array|\Traversable $array The array or collection to group
     * @param string|callable $callback Property name or callable to determine group key.
     *                                  Must be a \Closure when $isSandboxed is true.
     * @return array Grouped array with keys as group identifiers and values as arrays of items
     * @throws RuntimeError if $callback is not a Closure while sandboxed
     */
    public function arrayGroupByFilter(bool $isSandboxed, $array, $callback): array
    {
        if ($isSandboxed && !$callback instanceof \Closure) {
            throw new RuntimeError('The callable passed to the "array_group_by" filter must be a Closure in sandbox mode.');
        }

        $groups = [];

        // Convert to array if it's a Traversable object (like Grav Collections)
        if ($array instanceof \Traversable) {
            $array = iterator_to_array($array);
        }

        if (!is_array($array)) {
            return [];
        }

        foreach ($array as $key => $item) {
            if ($callback instanceof \Closure) {
                // Sandboxed arrow function: attribute access inside it is
                // already checked by Twig's own attribute compilation.
                $groupKey = $callback($item, $key);
            } elseif (is_string($callback)) {
                // If callback is a string, treat it as a property/method name.
                // Only reachable outside the sandbox (see the check above).
                // Try to get the value using different methods
                if (is_array($item) && array_key_exists($callback, $item)) {
                    $groupKey = $item[$callback];
                } elseif (is_object($item)) {
                    if (method_exists($item, $callback)) {
                        $groupKey = $item->$callback();
                    } elseif (property_exists($item, $callback)) {
                        $groupKey = $item->$callback;
                    } elseif (method_exists($item, '__get')) {
                        $groupKey = $item->$callback;
                    } else {
                        $groupKey = 'undefined';
                    }
                } else {
                    $groupKey = 'undefined';
                }
            } else {
                // Execute the callback function. Only reachable outside the
                // sandbox (see the check above). Real errors are allowed to
                // propagate instead of being silently mapped to 'undefined'.
                // Signature matches the Closure branch: ($item, $key).
                $groupKey = call_user_func($callback, $item, $key);
            }

            // A group key must be a valid PHP array offset (int|string).
            // Fall back to 'undefined' for null and for anything else (e.g.
            // arrays/objects), instead of letting PHP throw "Illegal offset type".
            if ($groupKey === null || (!is_int($groupKey) && !is_string($groupKey))) {
                $groupKey = 'undefined';
            }

            // Initialize group array if it doesn't exist
            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [];
            }

            // Add item to its group
            $groups[$groupKey][] = $item;
        }

        return $groups;
    }

    /**
     * Translate a string
     *
     * @return string
     */
    public function translateFunc()
    {
        return $this->grav['language']->translate(func_get_args());
    }

    /**
     * Authorize an action. Returns true if the user is logged in and
     * has the right to execute $action.
     *
     * @param  string|array $action An action or a list of actions. Each
     *                              entry can be a string like 'group.action'
     *                              or without dot notation an associative
     *                              array.
     * @return bool                 Returns TRUE if the user is authorized to
     *                              perform the action, FALSE otherwise.
     */
    public function authorize($action)
    {
        // Admin can use Flex users even if the site does not; make sure we use the right version of the user.
        $admin = $this->grav['admin'] ?? null;
        if ($admin) {
            $user = $admin->user;
        } else {
            /** @var UserInterface|null $user */
            $user = $this->grav['user'] ?? null;
        }

        if (!$user) {
            return false;
        }

        if (is_array($action)) {
            if (Utils::isAssoc($action)) {
                // Handle nested access structure.
                $actions = Utils::arrayFlattenDotNotation($action);
            } else {
                // Handle simple access list.
                $actions = array_combine($action, array_fill(0, count($action), true));
            }
        } else {
            // Handle single action.
            $actions = [(string)$action => true];
        }

        $count = count($actions);
        foreach ($actions as $act => $authenticated) {
            // Ignore 'admin.super' if it's not the only value to be checked.
            if ($act === 'admin.super' && $count > 1 && $user instanceof FlexObjectInterface) {
                continue;
            }

            $auth = $user->authorize($act) ?? false;
            if (is_bool($auth) && $auth === Utils::isPositive($authenticated)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Used to add a nonce to a form. Call {{ nonce_field('action') }} specifying a string representing the action.
     *
     * For maximum protection, ensure that the string representing the action is as specific as possible
     *
     * @param string $action         the action
     * @param string $nonceParamName a custom nonce param name
     * @return string the nonce input field
     */
    public function nonceFieldFunc($action, $nonceParamName = 'nonce')
    {
        $string = '<input type="hidden" name="' . $nonceParamName . '" value="' . Utils::getNonce($action) . '" />';

        return $string;
    }

    /**
     * Decodes string from JSON.
     *
     * @param  string  $str
     * @param  bool  $assoc
     * @param  int $depth
     * @param  int $options
     * @return array
     */
    public function jsonDecodeFilter($str, $assoc = false, $depth = 512, $options = 0)
    {
        if ($str === null) {
            $str = '';
        }
        return json_decode(html_entity_decode($str, ENT_COMPAT | ENT_HTML401, 'UTF-8'), $assoc, $depth, $options);
    }

    /**
     * Used to retrieve a cookie value
     *
     * @param string $key     The cookie name to retrieve
     * @return string
     */
    public function getCookie($key)
    {
        $cookie_value = filter_input(INPUT_COOKIE, $key);

        if ($cookie_value === null) {
            return null;
        }

        return htmlspecialchars(strip_tags($cookie_value), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Twig wrapper for PHP's preg_replace method
     *
     * @param string|string[] $subject the content to perform the replacement on
     * @param string|string[] $pattern the regex pattern to use for matches
     * @param string|string[] $replace the replacement value either as a string or an array of replacements
     * @param int   $limit   the maximum possible replacements for each pattern in each subject
     * @return string|string[]|null the resulting content
     */
    public function regexReplace($subject, $pattern, $replace, $limit = -1)
    {
        $result = @preg_replace($pattern, $replace, $subject, $limit);
        if ($result === null && preg_last_error() !== PREG_NO_ERROR) {
            // Catastrophic/backtrack-limited or invalid pattern: fail safe and leave subject unchanged.
            return $subject;
        }

        return $result;
    }

    /**
     * Twig wrapper for PHP's preg_grep method
     *
     * @param array $array
     * @param string $regex
     * @param int $flags
     * @return array
     */
    public function regexFilter($array, $regex, $flags = 0)
    {
        return preg_grep($regex, $array, $flags) ?: [];
    }

    /**
     * Twig wrapper for PHP's preg_match method
     *
     * @param string $subject the content to perform the match on
     * @param string $pattern the regex pattern to use for match
     * @param int $flags
     * @param int $offset
     * @return array|false returns the matches if there is at least one match in the subject for a given pattern or null if not.
     */
    public function regexMatch($subject, $pattern, $flags = 0, $offset = 0)
    {
        if (preg_match($pattern, $subject, $matches, $flags, $offset) === false) {
            return false;
        }

        return $matches;
    }

    /**
     * Twig wrapper for PHP's preg_split method
     *
     * @param string $subject the content to perform the split on
     * @param string $pattern the regex pattern to use for split
     * @param int $limit the maximum possible splits for the given pattern
     * @param int $flags
     * @return array|false the resulting array after performing the split operation
     */
    public function regexSplit($subject, $pattern, $limit = -1, $flags = 0)
    {
        return preg_split($pattern, $subject, $limit, $flags);
    }

    /**
     * redirect browser from twig
     *
     * @param string $url          the url to redirect to
     * @param int $statusCode      statusCode, default 303
     * @return void
     */
    public function redirectFunc($url, $statusCode = 303)
    {
        $response = new Response($statusCode, ['location' => $url]);

        $this->grav->close($response);
    }

    /**
     * Generates an array containing a range of elements, optionally stepped
     *
     * @param int $start      Minimum number, default 0
     * @param int $end        Maximum number, default `getrandmax()`
     * @param int $step       Increment between elements in the sequence, default 1
     * @return array
     */
    public function rangeFunc($start = 0, $end = 100, $step = 1)
    {
        return range($start, $end, $step);
    }

    /**
     * Check if HTTP_X_REQUESTED_WITH has been set to xmlhttprequest,
     * in which case we may unsafely assume ajax. Non critical use only.
     *
     * @return bool True if HTTP_X_REQUESTED_WITH exists and has been set to xmlhttprequest
     */
    public function isAjaxFunc()
    {
        return (
            !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');
    }

    /**
     * Get the Exif data for a file
     *
     * @param string $image
     * @param bool $raw
     * @return mixed
     */
    public function exifFunc($image, $raw = false)
    {
        if (isset($this->grav['exif'])) {
            /** @var UniformResourceLocator $locator */
            $locator = $this->grav['locator'];

            if ($locator->isStream($image)) {
                $image = $locator->findResource($image);
            }

            $exif_reader = $this->grav['exif']->getReader();

            if ($image && file_exists($image) && $this->config->get('system.media.auto_metadata_exif') && $exif_reader) {
                try {
                    $exif_data = $exif_reader->read($image);
                } catch (Throwable $e) {
                    $this->grav['log']->error($image . ' - ' . $e->getMessage());
                    $exif_data = null;
                }

                if ($exif_data) {
                    if ($raw) {
                        return $exif_data->getRawData();
                    }

                    return $exif_data->getData();
                }
            }
        }

        return null;
    }

    /**
     * Read a file via a Grav stream URI (e.g. `theme://foo.md`) and return its
     * contents. Delegates to {@see \Grav\Common\Helpers\FileReader::read}, which
     * is shared with shortcode-core's `[read-file]` shortcode so both paths get
     * the same stream / extension / containment / size enforcement.
     *
     * Off the default sandbox allow-list. Editors who want this from page
     * content should use the shortcode; theme templates can use either form
     * since theme `.html.twig` files aren't sandboxed.
     *
     * A template that takes the path from a page (a form field's `file`) passes
     * that page too, and files of other pages follow the same rule as in content.
     *
     * @param string $filepath
     * @param PageInterface|null $page The page that names the file, if one does.
     * @return false|string
     */
    public function readFileFunc($filepath, $page = null)
    {
        return \Grav\Common\Helpers\FileReader::read($filepath, $page instanceof PageInterface ? $page : null);
    }

    /**
     * Process a folder as Media and return a media object
     *
     * @param string $media_dir
     * @return Media|null
     */
    public function mediaDirFunc($media_dir)
    {
        // realpath() below throws on a null byte instead of returning false.
        if (!is_string($media_dir) || $media_dir === '' || str_contains($media_dir, "\0")) {
            return null;
        }

        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];

        if ($locator->isStream($media_dir)) {
            $media_dir = $locator->findResource($media_dir);
        }

        if (!$media_dir) {
            return null;
        }

        // List only a media folder, the same folders a stream image in page
        // content may come from. media_directory is on the Twig sandbox
        // allow-list and modular pages render their content Twig
        // unconditionally, so editor-authored content reaches this without any
        // page-Twig permission, and every image it lists can be republished
        // through the image cache. (GHSA-47ch-6w46-6xm7)
        // is_readable() also keeps Media::init()'s FilesystemIterator from throwing
        // out of a page render on a directory that exists but cannot be read.
        // realpath() goes first because it only ever looks at the local
        // filesystem: an argument that is not a Grav stream may still name a PHP
        // one (`ftp://host:port/`, `phar://`), and is_dir() on that would have the
        // server connect to an address the page content chose.
        $media_dir = realpath($media_dir);
        if ($media_dir === false || !is_dir($media_dir) || !is_readable($media_dir) || !GlobalMedia::isMediaPath($media_dir)) {
            return null;
        }

        return new Media($media_dir);
    }

    /**
     * Dump a variable to the browser as escaped plain text
     *
     * Always text, whatever the request's Accept header, so the output is the
     * same for every visitor and never carries markup from the dumped value.
     *
     * @return void
     */
    public function vardumpFunc(mixed $var)
    {
        $dumper = new CliDumper();
        $dumper->setColors(false);
        $text = (string) $dumper->dump((new VarCloner())->cloneVar($var), true);

        echo '<pre class="vardump">' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
    }

    /**
     * Returns a nicer more readable filesize based on bytes
     *
     * @param int $bytes
     * @return string
     */
    public function niceFilesizeFunc($bytes)
    {
        return Utils::prettySize($bytes);
    }

    /**
     * Returns a nicer more readable number
     *
     * @param int|float|string $n
     * @return string|bool
     */
    public function niceNumberFunc($n)
    {
        if (!is_float($n) && !is_int($n)) {
            if (!is_string($n) || $n === '') {
                return false;
            }

            // Strip any thousand formatting and find the first number.
            $list = array_filter(preg_split("/\D+/", str_replace(',', '', $n)));
            $n = reset($list);

            if (!is_numeric($n)) {
                return false;
            }

            $n = (float)$n;
        }

        // now filter it;
        if ($n > 1000000000000) {
            return round($n/1000000000000, 2).' t';
        }
        if ($n > 1000000000) {
            return round($n/1000000000, 2).' b';
        }
        if ($n > 1000000) {
            return round($n/1000000, 2).' m';
        }
        if ($n > 1000) {
            return round($n/1000, 2).' k';
        }

        return number_format($n);
    }

    /**
     * Get a theme variable
     * Will try to get the variable for the current page, if not found, it tries it's parent page on up to root.
     * If still not found, will use the theme's configuration value,
     * If still not found, will use the $default value passed in
     *
     * @param array $context      Twig Context
     * @param string $var variable to be found (using dot notation)
     * @param null $default the default value to be used as last resort
     * @param PageInterface|null $page an optional page to use for the current page
     * @param bool $exists toggle to simply return the page where the variable is set, else null
     * @return mixed
     */
    public function themeVarFunc($context, $var, $default = null, $page = null, $exists = false)
    {
        return $this->themeVarGuarded($context, false, $var, $default, $page, $exists);
    }

    /**
     * theme_var() as registered in Twig. Sandboxed content gets its `theme`
     * variable with `security.twig_sandbox.config_denied_paths` removed (see
     * Twig::buildSandboxVars()); this reads the same tree by name, so the
     * fallback to the theme's configuration has to leave out the same paths.
     *
     * @param array $context      Twig Context
     * @param bool $isSandboxed Whether the current render is sandboxed (injected by Twig)
     * @param string $var variable to be found (using dot notation)
     * @param null $default the default value to be used as last resort
     * @param PageInterface|null $page an optional page to use for the current page
     * @param bool $exists toggle to simply return the page where the variable is set, else null
     * @return mixed
     */
    public function themeVarGuarded($context, bool $isSandboxed, $var, $default = null, $page = null, $exists = false)
    {
        $page ??= $context['page'] ?? Grav::instance()['page'] ?? null;

        // Try to find var in the page headers
        if ($page instanceof PageInterface && $page->exists()) {
            // Loop over pages and look for header vars
            for (; $page && !$page->root(); $page = $page->parent()) {
                // Content reads a header only where it could read `page.header`
                // (see PageWriteGuard::mayRead()): the page it passes, the one it
                // set as `page` and every parent on the way up.
                if ($isSandboxed && !PageWriteGuard::mayRead($page)) {
                    continue;
                }

                // Read plain header data only: an `(array)` cast of any other
                // object would also list its protected and private properties.
                $header = $page->header();
                if ($header instanceof Header) {
                    $header = $header->toArray();
                } elseif ($header instanceof \stdClass) {
                    $header = (array)$header;
                } else {
                    $header = [];
                }
                $header = new Data($header);
                $value = $header->get($var);
                if (isset($value)) {
                    if ($exists) {
                        return $page;
                    }

                    return $value;
                }
            }
        }

        if ($exists) {
            return false;
        }

        return $this->themeConfig($isSandboxed)->get('theme.' . $var, $default);
    }

    /**
     * The configuration theme_var(), header_var() and body_class() fall back to:
     * the redacting facade for a sandboxed render, the real Config otherwise.
     *
     * @param bool $isSandboxed
     * @return Config|SandboxConfig
     */
    protected function themeConfig(bool $isSandboxed)
    {
        /** @var Config $config */
        $config = Grav::instance()['config'];

        return $isSandboxed ? new SandboxConfig($config, Security::effectiveConfigDeniedPaths($config)) : $config;
    }

    /**
     * Look for a page header variable in an array of pages working its way through until a value is found
     *
     * @param array $context
     * @param string $var the variable to look for in the page header
     * @param string|string[]|null $pages array of pages to check (current page upwards if not null)
     * @return mixed
     * @deprecated 1.7 Use themeVarFunc() instead
     */
    public function pageHeaderVarFunc($context, $var, $pages = null)
    {
        return $this->pageHeaderVarGuarded($context, false, $var, $pages);
    }

    /**
     * header_var() as registered in Twig, see themeVarGuarded().
     *
     * @param array $context
     * @param bool $isSandboxed Whether the current render is sandboxed (injected by Twig)
     * @param string $var the variable to look for in the page header
     * @param string|string[]|null $pages array of pages to check (current page upwards if not null)
     * @return mixed
     */
    public function pageHeaderVarGuarded($context, bool $isSandboxed, $var, $pages = null)
    {
        if (is_array($pages)) {
            $page = array_shift($pages);
        } else {
            $page = null;
        }
        return $this->themeVarGuarded($context, $isSandboxed, $var, null, $page);
    }

    /**
     * takes an array of classes, and if they are not set on body_classes
     * look to see if they are set in theme config
     *
     * @param array $context
     * @param string|string[] $classes
     * @return string
     */
    public function bodyClassFunc($context, $classes)
    {
        return $this->bodyClassGuarded($context, false, $classes);
    }

    /**
     * body_class() as registered in Twig, see themeVarGuarded().
     *
     * @param array $context
     * @param bool $isSandboxed Whether the current render is sandboxed (injected by Twig)
     * @param string|string[] $classes
     * @return string
     */
    public function bodyClassGuarded($context, bool $isSandboxed, $classes)
    {
        // As in themeVarGuarded(): content reads the header of the page it set
        // as `page` only where it could read `page.header`.
        $page = $context['page'] ?? null;
        $header = $page instanceof PageInterface && (!$isSandboxed || PageWriteGuard::mayRead($page)) ? $page->header() : null;
        $body_classes = $header->body_classes ?? '';
        $config = $this->themeConfig($isSandboxed);

        foreach ((array)$classes as $class) {
            if (!empty($body_classes) && Utils::contains($body_classes, $class)) {
                continue;
            }

            $val = $config->get('theme.' . $class, false) ? $class : false;
            $body_classes .= $val ? ' ' . $val : '';
        }

        return $body_classes;
    }

    /**
     * Returns the content of an SVG image and adds extra classes as needed
     *
     * @param string $path
     * @param string|null $classes
     * @return string|string[]|null
     */
    public static function svgImageFunction($path, $classes = null, $strip_style = false)
    {
        $path = Utils::fullPath($path);

        // Themes print this with |raw and often take the path from config or a page
        // header, so only ever inline an actual SVG file.
        if (!is_string($path) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'svg') {
            return null;
        }

        $classes = $classes ?: '';

        if (file_exists($path) && !is_dir($path)) {
            $svg = (string) file_get_contents($path);
            if (!preg_match('/<svg\b/i', $svg)) {
                return null;
            }

            $classes = ' inline-block ' . htmlspecialchars((string) $classes, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $matched = false;

            //Remove xml tag if it exists
            $svg = preg_replace('/^<\?xml.*\?>/','', trim($svg));

            //Strip comments
            $svg = preg_replace('/<!--[\s\S]*?-->/', '', trim($svg));

            //Strip style if needed
            if ($strip_style) {
                $svg = preg_replace('/<style.*<\/style>/s', '', trim($svg));
            }

            //Look for existing class
            $svg = preg_replace_callback('/^<svg[^>]*(class=\"([^"]*)\")[^>]*>/', function($matches) use ($classes, &$matched) {
                if (isset($matches[2])) {
                    $new_classes = rtrim($matches[2] . $classes);
                    $matched = true;
                    return str_replace($matches[1], "class=\"$new_classes\"", $matches[0]);
                }
                return $matches[0];
            }, (string) $svg
            );

            // no matches found just add the class to the root element
            $svg = trim((string) $svg);
            if (!$matched && ($pos = strpos($svg, '<svg')) !== false) {
                $classes = trim($classes);
                $svg = substr_replace($svg, "<svg class=\"$classes\" ", $pos, 4);
            }

            return trim($svg);
        }

        return null;
    }


    /**
     * Dump/Encode data into YAML format
     *
     * @param array|object $data
     * @param int $inline integer number of levels of inline syntax
     * @return string
     */
    public function yamlEncodeFilter($data, $inline = 10)
    {
        if (!is_array($data)) {
            if ($data instanceof JsonSerializable) {
                $data = $data->jsonSerialize();
            } elseif (method_exists($data, 'toArray')) {
                $data = $data->toArray();
            } else {
                $data = json_decode(json_encode($data), true);
            }
        }

        return Yaml::dump($data, $inline);
    }

    /**
     * Decode/Parse data from YAML format
     *
     * @param string $data
     * @return array
     */
    public function yamlDecodeFilter($data)
    {
        return Yaml::parse($data);
    }

    /**
     * Function/Filter to return the type of variable
     *
     * @return string
     */
    public function getTypeFunc(mixed $var)
    {
        return gettype($var);
    }

    /**
     * Function/Filter to test type of variable
     *
     * @param string|null $typeTest
     * @param string|null $className
     * @return bool
     */
    public function ofTypeFunc(mixed $var, $typeTest = null, $className = null)
    {

        return match ($typeTest) {
            'array' => is_array($var),
            'bool' => is_bool($var),
            'class' => is_object($var) === true && $var::class === $className,
            'float' => is_float($var),
            'int' => is_int($var),
            'numeric' => is_numeric($var),
            'object' => is_object($var),
            'scalar' => is_scalar($var),
            'string' => is_string($var),
            default => false,
        };
    }

    /**
     * @param Environment $env
     * @param array $array
     * @param callable|string $arrow
     * @return array|CallbackFilterIterator
     * @throws RuntimeError
     */
    function filterFunc(Environment $env, bool $isSandboxed, $array, $arrow)
    {
        if (!$arrow instanceof \Closure && !is_string($arrow) || Utils::isDangerousFunction($arrow)) {
            throw new RuntimeError('Twig |filter("' . $arrow . '") is not allowed.');
        }

        return CoreExtension::filter($env, $isSandboxed, $array ?? [], $arrow);
    }

    /**
     * @param Environment $env
     * @param array $array
     * @param callable|string $arrow
     * @return array|CallbackFilterIterator
     * @throws RuntimeError
     */
    function mapFunc(Environment $env, bool $isSandboxed, $array, $arrow)
    {
        if (!$arrow instanceof \Closure && !is_string($arrow) || Utils::isDangerousFunction($arrow)) {
            throw new RuntimeError('Twig |map("' . $arrow . '") is not allowed.');
        }

        return CoreExtension::map($env, $isSandboxed, $array ?? [], $arrow);
    }

    /**
     * @param Environment $env
     * @param array $array
     * @param callable|string $arrow
     * @return array|CallbackFilterIterator
     * @throws RuntimeError
     */
    function reduceFunc(Environment $env, bool $isSandboxed, $array, $arrow, $initial = null)
    {
        if (!$arrow instanceof \Closure && !is_string($arrow) || Utils::isDangerousFunction($arrow)) {
            throw new RuntimeError('Twig |reduce("' . $arrow . '") is not allowed.');
        }

        return CoreExtension::reduce($env, $isSandboxed, $array ?? [], $arrow, $initial);
    }

    /**
     * Hardened `find` filter. Twig core only rejects a dangerous string callable
     * (e.g. `find('system')`, invoked as `system($v, $k)`) when the template is
     * sandboxed. Editor-authorable strings rendered OUTSIDE the sandbox — such as
     * the Email plugin's form action params — reached that unguarded call and gave
     * a page editor RCE (GHSA-xx48-97m4-h7qm). Apply the same dangerous-arrow guard
     * used by filter/map/reduce, regardless of sandbox state; a real arrow closure
     * still passes.
     *
     * The resolved sandbox state is passed through to Twig, so a string callable is
     * also refused whenever the render is sandboxed (GHSA-p6qj-p5m7-f62h). The
     * denylist above is defense-in-depth, not the only guard.
     *
     * @param Environment $env
     * @param bool $isSandboxed
     * @param mixed $array
     * @param callable|string $arrow
     * @return mixed
     * @throws RuntimeError
     */
    function findFunc(Environment $env, bool $isSandboxed, $array, $arrow)
    {
        if (!$arrow instanceof \Closure && !is_string($arrow) || Utils::isDangerousFunction($arrow)) {
            throw new RuntimeError('Twig |find("' . $arrow . '") is not allowed.');
        }

        return CoreExtension::find($env, $isSandboxed, $array ?? [], $arrow);
    }

    /**
     * Hardened `sort` filter. Same rationale as findFunc(): a string comparator
     * such as `sort('system')` would otherwise be called as `system($a, $b)` when
     * rendered outside the sandbox. Plain sorts (no comparator) are unaffected.
     *
     * The resolved sandbox state is passed through so a string comparator is refused
     * in sandbox mode (GHSA-p6qj-p5m7-f62h); hardcoding it off left the denylist as
     * the only guard, and the denylist does not list every two-argument callable.
     *
     * @param Environment $env
     * @param bool $isSandboxed
     * @param mixed $array
     * @param callable|string|null $arrow
     * @return array
     * @throws RuntimeError
     */
    function sortFunc(Environment $env, bool $isSandboxed, $array, $arrow = null)
    {
        if ($arrow !== null && (!$arrow instanceof \Closure && !is_string($arrow) || Utils::isDangerousFunction($arrow))) {
            throw new RuntimeError('Twig |sort("' . $arrow . '") is not allowed.');
        }

        return CoreExtension::sort($env, $isSandboxed, $array ?? [], $arrow);
    }

    /**
     * Convert a fragment of rendered HTML to Markdown.
     *
     * @param string|null $html
     * @return string
     */
    public function htmlToMarkdownFilter($html): string
    {
        return $this->grav['markdown_output']->convert((string)$html);
    }

    /**
     * The full Markdown document for a page: frontmatter, body and navigation links.
     *
     * @param PageInterface|null $page Defaults to the current page
     * @return string
     */
    public function markdownOutputFunc(?PageInterface $page = null): string
    {
        return $this->grav['markdown_output']->render($page);
    }

    /**
     * The YAML frontmatter block of a page's Markdown document.
     *
     * @param PageInterface|null $page Defaults to the current page
     * @return string
     */
    public function markdownFrontmatterFunc(?PageInterface $page = null): string
    {
        return $this->grav['markdown_output']->frontmatter($page);
    }

    /**
     * The Markdown body of a page: title, content and modules.
     *
     * @param PageInterface|null $page Defaults to the current page
     * @return string
     */
    public function markdownBodyFunc(?PageInterface $page = null): string
    {
        return $this->grav['markdown_output']->body($page);
    }

    /**
     * The navigation section of a page's Markdown document.
     *
     * @param PageInterface|null $page Defaults to the current page
     * @return string
     */
    public function markdownLinksFunc(?PageInterface $page = null): string
    {
        return $this->grav['markdown_output']->links($page);
    }

    /**
     * The absolute `.md` URL of a page.
     *
     * @param PageInterface|null $page Defaults to the current page
     * @return string
     */
    public function markdownUrlFunc(?PageInterface $page = null): string
    {
        return $this->grav['markdown_output']->url($page);
    }
}
