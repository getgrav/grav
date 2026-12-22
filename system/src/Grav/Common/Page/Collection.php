<?php

/**
 * @package    Grav\Common\Page
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common\Page;

use Exception;
use Grav\Common\Grav;
use Grav\Common\Iterator;
use Grav\Common\Page\Interfaces\PageCollectionInterface;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Utils;
use InvalidArgumentException;
use function array_key_exists;
use function array_keys;
use function array_search;
use function count;
use function in_array;
use function is_array;
use function is_string;

/**
 * Class Collection
 * @package Grav\Common\Page
 * @implements PageCollectionInterface<string,Page>
 */
class Collection extends Iterator implements PageCollectionInterface
{
    /** @var Pages */
    protected $pages;
    /** @var array */
    protected $params;

    /** Pages loaded per query while a collection from the lazy page index is iterated. */
    private const PREFETCH_WINDOW = 100;

    /** @var string[]|null Item keys, kept to find the next pages to load while iterating. */
    private $prefetchKeys;

    /** @var array<string,int>|null Position of each key in $prefetchKeys. */
    private $prefetchPositions;

    /**
     * Collection constructor.
     *
     * @param array      $items
     * @param array      $params
     * @param Pages|null $pages
     */
    public function __construct($items = [], array $params = [], ?Pages $pages = null)
    {
        parent::__construct($items);

        $this->params = $params;
        $this->pages = $pages ?: Grav::instance()->offsetGet('pages');
    }

    /**
     * Get the collection params
     *
     * @return array
     */
    public function params()
    {
        return $this->params;
    }

    /**
     * Set parameters to the Collection
     *
     * @param array $params
     * @return $this
     */
    public function setParams(array $params)
    {
        $this->params = array_merge($this->params, $params);

        return $this;
    }

    /**
     * Add a single page to a collection
     *
     * @param PageInterface $page
     * @return $this
     */
    public function addPage(PageInterface $page)
    {
        $this->items[$page->path()] = ['slug' => $page->slug()];

        return $this;
    }

    /**
     * Add a page with path and slug
     *
     * @param string $path
     * @param string $slug
     * @return $this
     */
    public function add($path, $slug)
    {
        $this->items[$path] = ['slug' => $slug];

        return $this;
    }

    /**
     *
     * Create a copy of this collection
     *
     * @return static
     */
    public function copy()
    {
        return new static($this->items, $this->params, $this->pages);
    }

    /**
     *
     * Merge another collection with the current collection
     *
     * @param PageCollectionInterface $collection
     * @return $this
     */
    public function merge(PageCollectionInterface $collection)
    {
        foreach ($collection as $page) {
            $this->addPage($page);
        }

        return $this;
    }

    /**
     * Intersect another collection with the current collection
     *
     * @param PageCollectionInterface $collection
     * @return $this
     */
    public function intersect(PageCollectionInterface $collection)
    {
        // The items are keyed by the path of the page. Slugs are only unique within a folder.
        $this->items = array_intersect_key($this->items, $collection->toArray());

        return $this;
    }

    /**
     * Set current page.
     */
    public function setCurrent(string $path): void
    {
        reset($this->items);

        while (($key = key($this->items)) !== null && $key !== $path) {
            next($this->items);
        }
    }

    /**
     * Returns current page.
     *
     * @return PageInterface
     */
    #[\ReturnTypeWillChange]
    public function current()
    {
        $current = parent::key();

        // With the lazy page index, load this page and the next ones in one query
        // instead of one query per page.
        if ($this->pages->isLazilyIndexed($current)) {
            $this->prefetchFrom($current);
        }

        return $this->pages->get($current);
    }

    /**
     * Load a window of pages starting at the given item, when they come from the lazy page index.
     *
     * @param string $path
     * @return void
     */
    protected function prefetchFrom(string $path): void
    {
        if ($this->prefetchKeys === null || count($this->prefetchKeys) !== count($this->items) || !isset($this->prefetchPositions[$path])) {
            $this->prefetchKeys = array_map('strval', array_keys($this->items));
            $this->prefetchPositions = array_flip($this->prefetchKeys);
        }

        $position = $this->prefetchPositions[$path] ?? null;
        if ($position !== null) {
            $this->pages->prefetch(array_slice($this->prefetchKeys, $position, self::PREFETCH_WINDOW));
        }
    }

    /**
     * Returns current slug.
     *
     * @return mixed
     */
    #[\ReturnTypeWillChange]
    public function key()
    {
        $current = parent::current();

        return $current['slug'];
    }

