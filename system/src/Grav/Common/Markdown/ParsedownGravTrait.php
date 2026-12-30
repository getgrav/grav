<?php

/**
 * @package    Grav\Common\Markdown
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Markdown;

use Grav\Common\Page\Markdown\Excerpts;
use Grav\Common\Page\Interfaces\PageInterface;
use function call_user_func_array;
use function in_array;
use function is_string;
use function strlen;

/**
 * Trait ParsedownGravTrait
 * @package Grav\Common\Markdown
 */
trait ParsedownGravTrait
{
    /** @var array */
    public $completable_blocks = [];
    /** @var array */
    public $continuable_blocks = [];
    public $plugins = [];
    /** @var array<string,object> Block handler objects keyed by StudlyCase tag (extension API). */
    public $block_handlers = [];
    /** @var array<string,object> Inline handler objects keyed by StudlyCase tag (extension API). */
    public $inline_handlers = [];

    /** @var Excerpts */
    protected $excerpts;
    /** @var array */
    protected $special_chars;
    /**
     * A link or image whose destination is a Twig tag, e.g. `[home]({{ base_url }})`.
     *
     * It is tried at every `!` and `[` of a text, so it has to fail fast: it is anchored to the
     * marker, the `[label]` is matched without backtracking (as Parsedown does it) and the
     * destination is bounded. Group 1 is the label, group 2 the destination.
     *
     * @var string
     */
    protected $twig_link_regex = '/^!?(\[(?:[^\[\]]++|(?1))*+\])\((\{([\{%#]).{0,1000}?(?:\3|\})\})\)/s';
    /** @var bool Render `- [ ]` / `- [x]` list items as checkboxes (GFM task lists). */
    protected $gfm_task_lists = true;
    /** @var bool Escape the GFM "disallowed raw HTML" tag denylist in output (tagfilter). */
    protected $gfm_tagfilter = true;
    /** @var bool Autolink bare `www.` URLs and email addresses (GFM extended autolinks). */
    protected $gfm_autolinks = true;
    /**
     * A `www.` URL or an email address for the GFM extended autolinks.
     *
     * A URL ends at an entity, as `&nbsp;` or `&gt;` after it isn't a part of it. Only `&amp;` between
     * two parameters is.
     * A backslash escape belongs to it: many editors write `first\_last@example.com`. The ones for a
     * bracket or a backslash don't, so `\[www.example.com/a\]` is a URL in brackets.
     *
     * @var string
     */
    protected $autolink_regex = '~(?<![\w@./])(?:'
        . 'www\.[\w-]+(?:\.[\w-]+)+(?::\d+)?(?:[/?#](?:[^\s<>"`\[\\\\&]++|&amp;(?=[\w%])|&(?!\#?\w+;)|\\\\[!#-/:;=?@^_{-\~])*)?'
        . '|(?:[\w.+-]++|\\\\_)++@[\w-]+(?:\.[a-z0-9][\w-]*)+(?<![_-])(?!-|(?:\.|_*)[a-z0-9])'
        . ')~i';
    /** @var bool True while rendering inside a link label, so the extended autolink stands down (see line()). */
    protected $inside_link = false;
    /** @var bool Non-GFM table extension: an empty cell merges into the cell on its left (colspan). */
    protected $table_colspan = false;
    /** @var bool Non-GFM table extension: a table may start with the divider row (no header). */
    protected $table_headerless = false;
    /** @var bool Non-GFM table extension: a `[Caption]` line after a table becomes a `<caption>`. */
    protected $table_captions = false;
    /** @var bool Non-GFM table extension: a `{.class #id}` line after a table sets attributes on `<table>`. */
    protected $table_attributes = false;
    /** @var bool Non-GFM table extension: a row ending in `\` continues into the next line (multi-line cells). */
    protected $table_multiline = false;

