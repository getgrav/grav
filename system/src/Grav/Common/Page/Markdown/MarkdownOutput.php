<?php

/**
 * @package    Grav\Common\Page
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Page\Markdown;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Grav\Common\Grav;
use Grav\Common\Language\Language;
use Grav\Common\Page\Collection;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Twig\Twig;
use Grav\Common\Uri;
use Grav\Common\Utils;
use League\HTMLToMarkdown\Converter\TableConverter;
use League\HTMLToMarkdown\HtmlConverter;
use RocketTheme\Toolbox\Event\Event;
use Symfony\Component\Yaml\Yaml;
use Throwable;
use function count;
use function is_array;
use function is_string;
use function strlen;

/**
 * Renders a page as Markdown for AI agents and other text clients.
 *
 * Any routable page can be fetched as `<route>.md`, or with an
 * `Accept: text/markdown` request header. The output is rendered HTML
 * converted back to Markdown rather than the raw source file, so shortcodes,
 * content Twig, resolved image paths, page-relative links and modular
 * assembly all come out the way a browser would see them.
 *
 * The page is rendered through the theme exactly as for a browser and the
 * main content region of the result is converted, so a blog listing, a shop
 * or a product page whose content lives in the template reads as it
 * displays. Converting `page.content()` alone would miss all of that.
 *
 * The document has three parts, each switchable in `system.pages.markdown_output`:
 *
 *   1. A YAML frontmatter block: title, url, date, description, taxonomy
 *   2. The body: the main content region of the rendered page, with a
 *      `# Title` added only when the theme printed none
 *   3. A navigation section linking the parent, neighbouring and child pages
 *      by their own `.md` URLs, so an agent can walk the site without ever
 *      leaving Markdown
 *
 * A full page render is request-aware (login state, a cart, form nonces) and
 * Grav never caches it as HTML, so its Markdown is not cached either: each
 * request costs what the HTML page costs plus the conversion.
 *
 * @package Grav\Common\Page\Markdown
 */
class MarkdownOutput
{
    public const FORMAT = 'md';
    public const MIME = 'text/markdown';

    /**
     * Where a theme keeps the page's own content, tried in this order. The
     * first match wins; `<body>` less its chrome is the last resort.
     */
    protected const MAIN_REGION_QUERIES = [
        '//main',
        '//*[@role="main"]',
        '//*[@id="main"]',
        '//*[@id="content"]',
        '//*[@id="main-content"]',
        '//*[@id="body-wrapper"]',
        '//*[@id="body"]',
        '//*[@id="start"]',
    ];

    /** Page chrome that is never part of the content, wherever it sits. */
    protected const CHROME_QUERIES = [
        './/nav',
        './/aside',
        './/*[@role="navigation" or @role="banner" or @role="contentinfo" or @role="search" or @role="dialog" or @role="complementary"]',
        './/*[@aria-hidden="true"]',
        './/*[@hidden]',
    ];

    /** @var Grav */
    protected $grav;

    /** @var HtmlConverter|null */
    protected $converter;

    /**
     * @param Grav|null $grav
     */
    public function __construct(?Grav $grav = null)
    {
        $this->grav = $grav ?? Grav::instance();
    }

    /**
     * Whether Markdown output is switched on for this site.
     *
     * @return bool
     */
    public static function enabled(): bool
    {
        $grav = Grav::instance();
        if (!isset($grav['config'])) {
            return false;
        }

        return (bool)$grav['config']->get('system.pages.markdown_output.enabled', false);
    }

    /**
     * Whether the `X-Markdown-Tokens` response header is switched on.
     *
     * @return bool
     */
    public static function tokenHeaderEnabled(): bool
    {
        return static::enabled() && (bool)Grav::instance()['config']->get('system.pages.markdown_output.token_header', true);
    }