    /**
     * Returns the value at specified offset.
     *
     * @param string $offset
     * @return PageInterface|null
     */
    #[\ReturnTypeWillChange]
    public function offsetGet($offset)
    {
        return $this->pages->get($offset) ?: null;
    }

    /**
     * Split collection into array of smaller collections.
     *
     * @param int $size
     * @return Collection[]
     */
    public function batch($size)
    {
        $chunks = array_chunk($this->items, $size, true);

        $list = [];
        foreach ($chunks as $chunk) {
            $list[] = new static($chunk, $this->params, $this->pages);
        }

        return $list;
    }

    /**
     * Remove item from the list.
     *
     * @param PageInterface|string|null $key
     * @return $this
     * @throws InvalidArgumentException
     */
    public function remove($key = null)
    {
        if ($key instanceof PageInterface) {
            $key = $key->path();
        } elseif (null === $key) {
            $key = (string)key($this->items);
        }
        if (!is_string($key)) {
            throw new InvalidArgumentException('Invalid argument $key.');
        }

        parent::remove($key);

        return $this;
    }

    /**
     * Reorder collection.
     *
     * @param string $by
     * @param string $dir
     * @param array|null  $manual
     * @param string|null $sort_flags
     * @return $this
     */
    public function order($by, $dir = 'asc', $manual = null, $sort_flags = null)
    {
        $this->items = $this->pages->sortCollection($this, $by, $dir, $manual, $sort_flags);

        return $this;
    }

    /**
     * Check to see if this item is the first in the collection.
     *
     * @param  string $path
     * @return bool True if item is first.
     */
    public function isFirst($path): bool
    {
        return $this->items && $path === array_key_first($this->items);
    }

    /**
     * Check to see if this item is the last in the collection.
     *
     * @param  string $path
     * @return bool True if item is last.
     */
    public function isLast($path): bool
    {
        return $this->items && $path === array_key_last($this->items);
    }

    /**
     * Gets the previous sibling based on current position.
     *
     * @param  string $path
     *
     * @return PageInterface  The previous item.
     */
    public function prevSibling($path)
    {
        return $this->adjacentSibling($path, -1);
    }

    /**
     * Gets the next sibling based on current position.
     *
     * @param  string $path
     *
     * @return PageInterface The next item.
     */
    public function nextSibling($path)
    {
        return $this->adjacentSibling($path, 1);
    }

    /**
     * Returns the adjacent sibling based on a direction.
     *
     * @param  string  $path
     * @param  int $direction either -1 or +1
     * @return PageInterface|Collection    The sibling item.
     */
    public function adjacentSibling($path, $direction = 1)
    {
        $values = array_keys($this->items);
        $keys = array_flip($values);

        if (array_key_exists($path, $keys)) {
            $index = $keys[$path] - $direction;

            return isset($values[$index]) ? $this->offsetGet($values[$index]) : $this;
        }

        return $this;
    }

    /**
     * Returns the item in the current position.
     *
     * @param  string $path the path the item
     * @return int|null The index of the current page, null if not found.
     */
    public function currentPosition($path): ?int
    {
        $pos = array_search($path, array_keys($this->items), true);

        return $pos !== false ? $pos : null;
    }

    /**
     * Returns the items between a set of date ranges of either the page date field (default) or
     * an arbitrary datetime page field where start date and end date are optional
     * Dates must be passed in as text that strtotime() can process
     * http://php.net/manual/en/function.strtotime.php
     *
     * @param string|null $startDate
     * @param string|null $endDate
     * @param string|null $field
     * @return $this
     * @throws Exception
     */
    public function dateRange($startDate = null, $endDate = null, $field = null)
    {
        $start = $startDate ? Utils::date2timestamp($startDate) : null;
        $end = $endDate ? Utils::date2timestamp($endDate) : null;

        // Without a custom field the page date is in the children index, so only
        // load the pages whose index entry lacks it (same rule as filterByPageFlag:
        // a hydrated page's live value wins over the frozen index value).
        $load = [];
        foreach ($this->items as $path => $info) {
            if ($field || !is_array($info) || !isset($info['date'])) {
                $load[] = $path;
            }
        }
        if ($load) {
            $this->pages->prefetch($load);
        }

        $date_range = [];
        foreach ($this->items as $path => $slug) {
            if (!$field && is_array($slug) && isset($slug['date']) && !$this->pages->isInstantiated($path)) {
                $date = $slug['date'];
            } else {
                $page = $this->pages->get($path);
                if (!$page) {
                    continue;
                }

                $date = $field ? Utils::strtotime($page->value($field)) : $page->date();
            }

            if ((!$start || $date >= $start) && (!$end || $date <= $end)) {
                $date_range[$path] = $slug;
            }
        }

        $this->items = $date_range;

        return $this;
    }