    /**
     * Initialization function to setup key variables needed by the MarkdownGravLinkTrait
     *
     * @param PageInterface|Excerpts|null $excerpts
     * @param array|null $defaults
     * @return void
     */
    protected function init($excerpts = null, $defaults = null)
    {
        if (!$excerpts || $excerpts instanceof PageInterface) {
            // Deprecated in Grav 1.6.10
            if ($defaults) {
                $defaults = ['markdown' => $defaults];
            }
            $this->excerpts = new Excerpts($excerpts, $defaults);
            user_error(self::class . '::' . __FUNCTION__ . '($page, $defaults) is deprecated since Grav 1.6.10, use ->init(new ' . Excerpts::class . '($page, [\'markdown\' => $defaults])) instead.', E_USER_DEPRECATED);
        } else {
            $this->excerpts = $excerpts;
        }

        $this->BlockTypes['{'][] = 'TwigTag';
        $this->special_chars = ['>' => 'gt', '<' => 'lt', '"' => 'quot'];

        $defaults = $this->excerpts->getConfig();

        if (isset($defaults['markdown']['auto_line_breaks'])) {
            $this->setBreaksEnabled($defaults['markdown']['auto_line_breaks']);
        }
        if (isset($defaults['markdown']['auto_url_links'])) {
            $this->setUrlsLinked($defaults['markdown']['auto_url_links']);
        }
        if (isset($defaults['markdown']['escape_markup'])) {
                $this->setMarkupEscaped($defaults['markdown']['escape_markup']);
        }
        if (isset($defaults['markdown']['special_chars'])) {
            $this->setSpecialChars($defaults['markdown']['special_chars']);
        }

        // GitHub Flavored Markdown extensions (on by default).
        $gfm = $defaults['markdown']['gfm'] ?? [];
        $this->gfm_task_lists = (bool)($gfm['task_lists'] ?? true);
        $this->gfm_tagfilter = (bool)($gfm['tagfilter'] ?? true);
        $this->gfm_autolinks = (bool)($gfm['autolinks'] ?? true);
        $tables = $defaults['markdown']['tables'] ?? [];
        $this->table_colspan = (bool)($tables['colspan'] ?? false);
        $this->table_headerless = (bool)($tables['headerless'] ?? false);
        $this->table_captions = (bool)($tables['captions'] ?? false);
        $this->table_attributes = (bool)($tables['attributes'] ?? false);
        $this->table_multiline = (bool)($tables['multiline'] ?? false);
        if ($gfm['marks'] ?? true) {
            // Subscript shares the `~` marker with strikethrough; register it
            // after so `~~strike~~` is matched first and a single `~sub~` falls through.
            $this->addInlineType('=', 'Highlight');
            $this->addInlineType('~', 'Subscript');
            $this->addInlineType('^', 'Superscript');
        }

        if ($this->gfm_autolinks) {
            // Every marker that can be a part of a URL or an email address, before the marker's own types.
            foreach (['_', '*', '~', '=', '^', '&', ':', '!', '\\'] as $marker) {
                if (isset($this->InlineTypes[$marker])) {
                    $this->addInlineType($marker, 'ExtendedAutolink', 0);
                }
            }
        }

        $this->excerpts->fireInitializedEvent($this);
    }

    /**
     * @return Excerpts
     */
    public function getExcerpts()
    {
        return $this->excerpts;
    }

    /**
     * Be able to define a new Block type or override an existing one
     *
     * @param string $type
     * @param string $tag
     * @param bool $continuable
     * @param bool $completable
     * @param int|null $index
     * @return void
     */
    public function addBlockType($type, $tag, $continuable = false, $completable = false, $index = null)
    {
        $block = &$this->unmarkedBlockTypes;
        if ($type) {
            if (!isset($this->BlockTypes[$type])) {
                $this->BlockTypes[$type] = [];
            }
            $block = &$this->BlockTypes[$type];
        }

        if (null === $index) {
            $block[] = $tag;
        } else {
            array_splice($block, $index, 0, [$tag]);
        }

        if ($continuable) {
            $this->continuable_blocks[] = $tag;
        }
        if ($completable) {
            $this->completable_blocks[] = $tag;
        }
    }

    /**
     * Be able to define a new Inline type or override an existing one
     *
     * @param string $type
     * @param string $tag
     * @param int|null $index
     * @return void
     */
    public function addInlineType($type, $tag, $index = null)
    {
        if (null === $index || !isset($this->InlineTypes[$type])) {
            $this->InlineTypes[$type] [] = $tag;
        } else {
            array_splice($this->InlineTypes[$type], $index, 0, [$tag]);
        }

        if (!str_contains($this->inlineMarkerList, $type)) {
            $this->inlineMarkerList .= $type;
        }
    }

    /**
     * Register a block handler object for the extension API. The engine's
     * block{Tag} / block{Tag}Continue / block{Tag}Complete dispatch is routed
     * to this handler via __call().
     *
     * @param string $tag
     * @param object $handler
     * @return void
     */
    public function setBlockHandler($tag, $handler)
    {
        $this->block_handlers[$tag] = $handler;
    }

    /**
     * Register an inline handler object for the extension API. The engine's
     * inline{Tag} dispatch is routed to this handler via __call().
     *
     * @param string $tag
     * @param object $handler
     * @return void
     */
    public function setInlineHandler($tag, $handler)
    {
        $this->inline_handlers[$tag] = $handler;
    }

    /**
     * Overrides the default behavior to allow for plugin-provided blocks to be continuable
     *
     * @param string $Type
     * @return bool
     */
    protected function isBlockContinuable($Type)
    {
        $continuable = in_array($Type, $this->continuable_blocks, true)
            || method_exists($this, 'block' . $Type . 'Continue')
            || (isset($this->block_handlers[$Type]) && method_exists($this->block_handlers[$Type], 'blockContinue'));

        return $continuable;
    }

    /**
     *  Overrides the default behavior to allow for plugin-provided blocks to be completable
     *
     * @param string $Type
     * @return bool
     */
    protected function isBlockCompletable($Type)
    {
        $completable = in_array($Type, $this->completable_blocks, true)
            || method_exists($this, 'block' . $Type . 'Complete')
            || (isset($this->block_handlers[$Type]) && method_exists($this->block_handlers[$Type], 'blockComplete'));

        return $completable;
    }


    /**
     * Make the element function publicly accessible, Medium uses this to render from Twig
     *
     * @param  array $Element
     * @return string markup
     */
    public function elementToHtml(array $Element)
    {
        return $this->element($Element);
    }