    /**
     * Rough token count for a piece of text, the same estimate Cloudflare's
     * `x-markdown-tokens` header gives: roughly four characters per token.
     *
     * @param string $text
     * @return int
     */
    public static function estimateTokens(string $text): int
    {
        return (int)ceil(strlen($text) / 4);
    }

    /**
     * The full Markdown document for a page.
     *
     * @param PageInterface|null $page
     * @return string
     */
    public function render(?PageInterface $page = null): string
    {
        $page = $page ?? $this->grav['page'];

        $parts = [];
        if ($this->option('frontmatter', true)) {
            $parts[] = $this->frontmatter($page);
        }
        $parts[] = $this->body($page);
        if ($this->option('links', true)) {
            $links = $this->links($page);
            if ($links !== '') {
                $parts[] = $links;
            }
        }

        return implode("\n\n", array_filter($parts, static fn($part) => $part !== '')) . "\n";
    }

    /**
     * The YAML frontmatter block for a page.
     *
     * @param PageInterface|null $page
     * @return string
     */
    public function frontmatter(?PageInterface $page = null): string
    {
        $page = $page ?? $this->grav['page'];

        /** @var Language $language */
        $language = $this->grav['language'];

        $data = [
            'title' => $page->title(),
            'url' => $page->canonical(),
            'markdown' => $this->url($page),
        ];

        if ($language->enabled()) {
            $data['lang'] = $page->language() ?: $language->getActive() ?: $language->getDefault();
        }

        $date = $this->editorialDate($page->header()->date ?? null, $page);
        if ($date !== null) {
            $data['date'] = $date;
        }

        $description = $this->description($page);
        if ($description !== '') {
            $data['description'] = $description;
        }

        $taxonomy = $page->taxonomy();
        if (is_array($taxonomy) && $taxonomy) {
            $data['taxonomy'] = $taxonomy;
        }

        // Lets a site add or change fields, such as an editorial `updated` date from its own header field.
        $event = new Event(['page' => $page, 'frontmatter' => $data]);
        $this->grav->fireEvent('onMarkdownOutputFrontmatter', $event);
        $data = is_array($event['frontmatter']) ? $event['frontmatter'] : $data;

        return "---\n" . Yaml::dump($data, 4, 2) . "---";
    }