    /**
     * Keep the items whose page template matches. The template is read from the
     * children index while the page is still lazy, so filtering a large folder
     * by type doesn't load every page; a hydrated page's live template wins.
     *
     * @param callable(string):bool $match
     * @return $this
     */
    protected function filterByTemplate(callable $match)
    {
        $load = [];
        foreach ($this->items as $path => $info) {
            if (!is_array($info) || !isset($info['template'])) {
                $load[] = $path;
            }
        }
        if ($load) {
            $this->pages->prefetch($load);
        }

        $items = [];
        foreach ($this->items as $path => $info) {
            if (is_array($info) && isset($info['template']) && !$this->pages->isInstantiated($path)) {
                $template = (string)$info['template'];
            } else {
                $page = $this->pages->get($path);
                if ($page === null) {
                    continue;
                }
                $template = (string)$page->template();
            }
            if ($match($template)) {
                $items[$path] = $info;
            }
        }

        $this->items = $items;

        return $this;
    }

    /**
     * Filter items by a structural flag (visible, routable, published, module, page)
     * recorded in the children index at build time.
     *
     * Items carrying the stored flag are filtered without hydrating the page -
     * the whole point when the index is lazy, since navigation prunes a folder
     * to its visible children and would otherwise load every sibling. Items
     * without the stored flag (a collection built from taxonomy, say) fall back
     * to hydrating the page and asking it directly. The stored flags match what
     * the page would report, since page state is frozen in the cache at build.
     *
     * @param string $flag
     * @param bool $wanted
     * @return $this
     */
    protected function filterByPageFlag(string $flag, bool $wanted)
    {
        // Load in batches the pages the loop below has to ask directly.
        $load = [];
        foreach ($this->items as $path => $info) {
            if (!is_array($info) || !array_key_exists($flag, $info)) {
                $load[] = $path;
            }
        }
        if ($load) {
            $this->pages->prefetch($load);
        }

        $filtered = [];
        foreach ($this->items as $path => $info) {
            // Trust the stored index flag only while the page is still lazy — that
            // is the point of the index, letting navigation prune a folder without
            // loading every sibling. Once a page is hydrated its live flags are
            // authoritative: a plugin may have changed them at runtime (e.g. the
            // Login plugin's dynamic page visibility toggles visible() per request
            // based on the current user's access), and the frozen index flag would
            // otherwise mask that. See getgrav/grav#4201.
            if (is_array($info) && array_key_exists($flag, $info) && !$this->pages->isInstantiated($path)) {
                $value = (bool)$info[$flag];
            } else {
                $page = $this->pages->get($path);
                if ($page === null) {
                    continue;
                }
                $value = $this->pageFlagValue($page, $flag);
            }
            if ($value === $wanted) {
                $filtered[$path] = $info;
            }
        }
        $this->items = $filtered;

        return $this;
    }

    /**
     * Read a structural flag directly from a hydrated page (fallback path).
     *
     * @param PageInterface $page
     * @param string $flag
     * @return bool
     */
    protected function pageFlagValue(PageInterface $page, string $flag): bool
    {
        return match ($flag) {
            'visible' => $page->visible(),
            'routable' => $page->routable(),
            'published' => $page->published(),
            'module' => $page->isModule(),
            'page' => $page->isPage(),
            default => false,
        };
    }

    /**
     * Creates new collection with only visible pages
     *
     * @return Collection The collection with only visible pages
     */
    public function visible()
    {
        return $this->filterByPageFlag('visible', true);
    }

    /**
     * Creates new collection with only non-visible pages
     *
     * @return Collection The collection with only non-visible pages
     */
    public function nonVisible()
    {
        return $this->filterByPageFlag('visible', false);
    }

    /**
     * Creates new collection with only pages
     *
     * @return Collection The collection with only pages
     */
    public function pages()
    {
        return $this->filterByPageFlag('module', false);
    }

    /**
     * Creates new collection with only modules
     *
     * @return Collection The collection with only modules
     */
    public function modules()
    {
        return $this->filterByPageFlag('module', true);
    }

    /**
     * Alias of pages()
     *
     * @return Collection The collection with only non-module pages
     */
    public function nonModular()
    {
        $this->pages();

        return $this;
    }

    /**
     * Alias of modules()
     *
     * @return Collection The collection with only modules
     */
    public function modular()
    {
        $this->modules();

        return $this;
    }