    /**
     * Setter for special chars
     *
     * The map can be overridden from page frontmatter and each value is written to the
     * output as `&value;`, so only values that name a character reference are kept.
     *
     * @param array $special_chars
     * @return $this
     */
    public function setSpecialChars($special_chars)
    {
        $this->special_chars = array_filter(
            (array)$special_chars,
            static fn($entity) => is_string($entity) && preg_match('/^(?:[a-z][a-z0-9]*|#[0-9]+|#x[0-9a-f]+)$/iD', $entity)
        );

        return $this;
    }

    /**
     * Ensure Twig tags are treated as block level items with no <p></p> tags
     *
     * @param array $line
     * @return array|null
     */
    protected function blockTwigTag($line)
    {
        // The whole line is emitted as written, any HTML next to the tag included, so this is
        // raw markup: stand down like Parsedown's own blockMarkup() and blockComment() do.
        if ($this->markupEscaped || $this->safeMode) {
            return null;
        }

        if (preg_match('/(?:{{|{%|{#)(.*)(?:}}|%}|#})/', (string) $line['body'], $matches)) {
            return ['markup' => $line['body']];
        }

        return null;
    }

    /**
     * @param array $excerpt
     * @return array|null
     */
    protected function inlineSpecialCharacter($excerpt)
    {
        // The special_chars map is configurable and a page header can replace it: with markup
        // escaped it must not be able to leave `<` / `>` alone, so the fixed entities
        // Parsedown escapes with are used.
        if ($this->markupEscaped || $this->safeMode) {
            return parent::inlineSpecialCharacter($excerpt);
        }

        if ($excerpt['text'][0] === '&' && !preg_match('/^&#?\w+;/', (string) $excerpt['text'])) {
            return [
                'markup' => '&amp;',
                'extent' => 1,
            ];
        }

        if (isset($this->special_chars[$excerpt['text'][0]])) {
            return [
                'markup' => '&' . $this->special_chars[$excerpt['text'][0]] . ';',
                'extent' => 1,
            ];
        }

        return null;
    }

    /**
     * @param array $excerpt
     * @return array
     */
    protected function inlineImage($excerpt)
    {
        // Support CommonMark angle-bracket destinations, e.g. `![](<My image.jpg>)`,
        // so filenames containing spaces (or parentheses) can be referenced. Parsedown's
        // own URL regex forbids these characters, so we percent-encode them before parsing
        // and let Grav's media resolver urldecode them again downstream.
        $extentAdjust = $this->encodeAngleBracketDestination($excerpt);

        if (preg_match($this->twig_link_regex, (string) $excerpt['text'], $matches)) {
            $twig = $matches[2];
            $excerpt['text'] = substr_replace($excerpt['text'], '/', strlen($matches[0]) - strlen($twig) - 1, strlen($twig));
            $excerpt = parent::inlineImage($excerpt);
            $excerpt['element']['attributes']['src'] = $twig;
            $excerpt['extent'] = $excerpt['extent'] + strlen($twig) - 1;

            return $excerpt;
        }

        $excerpt['type'] = 'image';
        $excerpt = parent::inlineImage($excerpt);

        if (is_array($excerpt) && $extentAdjust && isset($excerpt['extent'])) {
            $excerpt['extent'] += $extentAdjust;
        }

        // if this is an image process it
        if (isset($excerpt['element']['attributes']['src'])) {
            $excerpt = $this->excerpts->processImageExcerpt($excerpt);

            // The element is now the medium's, built from its file name and what its
            // `.meta.yaml` sidecar or Exif block says (title, alt, class, id, ...): text
            // about a file, not written by the author of the page. Parsedown escapes it for
            // HTML only, and the content Twig pass reads the Markdown output next, so render
            // it here with any `{{`, `{%` or `{#` opener written as an entity; the browser
            // still reads `{`. The author's own Twig tags are placeholders at this point,
            // see Page::processMarkdown().
            $excerpt['markup'] = preg_replace('/{(?=[{%#])/', '&#123;', $this->element($excerpt['element']));
        }

        return $excerpt;
    }

    /**
     * @param array $excerpt
     * @return array|null
     */
    protected function inlineLink($excerpt)
    {
        // Only a `[label]` that starts at the marker can be a link. Parsedown's own label regex is
        // not anchored: without this it searches the whole rest of the text, again at every `[`.
        if (!preg_match('/^(\[(?:[^\[\]]++|(?1))*+\])/', (string) $excerpt['text'])) {
            return null;
        }

        $type = $excerpt['type'] ?? 'link';

        // Support CommonMark angle-bracket destinations, e.g. `[doc](<My file.pdf>)`, so
        // targets containing spaces (or parentheses) parse. See inlineImage() for details.
        $extentAdjust = $this->encodeAngleBracketDestination($excerpt);

        // do some trickery to get around Parsedown requirement for valid URL if its Twig in there
        if (preg_match($this->twig_link_regex, (string) $excerpt['text'], $matches)) {
            $twig = $matches[2];
            $excerpt['text'] = substr_replace($excerpt['text'], '/', strlen($matches[0]) - strlen($twig) - 1, strlen($twig));
            $excerpt = parent::inlineLink($excerpt);
            $excerpt['element']['attributes']['href'] = $twig;
            $excerpt['extent'] = $excerpt['extent'] + strlen($twig) - 1;

            return $excerpt;
        }

        $excerpt = parent::inlineLink($excerpt);

        if (is_array($excerpt) && $extentAdjust && isset($excerpt['extent'])) {
            $excerpt['extent'] += $extentAdjust;
        }

        // if this is a link
        if (isset($excerpt['element']['attributes']['href'])) {
            $excerpt = $this->excerpts->processLinkExcerpt($excerpt, $type);

            // With markup escaped the page content is not trusted to bring script of its own,
            // so a link destination that runs script is not left active either.
            if ($this->markupEscaped) {
                $href = (string) $excerpt['element']['attributes']['href'];
                if (preg_match('/^(?:java|vb)script:/i', (string) preg_replace('/[\x00-\x20]+/', '', $href))) {
                    $excerpt['element']['attributes']['href'] = str_replace(':', '%3A', $href);
                }
            }
        }

        return $excerpt;
    }