    /**
     * A date from the page header, at the precision it was written with: `2025-01-04` stays a
     * calendar date, `2025-01-04 10:35` becomes ISO 8601 with the site's timezone offset. A page
     * without a date in its header gets none, rather than the date its file was last changed.
     *
     * @param mixed $value
     * @param PageInterface $page
     * @return string|null
     */
    public function editorialDate($value, PageInterface $page): ?string
    {
        if (is_int($value)) {
            // An unquoted YAML date is already a timestamp, at midnight UTC when it has no time.
            return gmdate('H:i:s', $value) === '00:00:00' ? gmdate('Y-m-d', $value) : date('c', $value);
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $timestamp = Utils::date2timestamp($value, $page->dateformat());
        if (!$timestamp) {
            return null;
        }

        return preg_match('/\d:\d\d/', $value) ? date('c', $timestamp) : date('Y-m-d', $timestamp);
    }

    /**
     * The Markdown body of a page: the main content region of the page as
     * the theme renders it.
     *
     * @param PageInterface|null $page
     * @return string
     */
    public function body(?PageInterface $page = null): string
    {
        $page = $page ?? $this->grav['page'];
        $title = trim((string)$page->title());

        $html = $this->renderPageHtml($page);
        $content = $html !== null ? $this->convert($this->mainRegion($html)) : '';

        // The theme usually prints the title itself; add it only when it did not.
        if ($title !== '' && !preg_match('/^# /m', $content)) {
            $content = '# ' . $title . ($content !== '' ? "\n\n" . $content : '');
        }

        return $content;
    }

    /**
     * The navigation section: parent, previous and next siblings, children.
     * Every link points at the page's `.md` URL.
     *
     * @param PageInterface|null $page
     * @return string
     */
    public function links(?PageInterface $page = null): string
    {
        $page = $page ?? $this->grav['page'];

        $lines = [];

        $parent = $page->parent();
        if ($parent instanceof PageInterface && $parent->routable() && !$parent->root() && $parent->route() !== $page->route()) {
            $lines[] = '- Parent: ' . $this->link($parent);
        }

        $prev = $this->sibling($page, -1);
        if ($prev) {
            $lines[] = '- Previous: ' . $this->link($prev);
        }

        $next = $this->sibling($page, 1);
        if ($next) {
            $lines[] = '- Next: ' . $this->link($next);
        }

        $children = $page->children();
        if ($children instanceof Collection) {
            $children = $children->pages()->published()->routable();
            $max = (int)$this->option('max_links', 100);
            $total = count($children);
            if ($total > 0) {
                $lines[] = '- Children:';
                $shown = 0;
                foreach ($children as $child) {
                    if ($max > 0 && $shown >= $max) {
                        $lines[] = '  - ' . ($total - $shown) . ' more pages not listed';
                        break;
                    }
                    $lines[] = '  - ' . $this->link($child);
                    $shown++;
                }
            }
        }

        if (!$lines) {
            return '';
        }

        return "---\n\n## Navigation\n\n" . implode("\n", $lines);
    }

    /**
     * The absolute `.md` URL of a page. The home page is `/index.md`.
     *
     * @param PageInterface|null $page
     * @return string
     */
    public function url(?PageInterface $page = null): string
    {
        $page = $page ?? $this->grav['page'];

        // A page with no route of its own (a plugin's stand-in page at the
        // site root) has nothing to carry the extension.
        if (!$page->home() && trim((string)parse_url($page->url(true), PHP_URL_PATH), '/') === '') {
            return $page->url(true);
        }

        return $page->url(true, false, true, false, self::FORMAT);
    }

    /**
     * Convert a fragment of rendered HTML to Markdown.
     *
     * @param string $html
     * @return string
     */
    public function convert(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        // Inline SVG (icons, heading anchors) has no Markdown form, and an
        // anchor left empty by that removal would come out as `[](#id)`.
        $html = preg_replace('/<svg\b[^>]*>.*?<\/svg>/is', '', $html) ?? $html;
        $html = preg_replace('/<a\b[^>]*>(?:\s|&nbsp;)*<\/a>/i', '', $html) ?? $html;

        if ($this->option('absolute_urls', true)) {
            $html = $this->absoluteUrls($html);
        }

        try {
            $markdown = $this->converter()->convert($html);
        } catch (Throwable $e) {
            $this->grav['log']->warning('Markdown output: could not convert HTML: ' . $e->getMessage());

            return trim(strip_tags($html));
        }

        // Lines holding only whitespace, and runs of blank lines, say nothing a
        // single blank line does not. Outside fenced code, a heading that
        // picked up a stray leading space from the HTML loses it.
        $markdown = preg_replace('/^[ \t]+$/m', '', $markdown) ?? $markdown;
        $markdown = $this->outsideFences($markdown, static fn(string $text): string => preg_replace('/^ {1,3}(?=#{1,6} )/m', '', $text) ?? $text);
        $markdown = preg_replace("/\n{3,}/", "\n\n", $markdown) ?? $markdown;

        return trim($markdown);
    }

    /**
     * Render a page through the theme as HTML, the way a browser request
     * would get it. Rendering another page than the current one swaps it
     * into the container for the duration, since site templates and plugin
     * hooks read `grav.page`.
     *
     * @param PageInterface $page
     * @return string|null Null when the render failed
     */
    protected function renderPageHtml(PageInterface $page): ?string
    {
        $grav = $this->grav;
        if (!isset($grav['twig'])) {
            return null;
        }

        /** @var Twig $twig */
        $twig = $grav['twig'];
        $current = isset($grav['page']) ? $grav['page'] : null;
        $swap = $current !== $page;
        $format = $page->templateFormat();

        try {
            if ($swap) {
                unset($grav['page']);
                $grav['page'] = $page;
            }

            $html = $twig->processSite('html');
        } catch (Throwable $e) {
            $grav['log']->warning('Markdown output: could not render ' . $page->route() . ' as HTML: ' . $e->getMessage());
            $html = null;
        } finally {
            // processSite() stamps its format on the page; the response is still Markdown.
            $page->templateFormat($format);
            if ($swap) {
                unset($grav['page']);
                $grav['page'] = $current;
            }
        }

        return is_string($html) ? $html : null;
    }

    /**
     * The part of a full HTML page that is the page's own content: the
     * theme's `<main>` (or one of its usual stand-ins) with navigation,
     * sidebars and other chrome removed; failing that, `<body>` without its
     * header, footer and navigation.
     *
     * @param string $html
     * @return string
     */
    public function mainRegion(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return $html;
        }

        $xpath = new DOMXPath($document);
        $region = null;
        foreach (self::MAIN_REGION_QUERIES as $query) {
            $nodes = $xpath->query($query);
            if ($nodes && $nodes->length > 0) {
                $region = $nodes->item(0);
                break;
            }
        }

        if ($region === null) {
            $articles = $xpath->query('//article');
            if ($articles && $articles->length === 1) {
                $region = $articles->item(0);
            }
        }

        $bodyFallback = false;
        if ($region === null) {
            $body = $xpath->query('//body');
            $region = $body && $body->length > 0 ? $body->item(0) : $document->documentElement;
            $bodyFallback = true;
        }

        if (!$region instanceof DOMNode) {
            return $html;
        }

        $remove = [];
        foreach (self::CHROME_QUERIES as $query) {
            foreach ($xpath->query($query, $region) ?: [] as $node) {
                $remove[] = $node;
            }
        }
        if ($bodyFallback) {
            // Page header and footer are chrome only when they belong to the body itself.
            foreach ($xpath->query('./header | ./footer | ./*/header[.//nav] | ./*/footer', $region) ?: [] as $node) {
                $remove[] = $node;
            }
        }
        foreach ($remove as $node) {
            if ($node->parentNode) {
                $node->parentNode->removeChild($node);
            }
        }

        $this->blockWrappersToDivs($xpath, $region);
        $this->unwrapBlockLinks($xpath, $region);
        $this->breakBeforeHeadings($xpath, $region);

        $inner = '';
        foreach ($region->childNodes as $child) {
            $inner .= $document->saveHTML($child);
        }

        return $inner;
    }

