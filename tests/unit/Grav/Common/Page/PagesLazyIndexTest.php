<?php

use Codeception\Util\Fixtures;
use Grav\Common\Cache;
use Grav\Common\Grav;
use Grav\Common\Language\Language;
use Grav\Common\Page\Collection;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Page\Page;
use Grav\Common\Page\PageIndexStore;
use Grav\Common\Page\Pages;
use Grav\Common\Security;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;

/**
 * With system.pages.lazy_index the pages load from a per-page SQLite index instead of one cache
 * blob. These tests pin that a lazily loaded site answers exactly like the blob one, that
 * collections and full walks load their pages and children lists in batches instead of one query
 * per page, and that 'auto' only turns the index on for sites above the page threshold.
 */
class PagesLazyIndexTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav */
    protected $grav;

    /** @var string */
    protected $root;

    /** @var string */
    protected $pagesDir;

    /** @var string[] */
    protected $scanFilesBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('The lazy page index needs pdo_sqlite.');
        }

        $grav = Fixtures::get('grav');
        $this->grav = $grav();

        $config = $this->grav['config'];
        $config->set('system.cache.enabled', true);
        $config->set('system.cache.check.method', 'file');
        $config->set('system.cache.check.interval', 0);
        $config->set('system.languages.supported', []);
        $config->set('system.home.alias', '/home');
        $config->set('site.taxonomies', ['category', 'tag']);
        $this->grav['language']->setLanguages([]);
        $this->grav['language']->init();

        $cache = new class($this->grav) extends \TestCache {
            /** @var array<string,mixed> */
            public $store = [];

            public function fetch($id)
            {
                return $this->store[$id] ?? false;
            }

            public function save($id, $data, $lifetime = null)
            {
                $this->store[$id] = $data;
            }

            public function fetchShared($id)
            {
                return $this->fetch($id);
            }

            public function saveShared($id, $data, $lifetime = null)
            {
                $this->save($id, $data, $lifetime);
            }

            public function delete($id)
            {
                unset($this->store[$id]);

                return true;
            }
        };
        unset($this->grav['cache']);
        $this->grav['cache'] = $cache;

        $this->root = sys_get_temp_dir() . '/grav-lazy-index-' . bin2hex(random_bytes(4));
        $this->pagesDir = $this->root . '/pages';
        $this->writePage('01.home/default.md', ['title' => 'Home']);
        $this->writePage('02.blog/blog.md', ['title' => 'Blog', 'content' => ['items' => '@self.children', 'order' => ['by' => 'date', 'dir' => 'desc']]]);
        foreach (range(1, 12) as $i) {
            $this->writePage(sprintf('02.blog/post-%02d/item.md', $i), [
                'title' => sprintf('Post %02d', $i),
                'date' => sprintf('2026-01-%02d', 13 - $i),
                'taxonomy' => ['category' => ['blog'], 'tag' => $i % 2 ? ['odd'] : ['even']],
            ]);
        }
        $this->writePage('02.blog/post-03/gallery/default.md', ['title' => 'Gallery', 'taxonomy' => ['category' => ['blog']]]);
        $this->writePage('02.blog/draft/item.md', ['title' => 'Draft', 'published' => false, 'taxonomy' => ['category' => ['blog']]]);
        $this->writePage('03.landing/modular.md', ['title' => 'Landing']);
        $this->writePage('03.landing/_hero/hero.md', ['title' => 'Hero']);
        $this->writePage('03.landing/_features/features.md', ['title' => 'Features']);
        $this->writePage('04.about/default.md', ['title' => 'About', 'slug' => 'about-us']);
        $this->writePage('04.about/team/default.md', ['title' => 'Team']);

        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $locator->addPath('page', '', $this->pagesDir, false);

        $this->scanFilesBefore = glob($this->scanDir() . '/*') ?: [];
    }

    protected function tearDown(): void
    {
        if ($this->root) {
            foreach (array_diff(glob($this->scanDir() . '/*') ?: [], $this->scanFilesBefore) as $file) {
                @unlink($file);
            }
            $this->removeDir($this->root);
        }

        parent::tearDown();
    }

    public function testLazyRequestAnswersLikeTheBlob(): void
    {
        $blob = $this->snapshot($this->request(false));
        $this->request(false);

        $this->grav['cache']->store = [];
        $this->request(true);
        $pages = $this->request(true);
        self::assertSame('lazy', $pages->getIndexStats()['mode'], 'The second lazy request reads the index store');

        self::assertSame($blob, $this->snapshot($pages));
    }

    public function testIteratingAllPagesLoadsThemInBatches(): void
    {
        $this->request(true);
        $pages = $this->countingRequest();

        $count = 0;
        foreach ($pages->all() as $page) {
            self::assertInstanceOf(PageInterface::class, $page);
            $count++;
        }

        self::assertSame(21, $count);
        self::assertSame(0, $pages->singleLoads, 'No page was loaded with its own query');
        self::assertGreaterThan(0, $pages->batches);
    }

    public function testAllLoadsChildrenListsALevelAtATime(): void
    {
        $this->request(true);
        $pages = $this->countingRequest();

        $pages->all();

        self::assertSame(0, $pages->childListReads, 'No children list was read with its own query');
        self::assertSame(1, $pages->getIndexStats()['hydrated'], 'Walking the tree loaded no pages beyond the root');
    }

    public function testDescendantsAreFilteredWithoutLoadingEveryPage(): void
    {
        $this->request(false);
        $expected = $this->descendants($this->request(false));

        $this->grav['cache']->store = [];
        $this->request(true);
        $pages = $this->request(true);

        $collection = $pages->getCollection(['items' => ['@page.descendants' => '/blog'], 'order' => ['by' => 'date', 'dir' => 'desc'], 'limit' => 3]);

        // At most the root and /blog itself: the published and module filters and the date
        // sort used the flags and dates stored in the children index.
        self::assertLessThanOrEqual(2, $pages->getIndexStats()['hydrated']);
        self::assertSame(array_slice($expected, 0, 3), $this->titles($collection));
    }

    /**
     * A folder without a page file is not a page, so a page's collection leaves it out whether or not
     * the site has languages configured (getgrav/grav#4479).
     *
     * @dataProvider providerFoldersWithoutAPageFile
     */
    public function testCollectionLeavesOutFoldersWithoutAPageFile(array $languages, bool $lazy): void
    {
        $this->writePage('02.blog/archive/2025/old-post/item.md', ['title' => 'Old post', 'date' => '2025-06-01']);
        $language = $this->grav['language'];
        $this->grav['config']->set('system.languages.supported', $languages);
        unset($this->grav['language']);
        $this->grav['language'] = new Language($this->grav);

        try {
            self::assertSame($languages !== [], $this->grav['language']->enabled());
            $this->request($lazy);
            $pages = $this->request($lazy);
            self::assertSame($lazy ? 'lazy' : 'blob', $pages->getIndexStats()['mode']);
            $blog = $pages->find('/blog');

            $all = $blog->collection(['items' => '@self.descendants']);
            if ($lazy && !$languages) {
                // Only the root and /blog itself: the children index knows which entries are folders.
                self::assertLessThanOrEqual(2, $pages->getIndexStats()['hydrated']);
            }

            $posts = $this->titles($blog->collection(['items' => '@self.descendants', 'filter' => ['type' => 'item']]));
            self::assertCount(13, $posts);
            self::assertContains('Old post', $posts);

            // Gallery is the only page below /blog that is not a post.
            self::assertEqualsCanonicalizing([...$posts, 'Gallery'], $this->titles($all));

            $children = $blog->collection(['items' => '@self.children']);
            self::assertCount(12, $children);
            self::assertArrayNotHasKey($this->pagesDir . '/02.blog/archive', $children->toArray());

            $folders = $blog->collection(['items' => '@self.descendants', 'filter' => ['translated' => false]]);
            self::assertSame(['archive', '2025'], array_column($folders->toArray(), 'slug'));
        } finally {
            $this->grav['config']->set('system.languages.supported', []);
            unset($this->grav['language']);
            $this->grav['language'] = $language;
        }
    }

    /**
     * @return array<string,array{string[],bool}>
     */
    public static function providerFoldersWithoutAPageFile(): array
    {
        return [
            'no languages' => [[], false],
            'no languages, lazy index' => [[], true],
            'one language' => [['en'], false],
            'one language, lazy index' => [['en'], true],
        ];
    }

    public function testDescendantItemsKeepTheirSlug(): void
    {
        $pages = $this->request(false);
        $collection = $pages->getCollection(['items' => ['@page.descendants' => '/about']]);

        self::assertSame(['slug' => 'team'], array_intersect_key(current($collection->toArray()), ['slug' => true]));
    }

    public function testTaxonomyCollectionMatchesTheBlob(): void
    {
        $this->request(false);
        $expected = $this->titles($this->grav['taxonomy']->findTaxonomy(['tag' => 'odd']));

        $this->grav['cache']->store = [];
        $this->request(true);
        $pages = $this->countingRequest();

        self::assertSame($expected, $this->titles($this->grav['taxonomy']->findTaxonomy(['tag' => 'odd'])));
        self::assertSame(0, $pages->singleLoads);
    }

    public function testLoadedPageStaysTheSameObject(): void
    {
        $this->request(true);
        $pages = $this->request(true);

        $post = $pages->find('/blog/post-05');
        self::assertInstanceOf(PageInterface::class, $post);
        $post->title('Changed at runtime');

        $titles = $this->titles($pages->find('/blog')->children());
        self::assertContains('Changed at runtime', $titles, 'Prefetching never replaces a page that is already loaded');
    }

    public function testAutoUsesTheIndexOnlyFromTheThreshold(): void
    {
        $this->grav['config']->set('system.pages.lazy_index', 'auto');

        $small = fn() => new class($this->grav) extends Pages {
            protected const LAZY_INDEX_AUTO_PAGES = 5;
        };

        // The fixture has 21 pages: above a threshold of 5, below the shipped one.
        self::assertSame('lazy', $this->request(null, $small())->getIndexStats()['mode']);
        self::assertSame('lazy', $this->request(null, $small())->getIndexStats()['mode']);

        $this->grav['cache']->store = [];
        self::assertSame('blob', $this->request(null)->getIndexStats()['mode']);
        self::assertSame('blob', $this->request(null)->getIndexStats()['mode']);
    }

    public function testMissingEngineFallsBackToTheBlobAndSaysWhy(): void
    {
        if (class_exists(\YetiDevWorks\YetiSQL\PDO::class)) {
            self::markTestSkipped('YetiSQL is loaded, so asking for it finds an engine.');
        }

        // Asking for YetiSQL where it is not installed leaves no engine, as on a host without pdo_sqlite.
        $_SERVER['GRAV_PAGES_INDEX_ENGINE'] = 'yetisql';
        $handler = new \Monolog\Handler\TestHandler();
        $this->grav['log']->pushHandler($handler);
        try {
            self::assertNull(PageIndexStore::engine());

            self::assertSame('blob', $this->request(true)->getIndexStats()['mode']);
            $warnings = array_values(array_filter($handler->getRecords(), static fn($record) => str_contains((string)$record['message'], 'lazy page index')));
            self::assertCount(1, $warnings, 'The rebuild says why the lazy index is not used');
            self::assertStringContainsString('pdo_sqlite', (string)$warnings[0]['message']);
            self::assertStringContainsString('database-yetisql', (string)$warnings[0]['message']);

            // The next request loads the blob without rebuilding, so it logs nothing.
            $handler->clear();
            self::assertSame('blob', $this->request(true)->getIndexStats()['mode']);
            self::assertFalse($handler->hasWarningRecords());
        } finally {
            unset($_SERVER['GRAV_PAGES_INDEX_ENGINE']);
            $this->grav['log']->popHandler();
        }
    }

    public function testBlobChosenOnPurposeLogsNothing(): void
    {
        $handler = new \Monolog\Handler\TestHandler();
        $this->grav['log']->pushHandler($handler);
        try {
            // Off, and 'auto' below the threshold: the blob is what was asked for.
            self::assertSame('blob', $this->request(false)->getIndexStats()['mode']);
            $this->grav['cache']->store = [];
            $this->grav['config']->set('system.pages.lazy_index', 'auto');
            self::assertSame('blob', $this->request(null)->getIndexStats()['mode']);
            self::assertFalse($handler->hasWarningRecords());
        } finally {
            $this->grav['log']->popHandler();
        }
    }

    public function testDisabledIndexIgnoresAStoreFromAnEarlierRequest(): void
    {
        $this->request(true);
        $this->request(true);

        // A cache written with the index on, read with it off: the pages are rebuilt into the blob.
        self::assertSame('blob', $this->request(false)->getIndexStats()['mode']);
        self::assertSame('blob', $this->request(false)->getIndexStats()['mode']);
    }

    public function testFrontmatterTwigKeepsThePagesOutOfTheSharedStore(): void
    {
        // Rendered frontmatter can depend on the host, which the store is not kept apart by.
        $this->grav['config']->set('system.pages.frontmatter.process_twig', true);

        self::assertSame('blob', $this->request(true)->getIndexStats()['mode']);
        self::assertSame('blob', $this->request(true)->getIndexStats()['mode']);

        $this->grav['config']->set('system.pages.frontmatter.process_twig', false);
        $this->grav['cache']->store = [];
        self::assertSame('lazy', $this->request(true)->getIndexStats()['mode']);
    }

    public function testPagesBuiltInAdminScopeAreNotLoadedByTheSite(): void
    {
        // Page::header() leaves frontmatter.yaml out in admin scope.
        $this->writePage('05.members/default.md', ['title' => 'Members', 'process' => ['twig' => false]]);
        file_put_contents($this->pagesDir . '/05.members/frontmatter.yaml', "access:\n  site.login: true\nprocess:\n  markdown: false\n");

        foreach ([false, true] as $lazy) {
            $this->grav['cache']->store = [];

            $this->grav['admin'] = new \stdClass();
            try {
                $page = $this->request($lazy)->find('/members', true);
                self::assertFalse(isset($page->header()->access));
                self::assertSame('<p>Members body</p>', trim($page->content()));
            } finally {
                unset($this->grav['admin']);
            }

            // Neither the page nor the content rendered from it comes out of the cache admin scope filled.
            $page = $this->request($lazy)->find('/members', true);
            self::assertSame(['site.login' => true], $page->header()->access ?? null);
            self::assertSame('Members body', trim($page->content()));

            // The other way round, admin scope does not load the pages the site built.
            $this->grav['admin'] = new \stdClass();
            try {
                $page = $this->request($lazy)->find('/members', true);
                self::assertFalse(isset($page->header()->access));
            } finally {
                unset($this->grav['admin']);
            }
        }
    }

    public function testStoreReadsManyRowsAcrossBatches(): void
    {
        $store = PageIndexStore::open($this->root . '/store', 'test');
        self::assertNotNull($store);

        $pages = [];
        $children = [];
        foreach (range(0, 1199) as $i) {
            $pages["/p/{$i}"] = "payload-{$i}";
            $children["/p/{$i}"] = $i % 3 ? [] : ["/p/{$i}/c" => ['slug' => "c{$i}"]];
        }
        self::assertTrue($store->rebuild('id', ['pages' => $pages, 'routes' => [], 'children' => $children, 'sorts' => [], 'taxonomy' => []]));

        $wanted = array_merge(['/p/3', '/missing', '/p/3'], array_map(static fn($i) => "/p/{$i}", range(100, 1199)));
        $rows = $store->readMany($wanted);
        self::assertCount(1101, $rows, "Every stored path once, the missing one left out");
        self::assertSame('payload-3', $rows['/p/3']);
        self::assertSame('payload-1199', $rows['/p/1199']);
        self::assertArrayNotHasKey('/missing', $rows);

        self::assertSame(
            ['/p/0' => ['/p/0/c' => ['slug' => 'c0']], '/p/1' => []],
            $store->readChildrenMany(['/p/0', '/p/1', '/missing'])
        );
    }

    /**
     * @dataProvider rejectedRowProvider
     */
    public function testRejectedPageRowRebuildsTheIndex(\Closure $change, \Closure $access): void
    {
        $this->request(true);

        $pdo = new \PDO('sqlite:' . $this->storeFile());
        $select = $pdo->prepare('SELECT payload FROM pages WHERE path = ?');
        $path = $this->pagesDir . '/02.blog/post-05';
        $select->execute([$path]);
        $row = $select->fetchColumn();
        $select->closeCursor();
        self::assertStringStartsWith('v1|', $row);

        $changed = $change($row);
        self::assertNotSame($row, $changed);
        if ($changed === null) {
            $pdo->prepare('DELETE FROM pages WHERE path = ?')->execute([$path]);
        } else {
            $pdo->prepare('UPDATE pages SET payload = ? WHERE path = ?')->execute([$changed, $path]);
        }
        $pdo = $select = null;

        $pages = $this->request(true);
        self::assertSame('lazy', $pages->getIndexStats()['mode']);
        self::assertSame('Post 05', $access($pages, $path)->title());
    }

    public static function rejectedRowProvider(): array
    {
        $modify = static fn(string $row) => str_replace('Post 05', 'Post 99', $row);
        $unsign = static fn(string $row) => substr($modify($row), 68);
        $point = static fn(Pages $pages, string $path) => $pages->get($path);
        $batch = static function (Pages $pages, string $path) {
            $pages->prefetch([$path]);

            return $pages->get($path);
        };
        $all = static fn(Pages $pages, string $path) => $pages->instances()[$path];

        return [
            'modified, one page' => [$modify, $point],
            'modified, batch' => [$modify, $batch],
            'modified, all pages' => [$modify, $all],
            'unsigned' => [$unsign, $point],
            'missing' => [static fn(string $row) => null, $point],
        ];
    }

    public function testRebuildKeepsPagesAddedDuringTheRequest(): void
    {
        $this->request(true);
        $pages = $this->request(true);

        $page = new Page();
        $page->path($this->root . '/virtual');
        $page->slug('virtual');
        $pages->addPage($page, '/virtual');
        self::assertSame($page, $pages->find('/virtual'));

        $pdo = new \PDO('sqlite:' . $this->storeFile());
        $pdo->exec("DELETE FROM pages WHERE path LIKE '%/post-05'");
        $pdo = null;

        self::assertSame('Post 05', $pages->get($this->pagesDir . '/02.blog/post-05')->title());
        self::assertSame($page, $pages->find('/virtual'));
        self::assertNotNull($pages->find('/blog'));

        // It belongs to that request only, not to the index the rebuild saved.
        $pages = $this->request(true);
        self::assertSame('lazy', $pages->getIndexStats()['mode']);
        self::assertNull($pages->find('/virtual'));
    }

    public function testChangedNonceKeyRebuildsTheIndexBeforeItIsUsed(): void
    {
        $this->request(true);
        $file = $this->storeFile();
        $built = fileinode($file);

        $key = new \ReflectionProperty(Security::class, 'nonceKey');
        $previous = $key->getValue();
        $key->setValue(null, str_repeat('b', 64));
        try {
            $pages = $this->request(true);
            clearstatcache();
            $rebuilt = fileinode($file);
            self::assertNotSame($built, $rebuilt);
            self::assertSame('Post 05', $pages->get($this->pagesDir . '/02.blog/post-05')->title());

            // Only once: the next request reads what that one stored.
            $pages = $this->request(true);
            self::assertSame(0, $pages->getIndexStats()['hydrated']);
            self::assertSame('Post 05', $pages->get($this->pagesDir . '/02.blog/post-05')->title());
            clearstatcache();
            self::assertSame($rebuilt, fileinode($file));
        } finally {
            $key->setValue(null, $previous);
        }
    }

    private function storeFile(): string
    {
        $files = array_diff(glob($this->scanDir() . '/index-*.sqlite') ?: [], $this->scanFilesBefore);
        self::assertCount(1, $files);

        return reset($files);
    }

    public function testActivePageChecksDoNotLoadTheRouteMap(): void
    {
        $this->request(true);
        $pages = $this->countingRequest();
        $this->grav['uri']->initializeWithUrl('http://example.com/blog/post-03/gallery')->init();

        $blog = $pages->find('/blog');
        $post = $pages->find('/blog/post-03');
        $gallery = $pages->find('/blog/post-03/gallery');
        $about = $pages->find('/about-us');

        self::assertTrue($gallery->active());
        self::assertFalse($post->active());
        self::assertTrue($blog->activeChild());
        self::assertTrue($post->activeChild());
        self::assertFalse($gallery->activeChild(), 'The active page is not its own ancestor');
        self::assertFalse($about->activeChild());
        self::assertFalse($about->active());
        self::assertSame(0, $pages->routeMapLoads, 'Navigation checks look up one route instead of loading them all');

        // The ancestor trail follows the URI when it changes within the request.
        $this->grav['uri']->initializeWithUrl('http://example.com/about-us/team')->init();
        self::assertTrue($about->activeChild());
        self::assertFalse($blog->activeChild());
        self::assertFalse($post->activeChild());
        self::assertSame(0, $pages->routeMapLoads);
    }

    public function testDateRangeFiltersFromTheIndex(): void
    {
        $params = ['items' => ['@page.children' => '/blog'], 'dateRange' => ['start' => '2026-01-03', 'end' => '2026-01-06']];
        $this->request(false);
        $expected = $this->titles($this->request(false)->getCollection($params));
        self::assertSame(['Post 07', 'Post 08', 'Post 09', 'Post 10'], $expected);

        $this->grav['cache']->store = [];
        $this->request(true);
        $pages = $this->request(true);

        $collection = $pages->getCollection($params);
        self::assertLessThanOrEqual(2, $pages->getIndexStats()['hydrated'], 'The page dates came from the children index');
        self::assertSame($expected, $this->titles($collection));
    }

    public function testTypeFiltersFromTheIndex(): void
    {
        $item = ['items' => ['@page.children' => '/blog'], 'filter' => ['type' => 'item']];
        $types = ['items' => ['@page.children' => '/blog'], 'filter' => ['types' => ['default', 'item']]];
        $this->request(false);
        $blob = $this->request(false);
        $expectedItem = $this->titles($blob->getCollection($item));
        $expectedTypes = $this->titles($blob->getCollection($types));
        $expectedNot = $this->titles($blob->getCollection(['items' => ['@page.children' => '/blog']])->notOfType('item'));
        self::assertCount(12, $expectedItem, 'Every published post uses item.md');
        self::assertSame([], $expectedNot);

        $this->grav['cache']->store = [];
        $this->request(true);
        $pages = $this->request(true);

        $collection = $pages->getCollection($item);
        self::assertLessThanOrEqual(2, $pages->getIndexStats()['hydrated'], 'The page templates came from the children index');
        self::assertSame($expectedItem, $this->titles($collection));
        self::assertSame($expectedTypes, $this->titles($pages->getCollection($types)));
        self::assertSame($expectedNot, $this->titles($pages->getCollection(['items' => ['@page.children' => '/blog']])->notOfType('item')));
    }

    public function testTypeFilterUsesTheLiveTemplateOfALoadedPage(): void
    {
        $this->request(true);
        $pages = $this->request(true);

        $pages->find('/blog/post-05')->template('special');

        $titles = $this->titles($pages->getCollection(['items' => ['@page.children' => '/blog'], 'filter' => ['type' => 'special']]));
        self::assertSame(['Post 05'], $titles, 'A template changed at runtime wins over the stored index value');
    }

    public function testSortingACollectionDoesNotAskTheStoreForItsMemoKey(): void
    {
        $this->request(false);
        $expected = $this->titles($this->request(false)->getCollection(['items' => '@root.descendants', 'order' => ['by' => 'title', 'dir' => 'desc']]));

        $this->grav['cache']->store = [];
        $this->request(true);
        $pages = $this->countingRequest();

        $params = ['items' => '@root.descendants', 'order' => ['by' => 'title', 'dir' => 'desc']];
        self::assertSame($expected, $this->titles($pages->getCollection($params)));
        self::assertSame($expected, $this->titles($pages->getCollection($params)), 'The memoized sort answers the same');
        self::assertSame([], array_filter($pages->sortReads, static fn(string $key) => !str_starts_with($key, '/')), 'Only folder paths are read from the sort store');
    }

    public function testFiltersSkipAPageThatNoLongerExists(): void
    {
        $pages = $this->request(false);
        $gone = $this->pagesDir . '/02.blog/deleted-post';
        $items = [$gone => ['slug' => 'deleted-post']];

        self::assertCount(0, (new Collection($items, [], $pages))->dateRange('2000-01-01', null, 'header.date'));
        self::assertCount(0, (new Collection($items, [], $pages))->ofType('item'));
    }

    public function testCollectionFirstAndLast(): void
    {
        $pages = $this->request(false);
        $children = $pages->find('/blog')->children();
        $keys = array_keys($children->toArray());

        self::assertTrue($children->isFirst($keys[0]));
        self::assertFalse($children->isFirst($keys[1]));
        self::assertTrue($children->isLast(end($keys)));
        self::assertFalse($children->isLast($keys[0]));
        self::assertFalse((new Collection())->isFirst('/anything'), 'An empty collection has no first item');
        self::assertFalse((new Collection())->isLast('/anything'));
    }

    public function testLastModifiedHeaderCountsTheModules(): void
    {
        touch($this->pagesDir . '/03.landing/_features/features.md', time() - 60);
        clearstatcache();
        $pages = $this->request(false);
        $landing = $pages->find('/landing');
        $landing->lastModified(true);

        $newest = $landing->modified();
        foreach ($landing->children()->modules() as $module) {
            $newest = max($newest, $module->modified());
        }

        self::assertGreaterThan($landing->modified(), $newest, 'A module changed after the page itself');
        self::assertSame(gmdate('D, d M Y H:i:s', $newest) . ' GMT', $landing->httpHeaders()['Last-Modified']);
    }

    /**
     * Everything a theme reads from the pages, in a form that compares across requests.
     */
    private function snapshot(Pages $pages): array
    {
        $children = [];
        foreach ($pages->all() as $page) {
            $children[$page->route()] = $this->titles($page->children());
        }

        return [
            'all' => array_map(static fn($info) => $info['slug'], $pages->all()->toArray()),
            'routes' => $pages->routes(),
            'children' => $children,
            'nav' => $this->titles($pages->root()->children()->visible()),
            'blog' => $this->titles($pages->find('/blog')->collection()),
            'descendants' => $this->descendants($pages),
            'modules' => $this->titles($pages->find('/landing')->collection(['items' => '@self.modules'], false)),
            'category' => $this->titles($this->grav['taxonomy']->findTaxonomy(['category' => 'blog'])),
            'even' => $this->titles($this->grav['taxonomy']->findTaxonomy(['tag' => 'even'])),
            'by-title' => $this->titles($pages->getCollection(['items' => '@root.descendants', 'order' => ['by' => 'title']])),
            'by-header' => $this->titles($pages->getCollection(['items' => '@root.descendants', 'order' => ['by' => 'header.title', 'dir' => 'desc']])),
            'instances' => count($pages->instances()),
        ];
    }

    private function descendants(Pages $pages): array
    {
        return $this->titles($pages->getCollection(['items' => ['@page.descendants' => '/blog'], 'order' => ['by' => 'date', 'dir' => 'desc']]));
    }

    private function titles(iterable $collection): array
    {
        $titles = [];
        foreach ($collection as $page) {
            $titles[] = $page->title();
        }

        return $titles;
    }

    /**
     * Simulate a new request: a fresh Pages service over the same cache.
     *
     * @param bool|null $lazy null keeps the configured value
     */
    private function request(?bool $lazy, ?Pages $pages = null): Pages
    {
        if ($lazy !== null) {
            $this->grav['config']->set('system.pages.lazy_index', $lazy);
        }

        $pages ??= new Pages($this->grav);
        unset($this->grav['pages']);
        $this->grav['pages'] = $pages;
        $pages->init();

        return $pages;
    }

    /**
     * A Pages service that counts its index reads. The root page is loaded before counting starts,
     * as every real request loads it while dispatching.
     */
    private function countingRequest(): Pages
    {
        $pages = $this->request(true, new class($this->grav) extends Pages {
            public int $singleLoads = 0;
            public int $batches = 0;
            public int $childListReads = 0;
            public int $routeMapLoads = 0;
            /** @var string[] */
            public array $sortReads = [];

            public function routes()
            {
                if ($this->routes_lazy && $this->index_store) {
                    $this->routeMapLoads++;
                }

                return parent::routes();
            }

            protected function sortOf(string $path): array
            {
                if ($this->sort_lazy && $this->index_store && !array_key_exists($path, $this->sort)) {
                    $this->sortReads[] = $path;
                }

                return parent::sortOf($path);
            }

            protected function loadIndexedPage(string $path): ?PageInterface
            {
                $this->singleLoads++;

                return parent::loadIndexedPage($path);
            }

            public function prefetch(iterable $paths): void
            {
                $this->batches++;
                parent::prefetch($paths);
            }

            protected function childrenOf(string $path): array
            {
                if ($this->children_lazy && $this->index_store && !array_key_exists($path, $this->children)) {
                    $this->childListReads++;
                }

                return parent::childrenOf($path);
            }
        });
        $pages->root();
        $pages->singleLoads = $pages->batches = $pages->childListReads = $pages->routeMapLoads = 0;
        $pages->sortReads = [];

        return $pages;
    }

    private function writePage(string $path, array $header): void
    {
        $file = $this->pagesDir . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        $yaml = \Grav\Common\Yaml::dump($header);
        file_put_contents($file, "---\n{$yaml}---\n\n{$header['title']} body\n");
        touch($file, time() - 3600);
        touch(dirname($file), time() - 3600);
        clearstatcache();
    }

    private function scanDir(): string
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $dir = (string)$locator->findResource('cache://compiled/pages', true, true);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
        clearstatcache();
    }
}