    /**
     * Rewrite a CommonMark angle-bracket link destination into a percent-encoded form
     * that Parsedown's URL regex accepts.
     *
     * Parsedown's `inlineLink` regex rejects spaces and parentheses in the destination,
     * so `![](<My image.jpg>)` never parses. CommonMark allows those characters when the
     * destination is wrapped in angle brackets. This strips the brackets and percent-encodes
     * ` `, `(` and `)` in place; Grav's Excerpts::processImageExcerpt()/processLinkExcerpt()
     * urldecode the value again when resolving the media/route, so the original filename is
     * recovered downstream.
     *
     * The text is mutated by reference. Because the rewritten destination is shorter than the
     * `<...>` original, the caller must add the returned delta to the parsed excerpt's extent
     * so Parsedown consumes the correct number of source characters.
     *
     * @param array $excerpt
     * @return int Number of source characters to add back to the extent (0 if nothing changed).
     */
    protected function encodeAngleBracketDestination(array &$excerpt): int
    {
        $text = (string) ($excerpt['text'] ?? '');

        // Match an optional `!`, a (possibly nested) `[label]`, then `(<destination>`.
        if (!preg_match('/^(!?)(\[(?:[^\[\]]++|(?2))*+\])\(<([^<>\r\n]*)>/', $text, $matches)) {
            return 0;
        }

        $inner = $matches[3];
        if (strpbrk($inner, ' ()') === false) {
            // Nothing Parsedown would choke on; drop the brackets but keep length bookkeeping.
            $encoded = $inner;
        } else {
            $encoded = str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $inner);
        }

        // Position of the `<` and the length of the `<inner>` span we are replacing.
        $start = strlen($matches[1]) + strlen($matches[2]) + 1;
        $original = strlen($inner) + 2; // include the angle brackets

        $excerpt['text'] = substr_replace($text, $encoded, $start, $original);