    /**
     * A card is usually one `<a>` around a heading, an image and a paragraph,
     * and Markdown has no link that wraps blocks: the converter would put the
     * whole card inside `[...]()`. The blocks are lifted out of the anchor and
     * the anchor is left after them holding just the card's title.
     *
     * @param DOMXPath $xpath
     * @param DOMNode $region
     * @return void
     */
    protected function unwrapBlockLinks(DOMXPath $xpath, DOMNode $region): void
    {
        $blocks = 'h1 or h2 or h3 or h4 or h5 or h6 or p or div or ul or ol or table or section or article or figure or blockquote or pre';
        $anchors = $xpath->query('.//a[.//*[self::' . str_replace(' or ', ' or self::', $blocks) . ']]', $region);
        if (!$anchors) {
            return;
        }

        $list = [];
        foreach ($anchors as $anchor) {
            $list[] = $anchor;
        }
        // Innermost first, so a card inside a card is handled before its parent.
        foreach (array_reverse($list) as $anchor) {
            if (!$anchor instanceof DOMElement || !$anchor->parentNode) {
                continue;
            }

            $heading = $xpath->query('.//h1 | .//h2 | .//h3 | .//h4 | .//h5 | .//h6', $anchor);
            $label = $heading && $heading->length > 0 ? $heading->item(0)->textContent : $anchor->textContent;
            $label = trim(preg_replace('/\s+/', ' ', (string)$label) ?? '');
            if (mb_strlen($label) > 80) {
                $label = rtrim(mb_substr($label, 0, 79)) . '…';
            }

            while ($anchor->firstChild) {
                $anchor->parentNode->insertBefore($anchor->firstChild, $anchor);
            }
            if ($label === '') {
                $anchor->parentNode->removeChild($anchor);
                continue;
            }

            $anchor->appendChild($anchor->ownerDocument->createTextNode($label));
            $paragraph = $anchor->ownerDocument->createElement('p');
            $anchor->parentNode->insertBefore($paragraph, $anchor);
            $paragraph->appendChild($anchor);
        }
    }