    /**
     * Creates new collection with only translated pages
     *
     * @return Collection The collection with only published pages
     * @internal
     */
    public function translated()
    {
        // Without multi-language support every page is translated, but a folder
        // without a page file is not a page. The index knows which is which, so
        // there is no need to load any page.
        if (!Grav::instance()['language']->enabled()) {
            return $this->filterByPageFlag('page', true);
        }

        $published = [];
        $this->pages->prefetch(array_keys($this->items));

        foreach ($this->items as $path => $slug) {
            $page = $this->pages->get($path);
            if ($page !== null && $page->translated()) {
                $published[$path] = $slug;
            }
        }
        $this->items = $published;

        return $this;
    }

    /**
     * Creates new collection with only untranslated pages
     *
     * @return Collection The collection with only non-published pages
     * @internal
     */
    public function nonTranslated()
    {
        // Without multi-language support only the folders without a page file
        // are left, see translated().
        if (!Grav::instance()['language']->enabled()) {
            return $this->filterByPageFlag('page', false);
        }

        $published = [];
        $this->pages->prefetch(array_keys($this->items));

        foreach ($this->items as $path => $slug) {
            $page = $this->pages->get($path);
            if ($page !== null && !$page->translated()) {
                $published[$path] = $slug;
            }
        }
        $this->items = $published;

        return $this;
    }

    /**
     * Creates new collection with only published pages
     *
     * @return Collection The collection with only published pages
     */
    public function published()
    {
        return $this->filterByPageFlag('published', true);
    }

    /**
     * Creates new collection with only non-published pages
     *
     * @return Collection The collection with only non-published pages
     */
    public function nonPublished()
    {
        return $this->filterByPageFlag('published', false);
    }

    /**
     * Creates new collection with only routable pages
     *
     * @return Collection The collection with only routable pages
     */
    public function routable()
    {
        return $this->filterByPageFlag('routable', true);
    }

    /**
     * Creates new collection with only non-routable pages
     *
     * @return Collection The collection with only non-routable pages
     */
    public function nonRoutable()
    {
        return $this->filterByPageFlag('routable', false);
    }

    /**
     * Creates new collection with only pages of the specified type
     *
     * @param string $type
     * @return Collection The collection
     */
    public function ofType($type)
    {
        return $this->filterByTemplate(static fn(string $template): bool => $template === $type);
    }

    /**
     * Creates new collection with only pages of one of the specified types
     *
     * @param string[] $types
     * @return Collection The collection
     */
    public function ofOneOfTheseTypes($types)
    {
        return $this->filterByTemplate(static fn(string $template): bool => in_array($template, $types, true));
    }

    /**
     * Creates new collection excluding pages of the specified type(s)
     *
     * @param string|string[] $type
     * @return Collection The collection
     */
    public function notOfType($type)
    {
        $types = (array) $type;

        return $this->filterByTemplate(static fn(string $template): bool => !in_array($template, $types, true));
    }

    /**
     * Creates new collection with only pages of one of the specified access levels
     *
     * @param array $accessLevels
     * @return Collection The collection
     */
    public function ofOneOfTheseAccessLevels($accessLevels)
    {
        $items = [];
        $this->pages->prefetch(array_keys($this->items));

        foreach ($this->items as $path => $slug) {
            $page = $this->pages->get($path);

            if ($page !== null && isset($page->header()->access)) {
                if (is_array($page->header()->access)) {
                    //Multiple values for access
                    $valid = false;

                    foreach ($page->header()->access as $index => $accessLevel) {
                        if (is_array($accessLevel)) {
                            // Nested rule (`site: {login: true}`): the level is the rule's name (`site.login` or `login`), not its value.
                            foreach ($accessLevel as $innerIndex => $innerAccessLevel) {
                                if (Utils::isPositive($innerAccessLevel)
                                    && (in_array("{$index}.{$innerIndex}", $accessLevels, true)
                                        || in_array((string)$innerIndex, $accessLevels, true))
                                ) {
                                    $valid = true;
                                }
                            }
                        } else {
                            if (in_array($index, $accessLevels, false)) {
                                $valid = true;
                            }
                        }
                    }
                    if ($valid) {
                        $items[$path] = $slug;
                    }
                } else {
                    //Single value for access
                    if (in_array($page->header()->access, $accessLevels, true)) {
                        $items[$path] = $slug;
                    }
                }
            }
        }

        $this->items = $items;

        return $this;
    }

    /**
     * Get the extended version of this Collection with each page keyed by route
     *
     * @return array
     * @throws Exception
     */
    public function toExtendedArray()
    {
        $items  = [];
        $this->pages->prefetch(array_keys($this->items));
        foreach ($this->items as $path => $slug) {
            $page = $this->pages->get($path);

            if ($page !== null) {
                $items[$page->route()] = $page->toArray();
            }
        }
        return $items;
    }
}