        return $original - strlen($encoded);
    }

    /**
     * Inline `==highlight==` to a <mark> element (GFM-adjacent extended syntax).
     *
     * @param array $excerpt
     * @return array|null
     */
    protected function inlineHighlight($excerpt)
    {
        if (preg_match('/^==(?=\S)(.+?)==/s', (string) $excerpt['text'], $matches)) {
            return [
                'extent' => strlen($matches[0]),
                'element' => Element::create('mark')->setInlineText($matches[1])->toArray(),
            ];
        }

        return null;
    }

    /**
     * Inline `~subscript~` to a <sub> element. Shares the `~` marker with
     * strikethrough, which is registered first and matched first, so only a
     * single-tilde span reaches here.
     *
     * @param array $excerpt
     * @return array|null
     */
    protected function inlineSubscript($excerpt)
    {
        if (preg_match('/^~(?!~)([^~\s]+)~/', (string) $excerpt['text'], $matches)) {
            return [
                'extent' => strlen($matches[0]),
                'element' => Element::create('sub')->setInlineText($matches[1])->toArray(),
            ];
        }

        return null;
    }

    /**
     * Inline `^superscript^` to a <sup> element.
     *
     * @param array $excerpt
     * @return array|null
     */
    protected function inlineSuperscript($excerpt)
    {
        if (preg_match('/^\^([^\^\s]+)\^/', (string) $excerpt['text'], $matches)) {
            return [
                'extent' => strlen($matches[0]),
                'element' => Element::create('sup')->setInlineText($matches[1])->toArray(),
            ];
        }

        return null;
    }

    /**
     * The text of a raw `<a href="...">` is a link label, like the one of a Markdown link: the
     * autolinks stand down in it, as a link inside of a link ends the outer one.
     *
     * @param array $excerpt
     * @return array|null
     */
    protected function inlineMarkup($excerpt): ?array
    {
        $inline = parent::inlineMarkup($excerpt);
        if ($inline === null || !$this->gfm_autolinks
            || !preg_match('/^<a\s(?:.*\s)?href\s*=/is', (string) $inline['markup'])) {
            return $inline;
        }

        $label = substr((string) $excerpt['text'], $inline['extent']);
        $label = substr($label, 0, stripos($label, '</a>') ?: 0);
        // An odd number of backticks: that `</a>` is a part of a code span.
        if (substr_count($label, '`') % 2 === 0) {
            $inline['markup'] .= $this->line($label, ['Url']);
            $inline['extent'] += strlen($label);
        }

        return $inline;
    }

    /**
     * GFM extended autolinks around a marker, as in `first_last@example.com` or
     * `www.example.com/?a=1&b=2`.
     *
     * Parsedown cuts the text at every marker, so unmarkedText() only sees the pieces of such a
     * link. This runs before the other inlines of the marker and takes the whole link, the part in
     * front of the marker included.
     *
     * @param array $excerpt
     * @return array|null
     */
    protected function inlineExtendedAutolink($excerpt)
    {
        if ($this->inside_link) {
            return null;
        }

        // The word around the marker. One this long is no link, and it may hold thousands of markers.
        $limit = 2048;
        $text = (string) $excerpt['text'];
        $marker = strlen((string) $excerpt['context']) - strlen($text);
        $head = substr((string) $excerpt['context'], max(0, $marker - $limit), min($marker, $limit));
        $before = strcspn(strrev($head), " \t\r\n<>\"`[");
        $after = strcspn($text, " \t\r\n<>\"`[", 0, $limit);
        if ($before === $limit || $after === $limit) {
            return null;
        }

        $word = substr($head, strlen($head) - $before) . substr($text, 0, $after);
        if (!str_contains($word, '@') && stripos($word, 'www.') === false) {
            return null;
        }

        $offset = 0;
        while (preg_match($this->autolink_regex, $word, $matches, PREG_OFFSET_CAPTURE, $offset)) {
            [$token, $position] = $matches[0];
            if ($position >= $before) {
                break;
            }

            $offset = $position + strlen($token);
            if ($offset >= $before) {
                // `(www.example.com/a_b!)`: the punctuation in front of a trimmed paren goes as well.
                [$link] = $this->trimAutolinkTrailing($token);
                $link = rtrim($link, '?!.,:*_~\\');

                return [
                    'position' => $marker - $before + $position,
                    'extent' => strlen($link),
                    'markup' => $this->autolinkMarkup($link),
                ];
            }
        }

        // `@first_last@example.social` is a handle, not an address. It stays text up to the second `@`,
        // or unmarkedText() would get `last@example.social` on its own and link it. The same goes for
        // `path/first_last@example.com`, but not for `/_first@example.com_`, which is emphasis.
        if (preg_match('~(?:@[\w.+-]*|/[\w.+-]+)$~D', substr($word, 0, $before))
            && preg_match('~^_[\w.+-]*@~', substr($word, $before), $matches)) {
            return ['extent' => strlen($matches[0]), 'markup' => $matches[0]];
        }

        return null;
    }

    /**
     * Apply GFM output post-passes (task lists, tagfilter) after rendering.
     *
     * @param string $text
     * @return string
     */
    #[\ReturnTypeWillChange]
    public function text($text)
    {
        $markup = parent::text($text);

        if ($this->gfm_task_lists) {
            $markup = $this->renderTaskLists($markup);
        }
        if ($this->gfm_tagfilter) {
            $markup = $this->filterDisallowedRawHtml($markup);
        }

        return $markup;
    }

    /**
     * Turn `- [ ]` / `- [x]` list items into disabled checkboxes (GFM task
     * lists). Runs on rendered list HTML; fenced/indented code escapes `<`, so
     * a `<li>` here is always a real list item.
     *
     * @param string $markup
     * @return string
     */
    protected function renderTaskLists($markup)
    {
        // The pattern requires a literal "[" (after a "<li>"); skip when absent.
        if (strpos((string) $markup, '[') === false) {
            return (string) $markup;
        }

        return preg_replace_callback(
            '/<li>(\s*(?:<p>)?)\[([ xX])\]\s+/',
            static function ($m) {
                $checked = strtolower($m[2]) === 'x' ? ' checked=""' : '';
                return '<li class="task-list-item">' . $m[1] . '<input type="checkbox" disabled=""' . $checked . ' /> ';
            },
            (string) $markup
        );
    }

    /**
     * Escape the leading `<` of GFM's disallowed-raw-HTML tag denylist so those
     * tags render as inert text instead of active markup (tagfilter extension).
     * Broad XSS protection remains the Security layer's responsibility.
     *
     * @param string $markup
     * @return string
     */
    protected function filterDisallowedRawHtml($markup)
    {
        return preg_replace(
            '#<(/?(?:title|textarea|style|xmp|iframe|noembed|noframes|script|plaintext)\b)#i',
            '&lt;$1',
            (string) $markup
        );
    }

    /**
     * GFM extended autolinks: turn bare `www.` URLs and email addresses into
     * links. Runs on unmarked text only (segments outside other inlines), so it
     * never relinks inside an existing link, code span, or raw HTML.
     *
     * @param string $text
     * @return string
     */
    protected function unmarkedText($text)
    {
        $text = parent::unmarkedText($text);

        if ($this->gfm_autolinks && !$this->inside_link) {
            $text = $this->autolinkExtended((string) $text);
        }

        return $text;
    }

    /**
     * Track when we're rendering inside a link label so the extended autolink
     * stands down there. Parsedown blocks nested markdown/`<>` links via the
     * link element's `nonNestables` (['Url', 'Link']), but the GFM extended
     * autolink runs in unmarkedText() and would otherwise bypass that and
     * double-wrap an email or URL used as the link text, e.g.
     * `[bob@example.com](mailto:bob@example.com)` (getgrav/grav#4191). Honor the
     * same suppression by watching for those non-nestables.
     *
     * @param string     $text
     * @param array<int, string> $nonNestables
     * @return string
     */
    public function line($text, $nonNestables = []): string
    {
        $previous = $this->inside_link;
        if (!$this->inside_link && $nonNestables
            && (in_array('Link', $nonNestables, true) || in_array('Url', $nonNestables, true))) {
            $this->inside_link = true;
        }

        try {
            return parent::line($text, $nonNestables);
        } finally {
            $this->inside_link = $previous;
        }
    }

    /**
     * @param string $text
     * @return string
     */
    protected function autolinkExtended($text)
    {
        // Cheap gate: the pattern can only match text containing "www." or "@".
        // unmarkedText() runs once per text fragment, so skipping the regex for
        // the common case (neither present) is a large win on real documents.
        if (strpos($text, '@') === false && stripos($text, 'www.') === false) {
            return $text;
        }

        return preg_replace_callback(
            $this->autolink_regex,
            function ($matches) {
                [$token, $trailing] = $this->trimAutolinkTrailing($matches[0]);

                return $this->autolinkMarkup($token) . $trailing;
            },
            (string) $text
        );
    }

    /**
     * The link for a `www.` URL or an email address found in the text.
     *
     * @param string $token
     * @return string
     */
    protected function autolinkMarkup($token)
    {
        // A backslash escape stands for its character, and an entity stays one.
        $token = preg_replace('~\\\\([!-/:-@\[-`{-\~])~', '$1', (string) $token);
        $token = htmlspecialchars($token, ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8', false);
        $scheme = stripos($token, 'www.') === 0 ? 'http://' : 'mailto:';

        return '<a href="' . $scheme . $token . '">' . $token . '</a>';
    }

    /**
     * Strip trailing punctuation (and unbalanced closing parens) from an
     * autolink token, matching GFM behavior. Returns [linked, trailing].
     *
     * @param string $token
     * @return array
     */
    protected function trimAutolinkTrailing($token)
    {
        // Find the cut point first and cut once: peeling one character per pass
        // re-copies (and re-counts) the whole token, quadratic on a long run.
        // A backslash at the end belongs to a cut character, as in `\*www.example.com/a\*`.
        $linked = rtrim($token, '?!.,:*_~\\');
        $unbalanced = substr_count($linked, ')') - substr_count($linked, '(');
        if ($unbalanced > 0) {
            $end = strlen($linked);
            while ($unbalanced-- > 0 && $end > 0 && $linked[$end - 1] === ')') {
                $end--;
                if ($end > 0 && $linked[$end - 1] === '\\') {
                    $end--;
                }
            }
            $linked = substr($linked, 0, $end);
        }

        return [$linked, substr($token, strlen($linked))];
    }

    /**
     * Header-less tables (opt-in, non-GFM): a table that starts directly with
     * the alignment/divider row, with no header row above it. Emits a
     * `<tbody>`-only table. The standard GFM header+divider table is handled by
     * the parent unchanged; this only kicks in when the parent declines.
     *
     * @param array      $Line
     * @param array|null $Block
     * @return array|null
     */
    protected function blockTable($Line, ?array $Block = null)
    {
        $table = parent::blockTable($Line, $Block);
        if ($table !== null || !$this->table_headerless) {
            return $table;
        }

        // Only when there is no live header paragraph to consume above the
        // divider (start of document, after a blank line, or a different block).
        // A live paragraph above is left intact rather than split.
        if (isset($Block) && !isset($Block['type']) && !isset($Block['interrupted'])) {
            return null;
        }

        $text = (string)$Line['text'];
        if (!str_contains($text, '|') || rtrim($text, ' -:|') !== '') {
            return null;
        }

        // Placeholder <thead> keeps the parent's blockTableContinue() happy (it
        // appends rows to index 1); blockTableComplete() strips it afterwards.
        return [
            'alignments' => $this->parseTableAlignments($text),
            'headerless' => true,
            'element' => [
                'name' => 'table',
                'handler' => 'elements',
                'text' => [
                    ['name' => 'thead', 'handler' => 'elements', 'text' => []],
                    ['name' => 'tbody', 'handler' => 'elements', 'text' => []],
                ],
            ],
        ];
    }

    /**
     * Captures two opt-in trailing lines that immediately follow a table and
     * attaches them to the block (blockTableComplete() renders them):
     *  - a `[Caption]` line  -> `<caption>`
     *  - a `{.class #id}` (or kramdown `{:.class}`) line -> attributes on `<table>`
     * Everything else defers to the parent row parser.
     *
     * @param array $Line
     * @param array $Block
     * @return array|null
     */
    protected function blockTableContinue($Line, array $Block)
    {
        if (!isset($Block['interrupted'])) {
            $trimmed = trim((string)$Line['text']);

            if ($this->table_captions && !isset($Block['caption'])
                && $trimmed !== '' && $trimmed[0] === '['
                && preg_match('/^\[(.+?)\](?:\[.+?\])?$/', $trimmed, $m)) {
                $Block['caption'] = $m[1];

                return $Block;
            }

            if ($this->table_attributes && !isset($Block['table_attributes'])
                && $trimmed !== '' && $trimmed[0] === '{') {
                $attributes = $this->parseTableAttributes($trimmed);
                if ($attributes !== null) {
                    $Block['table_attributes'] = $attributes;

                    return $Block;
                }
            }

            if ($this->table_multiline) {
                $continues = $trimmed !== '' && str_ends_with($trimmed, '\\');

                // A previous row armed continuation: merge this line's cells
                // column-wise into the last row instead of starting a new one.
                if (!empty($Block['table_continue'])) {
                    $cells = $this->parseTableRowCells($continues ? rtrim(substr($trimmed, 0, -1)) : $trimmed);
                    $Block = $this->mergeTableContinuation($Block, $cells);
                    $Block['table_continue'] = $continues;

                    return $Block;
                }

                // A normal row that ends in `\` opts into continuation: let the
                // parent build the row from the de-backslashed line, then arm it.
                if ($continues && str_contains($trimmed, '|')) {
                    $LineStripped = $Line;
                    $LineStripped['text'] = rtrim(substr(rtrim((string)$Line['text']), 0, -1));
                    $result = parent::blockTableContinue($LineStripped, $Block);
                    if ($result !== null) {
                        $result['table_continue'] = true;

                        return $result;
                    }
                }
            }
        }

        return parent::blockTableContinue($Line, $Block);
    }

    /**
     * Split a table row into its trimmed cell strings (mirrors the parent's
     * cell-extraction regex so continuation rows tokenize identically).
     *
     * @param string $text
     * @return array
     */
    private function parseTableRowCells(string $text)
    {
        $row = trim(trim($text), '|');
        preg_match_all('/(?:(\\\\[|])|[^|`]|`[^`]+`|`)+/', $row, $matches);

        return array_map('trim', $matches[0]);
    }

    /**
     * Append a continuation row's cells onto the last body row, joining each
     * non-empty cell to the one above it with a `<br>` (multi-line cells).
     *
     * @param array $Block
     * @param array $cells
     * @return array
     */
    private function mergeTableContinuation(array $Block, array $cells)
    {
        // Rows live in the tbody section (index 1 in the parent's layout).
        if (!isset($Block['element']['text'][1]['text']) || !is_array($Block['element']['text'][1]['text'])) {
            return $Block;
        }
        $rows = &$Block['element']['text'][1]['text'];
        $last = count($rows) - 1;
        if ($last < 0 || !isset($rows[$last]['text']) || !is_array($rows[$last]['text'])) {
            unset($rows);

            return $Block;
        }

        $tds = &$rows[$last]['text'];
        foreach ($cells as $i => $cell) {
            if ($cell === '' || !isset($tds[$i])) {
                continue;
            }
            $existing = (string)($tds[$i]['text'] ?? '');
            $tds[$i]['text'] = $existing === '' ? $cell : $existing . '<br>' . $cell;
        }
        unset($tds, $rows);

        return $Block;
    }

    /**
     * Finalize a parsed table: apply opt-in colspan, drop the placeholder
     * header of a header-less table, and inject a captured caption as the first
     * child (HTML requires `<caption>` to precede the rows). Standard GFM tables
     * with all extensions off pass through untouched.
     *
     * @param array $Block
     * @return array
     */
    protected function blockTableComplete(array $Block)
    {
        if (!isset($Block['element']['text']) || !is_array($Block['element']['text'])) {
            return $Block;
        }

        // Colspan: an empty cell merges into the cell on its left (incrementing
        // its colspan), the MultiMarkdown convention.
        if ($this->table_colspan) {
            foreach ($Block['element']['text'] as &$section) {
                if (!isset($section['text']) || !is_array($section['text'])) {
                    continue;
                }
                foreach ($section['text'] as &$row) {
                    if (isset($row['text']) && is_array($row['text'])) {
                        $row['text'] = $this->mergeColspanCells($row['text']);
                    }
                }
                unset($row);
            }
            unset($section);
        }

        // Header-less: remove the empty placeholder <thead> created in blockTable().
        if (!empty($Block['headerless'])) {
            $Block['element']['text'] = array_values(array_filter(
                $Block['element']['text'],
                static fn($section) => ($section['name'] ?? null) !== 'thead'
            ));
        }

        // Caption: prepend as the first child of the table.
        if (isset($Block['caption']) && $Block['caption'] !== '') {
            array_unshift($Block['element']['text'], [
                'name' => 'caption',
                'handler' => 'line',
                'text' => $Block['caption'],
            ]);
        }

        // Attributes: apply captured class/id to the <table> element itself.
        if (isset($Block['table_attributes']) && is_array($Block['table_attributes'])) {
            $attributes = $Block['element']['attributes'] ?? [];
            if (isset($Block['table_attributes']['class'])) {
                $existing = isset($attributes['class']) ? $attributes['class'] . ' ' : '';
                $attributes['class'] = $existing . $Block['table_attributes']['class'];
            }
            if (isset($Block['table_attributes']['id'])) {
                $attributes['id'] = $Block['table_attributes']['id'];
            }
            if ($attributes !== []) {
                $Block['element']['attributes'] = $attributes;
            }
        }

        return $Block;
    }

    /**
     * Parse a trailing `{.class #id}` / `{:.class #id}` line into a safe
     * attribute set for a `<table>`. Accepts the `.class` / `#id` shortcuts and
     * explicit `class="..."` / `id="..."` only (kramdown's leading colon is
     * optional); any other token rejects the whole line so literal `{...}`
     * content (Twig tags, prose) is never swallowed. Returns null when the line
     * is not a pure, recognised attribute block.
     *
     * @param string $line
     * @return array|null
     */
    private function parseTableAttributes(string $line)
    {
        if (!preg_match('/^\{:?\s*(.*?)\s*\}$/', $line, $m) || $m[1] === '') {
            return null;
        }
        $body = $m[1];

        // A valid token is `.name`, `#name`, or class="..."/id="..." (either quote).
        $token = '([.#][^\s"\'.#]+)|((?:class|id)\s*=\s*(?:"[^"]*"|\'[^\']*\'))';

        // If anything other than valid tokens / whitespace remains, this is not
        // an attribute line — defer so the content is rendered as-is.
        if (trim(preg_replace('/' . $token . '/', '', $body)) !== '') {
            return null;
        }

        preg_match_all('/' . $token . '/', $body, $tokens, PREG_SET_ORDER);

        $classes = [];
        $attributes = [];
        foreach ($tokens as $t) {
            $tok = $t[0];
            if ($tok[0] === '.') {
                $classes[] = substr($tok, 1);
            } elseif ($tok[0] === '#') {
                $attributes['id'] = substr($tok, 1);
            } else {
                [$key, $value] = explode('=', $tok, 2);
                $value = trim(trim($value), '"\'');
                if (trim($key) === 'class') {
                    $classes = array_merge($classes, preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY));
                } else {
                    $attributes['id'] = $value;
                }
            }
        }

        if ($classes !== []) {
            $attributes['class'] = implode(' ', $classes);
        }

        return $attributes !== [] ? $attributes : null;
    }

    /**
     * Parse a table divider row into a per-column alignment list (mirrors the
     * parent's inline logic so header-less tables align identically).
     *
     * @param string $divider
     * @return array
     */
    private function parseTableAlignments(string $divider)
    {
        $alignments = [];
        $divider = trim(trim($divider), '|');

        foreach (explode('|', $divider) as $cell) {
            $cell = trim($cell);
            if ($cell === '') {
                continue;
            }

            $alignment = null;
            if ($cell[0] === ':') {
                $alignment = 'left';
            }
            if (str_ends_with($cell, ':')) {
                $alignment = $alignment === 'left' ? 'center' : 'right';
            }

            $alignments[] = $alignment;
        }

        return $alignments;
    }

    /**
     * Merge empty cells into the preceding cell as colspan.
     *
     * @param array $cells
     * @return array
     */
    protected function mergeColspanCells(array $cells)
    {
        $merged = [];
        foreach ($cells as $cell) {
            $isEmpty = trim((string)($cell['text'] ?? '')) === '';
            if ($isEmpty && $merged !== []) {
                $last = count($merged) - 1;
                $span = (int)($merged[$last]['attributes']['colspan'] ?? 1) + 1;
                $merged[$last]['attributes']['colspan'] = (string)$span;
                continue;
            }
            $merged[] = $cell;
        }

        return $merged;
    }

    /**
     * For extending this class via plugins
     *
     * @param string $method
     * @param array $args
     * @return mixed|null
     */
    #[\ReturnTypeWillChange]
    public function __call($method, $args)
    {
        // 1. Legacy closure path (highest priority — must not be shadowed by the routing below).
        if (isset($this->plugins[$method]) === true) {
            return call_user_func_array($this->plugins[$method], $args);
        }

        // 2. Extension API: route the engine's block/inline dispatch to a registered handler object.
        if (str_starts_with($method, 'block')) {
            foreach (['Complete', 'Continue'] as $suffix) {
                if (str_ends_with($method, $suffix)) {
                    $handler = $this->block_handlers[substr($method, 5, -strlen($suffix))] ?? null;
                    if ($handler !== null) {
                        $fn = 'block' . $suffix;
                        return method_exists($handler, $fn) ? $handler->{$fn}(...$args) : null;
                    }
                }
            }
            $handler = $this->block_handlers[substr($method, 5)] ?? null;
            if ($handler !== null) {
                return method_exists($handler, 'block') ? $handler->block(...$args) : null;
            }
        } elseif (str_starts_with($method, 'inline')) {
            $handler = $this->inline_handlers[substr($method, 6)] ?? null;
            if ($handler !== null) {
                return method_exists($handler, 'inline') ? $handler->inline(...$args) : null;
            }
        }

        // 3. Legacy dynamic-property fallback.
        if (isset($this->{$method}) === true) {
            return call_user_func_array($this->{$method}, $args);
        }

        return null;
    }

    public function __set($name, $value)
    {
        if (is_callable($value)) {
            $this->plugins[$name] = $value;
        }

    }


}