    /**
     * The converter knows nothing of HTML5 sectioning elements and strips
     * them, so the text of a `<header>` runs straight into whatever block
     * follows it. As `<div>`s they keep their line breaks.
     *
     * @param DOMXPath $xpath
     * @param DOMNode $region
     * @return void
     */
    protected function blockWrappersToDivs(DOMXPath $xpath, DOMNode $region): void
    {
        $wrappers = $xpath->query('.//header | .//footer | .//section | .//article | .//main | .//figure | .//details | .//summary | .//address | .//hgroup', $region);
        if (!$wrappers) {
            return;
        }

        $list = [];
        foreach ($wrappers as $node) {
            $list[] = $node;
        }
        foreach ($list as $node) {
            if (!$node instanceof DOMElement || !$node->parentNode) {
                continue;
            }
            $div = $node->ownerDocument->createElement('div');
            while ($node->firstChild) {
                $div->appendChild($node->firstChild);
            }
            $node->parentNode->replaceChild($div, $node);
        }
    }

    /**
     * A heading that follows inline content in the same parent (a date
     * `<span>` before the post title, say) would come out of the converter on
     * the same line as that text, which is no heading in Markdown. A line
     * break in front of it keeps it a heading.
     *
     * @param DOMXPath $xpath
     * @param DOMNode $region
     * @return void
     */
    protected function breakBeforeHeadings(DOMXPath $xpath, DOMNode $region): void
    {
        $headings = $xpath->query('.//h1 | .//h2 | .//h3 | .//h4 | .//h5 | .//h6', $region);
        if (!$headings) {
            return;
        }

        foreach ($headings as $heading) {
            $previous = $heading->previousSibling;
            while ($previous && $previous->nodeType === XML_TEXT_NODE && trim($previous->textContent) === '') {
                $previous = $previous->previousSibling;
            }
            if ($previous === null) {
                continue;
            }

            $inline = $previous->nodeType === XML_TEXT_NODE
                || ($previous instanceof DOMElement && !in_array(strtolower($previous->nodeName), ['p', 'div', 'ul', 'ol', 'table', 'pre', 'blockquote', 'section', 'article', 'header', 'footer', 'figure', 'hr', 'br', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'dl', 'form', 'nav', 'aside', 'main'], true));
            if ($inline && trim($previous->textContent) !== '') {
                $heading->parentNode?->insertBefore($heading->ownerDocument->createElement('br'), $heading);
            }
        }
    }

    /**
     * A Markdown link to a page: `[Title](https://site/route.md)`.
     *
     * @param PageInterface $page
     * @return string
     */
    protected function link(PageInterface $page): string
    {
        $title = trim((string)$page->title());
        $title = str_replace(['[', ']'], ['\\[', '\\]'], $title);

        return '[' . ($title !== '' ? $title : $page->slug()) . '](' . $this->url($page) . ')';
    }

    /**
     * The neighbouring page in reading order: the one listed just before or
     * just after this page in the parent's own collection when the parent
     * defines one (a blog's posts in blog order), else in the parent's child
     * list.
     *
     * "Previous" here is the entry above this page in that listing and
     * "Next" the one below it, which is how a reader scanning the parent
     * page sees them. Page::prevSibling() answers the opposite way round.
     *
     * @param PageInterface $page
     * @param int $direction -1 for previous, 1 for next
     * @return PageInterface|null
     */
    protected function sibling(PageInterface $page, int $direction): ?PageInterface
    {
        $parent = $page->parent();
        if (!$parent instanceof PageInterface) {
            return null;
        }

        $path = $page->path();
        $ordered = null;

        try {
            $collection = $parent->collection('content', false);
            if ($collection instanceof Collection && $collection->offsetExists($path)) {
                $ordered = $collection;
            }
        } catch (Throwable $e) {
            $ordered = null;
        }

        if ($ordered === null) {
            $children = $parent->children();
            if (!$children instanceof Collection) {
                return null;
            }
            $ordered = $children->pages()->published()->routable();
        }

        $paths = array_keys($ordered->toArray());
        $index = array_search($path, $paths, true);
        if ($index === false || !isset($paths[$index + $direction])) {
            return null;
        }

        $sibling = $ordered->offsetGet($paths[$index + $direction]);
        if (!$sibling instanceof PageInterface || !$sibling->routable() || $sibling->route() === $page->route()) {
            return null;
        }

        return $sibling;
    }

    /**
     * A page's description: its metadata description if it has one, else its
     * summary as plain text.
     *
     * @param PageInterface $page
     * @return string
     */
    protected function description(PageInterface $page): string
    {
        $header = $page->header();
        $description = $header->metadata['description'] ?? null;
        if (is_string($description) && trim($description) !== '') {
            return trim($description);
        }

        $summary = (string)$page->summary(300, true);
        $summary = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($summary), ENT_QUOTES | ENT_HTML5)) ?? '');

        return $summary;
    }

    /**
     * Turn root-relative `href` and `src` attributes into absolute URLs so an
     * agent can follow them from wherever it stored the document.
     *
     * @param string $html
     * @return string
     */
    protected function absoluteUrls(string $html): string
    {
        /** @var Uri $uri */
        $uri = $this->grav['uri'];
        $base = rtrim((string)$uri->base(), '/');
        if ($base === '') {
            return $html;
        }

        return preg_replace('/\b(href|src)=(["\'])\/(?!\/)/i', '$1=$2' . $base . '/', $html) ?? $html;
    }

    /**
     * Apply a text transform to everything except fenced code blocks, whose
     * whitespace is content.
     *
     * @param string $markdown
     * @param callable $transform
     * @return string
     */
    protected function outsideFences(string $markdown, callable $transform): string
    {
        $chunks = preg_split('/(^[ \t]*(?:```|~~~)[^\n]*\n.*?^[ \t]*(?:```|~~~)[ \t]*$)/ms', $markdown, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($chunks)) {
            return $transform($markdown);
        }

        foreach ($chunks as $i => $chunk) {
            // Odd offsets are the captured fences.
            if ($i % 2 === 0) {
                $chunks[$i] = $transform($chunk);
            }
        }

        return implode('', $chunks);
    }

    /**
     * @return HtmlConverter
     */
    protected function converter(): HtmlConverter
    {
        if ($this->converter === null) {
            $this->converter = new HtmlConverter([
                'header_style' => 'atx',
                'strip_tags' => true,
                'hard_break' => true,
                'suppress_errors' => true,
                'preserve_comments' => false,
                'strip_placeholder_links' => true,
                'remove_nodes' => 'script style noscript template form button input select textarea iframe svg canvas video audio object embed',
            ]);
            $this->converter->getEnvironment()->addConverter(new TableConverter());
            $this->converter->getEnvironment()->addConverter(new PlainTextConverter());
        }

        return $this->converter;
    }

    /**
     * @param string $name
     * @param mixed $default
     * @return mixed
     */
    protected function option(string $name, $default = null)
    {
        return $this->grav['config']->get('system.pages.markdown_output.' . $name, $default);
    }
}
