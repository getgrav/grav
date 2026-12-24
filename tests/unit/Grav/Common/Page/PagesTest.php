<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Common\Page\Pages;
use Grav\Common\Page\Page;
use Grav\Common\Page\Interfaces\PageInterface;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;

/**
 * Class PagesTest
 */
class PagesTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav $grav */
    protected $grav;

    /** @var Pages $pages */
    protected $pages;

    /** @var PageInterface $root_page */
    protected $root_page;

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();
        $this->pages = $this->grav['pages'];
        $this->grav['config']->set('system.home.alias', '/home');

        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];

        $locator->addPath('page', '', 'tests/fake/simple-site/user/pages', false);
        $this->pages->init();
    }

    public function testBase(): void
    {
        self::assertSame('', $this->pages->base());
        $this->pages->base('/test');
        self::assertSame('/test', $this->pages->base());
        $this->pages->base('');
        self::assertSame($this->pages->base(), '');
    }

    public function testReferrerRoute(): void
    {
        $previous = $_SERVER['HTTP_REFERER'] ?? null;
        $root = (string) $this->grav['base_url_absolute'];

        try {
            // A referrer within the given route comes back relative to it.
            $langCode = null;
            $_SERVER['HTTP_REFERER'] = "{$root}/admin/pages/home";
            self::assertSame('/pages/home', $this->pages->referrerRoute($langCode, '/admin'));

            // Landing on the route itself is still within it.
            $langCode = null;
            $_SERVER['HTTP_REFERER'] = "{$root}/admin";
            self::assertSame('', $this->pages->referrerRoute($langCode, '/admin'));

            // Outside the given route.
            $langCode = null;
            $_SERVER['HTTP_REFERER'] = "{$root}/blog/post";
            self::assertNull($this->pages->referrerRoute($langCode, '/admin'));

            // Off site, including a host that merely starts with ours.
            foreach (["{$root}.attacker.tld/admin", 'https://attacker.tld/admin'] as $referrer) {
                $langCode = null;
                $_SERVER['HTTP_REFERER'] = $referrer;
                self::assertNull($this->pages->referrerRoute($langCode, '/admin'), $referrer);
            }

            // No referrer at all.
            $langCode = null;
            unset($_SERVER['HTTP_REFERER']);
            self::assertNull($this->pages->referrerRoute($langCode, '/admin'));
        } finally {
            if ($previous === null) {
                unset($_SERVER['HTTP_REFERER']);
            } else {
                $_SERVER['HTTP_REFERER'] = $previous;
            }
        }
    }

    public function testLastModified(): void
    {
        self::assertNull($this->pages->lastModified());
        $this->pages->lastModified('test');
        self::assertSame('test', $this->pages->lastModified());
    }

    public function testInstances(): void
    {
        self::assertIsArray($this->pages->instances());
        foreach ($this->pages->instances() as $instance) {
            self::assertInstanceOf(PageInterface::class, $instance);
        }
    }

    public function testRoutes(): void
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $folder = $locator->findResource('tests://');

        self::assertIsArray($this->pages->routes());
        self::assertSame($folder . '/fake/simple-site/user/pages/01.home', $this->pages->routes()['/']);
        self::assertSame($folder . '/fake/simple-site/user/pages/01.home', $this->pages->routes()['/home']);
        self::assertSame($folder . '/fake/simple-site/user/pages/02.blog', $this->pages->routes()['/blog']);
        self::assertSame($folder . '/fake/simple-site/user/pages/02.blog/post-one', $this->pages->routes()['/blog/post-one']);
        self::assertSame($folder . '/fake/simple-site/user/pages/02.blog/post-two', $this->pages->routes()['/blog/post-two']);
        self::assertSame($folder . '/fake/simple-site/user/pages/03.about', $this->pages->routes()['/about']);
    }

    public function testAddPage(): void
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $folder = $locator->findResource('tests://');

        $path = $folder . '/fake/single-pages/01.simple-page/default.md';
        $aPage = new Page();
        $aPage->init(new \SplFileInfo($path));

        $this->pages->addPage($aPage, '/new-page');

        self::assertContains('/new-page', array_keys($this->pages->routes()));
        self::assertSame($folder . '/fake/single-pages/01.simple-page', $this->pages->routes()['/new-page']);
    }

    public function testSort(): void
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $folder = $locator->findResource('tests://');

        $aPage = $this->pages->find('/blog');
        $subPagesSorted = $this->pages->sort($aPage);

        self::assertIsArray($subPagesSorted);
        self::assertCount(2, $subPagesSorted);

        self::assertSame($folder . '/fake/simple-site/user/pages/02.blog/post-one', array_keys($subPagesSorted)[0]);
        self::assertSame($folder . '/fake/simple-site/user/pages/02.blog/post-two', array_keys($subPagesSorted)[1]);

        self::assertContains($folder . '/fake/simple-site/user/pages/02.blog/post-one', array_keys($subPagesSorted));
        self::assertContains($folder . '/fake/simple-site/user/pages/02.blog/post-two', array_keys($subPagesSorted));

        self::assertSame('post-one', $subPagesSorted[$folder . '/fake/simple-site/user/pages/02.blog/post-one']['slug']);
        self::assertSame('post-two', $subPagesSorted[$folder . '/fake/simple-site/user/pages/02.blog/post-two']['slug']);

        $subPagesSorted = $this->pages->sort($aPage, null, 'desc');

        self::assertIsArray($subPagesSorted);
        self::assertCount(2, $subPagesSorted);

        self::assertSame($folder . '/fake/simple-site/user/pages/02.blog/post-two', array_keys($subPagesSorted)[0]);
        self::assertSame($folder . '/fake/simple-site/user/pages/02.blog/post-one', array_keys($subPagesSorted)[1]);

        self::assertContains($folder . '/fake/simple-site/user/pages/02.blog/post-one', array_keys($subPagesSorted));
        self::assertContains($folder . '/fake/simple-site/user/pages/02.blog/post-two', array_keys($subPagesSorted));

        self::assertSame('post-one', $subPagesSorted[$folder . '/fake/simple-site/user/pages/02.blog/post-one']['slug']);
        self::assertSame('post-two', $subPagesSorted[$folder . '/fake/simple-site/user/pages/02.blog/post-two']['slug']);
    }

    public function testSortCollection(): void
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $folder = $locator->findResource('tests://');

        $aPage = $this->pages->find('/blog');
        $subPagesSorted = $this->pages->sortCollection($aPage->children(), $aPage->orderBy());

        self::assertIsArray($subPagesSorted);
        self::assertCount(2, $subPagesSorted);

        self::assertSame($folder . '/fake/simple-site/user/pages/02.blog/post-one', array_keys($subPagesSorted)[0]);
        self::assertSame($folder . '/fake/simple-site/user/pages/02.blog/post-two', array_keys($subPagesSorted)[1]);

        self::assertContains($folder . '/fake/simple-site/user/pages/02.blog/post-one', array_keys($subPagesSorted));
        self::assertContains($folder . '/fake/simple-site/user/pages/02.blog/post-two', array_keys($subPagesSorted));

        self::assertSame('post-one', $subPagesSorted[$folder . '/fake/simple-site/user/pages/02.blog/post-one']['slug']);
        self::assertSame('post-two', $subPagesSorted[$folder . '/fake/simple-site/user/pages/02.blog/post-two']['slug']);

        $subPagesSorted = $this->pages->sortCollection($aPage->children(), $aPage->orderBy(), 'desc');

        self::assertIsArray($subPagesSorted);
        self::assertCount(2, $subPagesSorted);

        self::assertSame($folder . '/fake/simple-site/user/pages/02.blog/post-two', array_keys($subPagesSorted)[0]);
        self::assertSame($folder . '/fake/simple-site/user/pages/02.blog/post-one', array_keys($subPagesSorted)[1]);

        self::assertContains($folder . '/fake/simple-site/user/pages/02.blog/post-one', array_keys($subPagesSorted));
        self::assertContains($folder . '/fake/simple-site/user/pages/02.blog/post-two', array_keys($subPagesSorted));

        self::assertSame('post-one', $subPagesSorted[$folder . '/fake/simple-site/user/pages/02.blog/post-one']['slug']);
        self::assertSame('post-two', $subPagesSorted[$folder . '/fake/simple-site/user/pages/02.blog/post-two']['slug']);
    }

    public function testGet(): void
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $folder = $locator->findResource('tests://');

        //Page existing
        $aPage = $this->pages->get($folder . '/fake/simple-site/user/pages/03.about');
        self::assertInstanceOf(PageInterface::class, $aPage);

        //Page not existing
        $anotherPage = $this->pages->get($folder . '/fake/simple-site/user/pages/03.non-existing');
        self::assertNull($anotherPage);
    }

    public function testChildren(): void
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $folder = $locator->findResource('tests://');

        //Page existing
        $children = $this->pages->children($folder . '/fake/simple-site/user/pages/02.blog');
        self::assertInstanceOf(\Grav\Common\Page\Collection::class, $children);

        //Page not existing
        $children = $this->pages->children($folder . '/fake/whatever/non-existing');
        self::assertSame([], $children->toArray());
    }

    public function testDispatch(): void
    {
        $aPage = $this->pages->dispatch('/blog');
        self::assertInstanceOf(PageInterface::class, $aPage);

        $aPage = $this->pages->dispatch('/about');
        self::assertInstanceOf(PageInterface::class, $aPage);

        $aPage = $this->pages->dispatch('/blog/post-one');
        self::assertInstanceOf(PageInterface::class, $aPage);

        //Page not existing
        $aPage = $this->pages->dispatch('/non-existing');
        self::assertNull($aPage);
    }

    public function testRoot(): void
    {
        $root = $this->pages->root();
        self::assertInstanceOf(PageInterface::class, $root);
        self::assertSame('pages', $root->folder());
    }

    public function testBlueprints(): void
    {
    }

    public function testAll()
    {
        self::assertIsObject($this->pages->all());
        self::assertIsArray($this->pages->all()->toArray());
        foreach ($this->pages->all() as $page) {
            self::assertInstanceOf(PageInterface::class, $page);
        }
    }

    public function testOfTypeAndNotOfType(): void
    {
        $all = $this->pages->all();
        $templates = [];
        foreach ($all as $page) {
            $templates[$page->template()] = true;
        }
        self::assertArrayHasKey('blog', $templates);

        $blogOnly = $this->pages->all()->ofType('blog');
        foreach ($blogOnly as $page) {
            self::assertSame('blog', $page->template());
        }
        self::assertGreaterThan(0, count($blogOnly->toArray()));

        $withoutBlog = $this->pages->all()->notOfType('blog');
        foreach ($withoutBlog as $page) {
            self::assertNotSame('blog', $page->template());
        }
        self::assertSame(
            count($all->toArray()),
            count($blogOnly->toArray()) + count($withoutBlog->toArray())
        );

        $withoutBlogOrDefault = $this->pages->all()->notOfType(['blog', 'default']);
        foreach ($withoutBlogOrDefault as $page) {
            self::assertNotContains($page->template(), ['blog', 'default']);
        }
        self::assertGreaterThan(0, count($withoutBlogOrDefault->toArray()));
    }

    public function testCollectionSortFlagsResolveSortFlagNamesOnly(): void
    {
        $slugs = fn($sort_flags): array => array_keys($this->pages->getCollection([
            'items' => '@root.children',
            'order' => ['by' => 'title', 'sort_flags' => $sort_flags],
        ])->toArray());

        // Names of sort flags are resolved and merged as before.
        self::assertSame($slugs(SORT_STRING | SORT_FLAG_CASE), $slugs(['SORT_STRING', 'SORT_FLAG_CASE']));

        // Any other name used to reach constant(): an undefined one threw, a defined one was read
        // (PHP_OS, a string, then failed in the bitwise OR). The list comes from page frontmatter
        // and from collection() in sandboxed page content, so such names are now ignored.
        self::assertSame($slugs(null), $slugs(['NO_SUCH_CONSTANT', 'PHP_OS', 'E_ALL', 'Grav\\Common\\Grav::NO_SUCH']));
        self::assertSame($slugs(SORT_STRING), $slugs(['SORT_STRING', 'NO_SUCH_CONSTANT', 'PHP_OS']));
    }

    public function testCollectionsUseTheirOwnSortFlags(): void
    {
        $this->grav['config']->set('system.intl_enabled', false);
        $blog = $this->pages->find('/blog');
        $post = $this->pages->find('/blog/post-one');
        $post->title('Post 10');
        $this->pages->addPage($post);

        $twig = new \Twig\Environment(new \Twig\Loader\ArrayLoader());
        $template = $twig->createTemplate(<<<'TWIG'
            {% for child in page.collection({items: '@self.children', order: {by: 'title', sort_flags: [flag]}}) -%}
                {{ child.title }}|
            {%- endfor %}
            TWIG);

        self::assertSame('Post 2|Post 10|', $template->render(['page' => $blog, 'flag' => 'SORT_NATURAL']));
        self::assertSame('Post 10|Post 2|', $template->render(['page' => $blog, 'flag' => 'SORT_STRING']));
        self::assertSame('Post 2|Post 10|', $template->render(['page' => $blog, 'flag' => 'SORT_NATURAL']));
    }

    public function testSortWithFlagsKeepsTheFolderOrder(): void
    {
        $this->grav['config']->set('system.intl_enabled', false);
        $blog = $this->pages->find('/blog');
        $post = $this->pages->find('/blog/post-one');
        $post->title('Post 10');
        $this->pages->addPage($post);
        $titles = fn(array $sorted): string => implode('|', array_map(fn($path) => $this->pages->get($path)->title(), array_keys($sorted)));

        self::assertSame('Post 10|Post 2', $titles($this->pages->sort($blog, 'title', 'asc', SORT_STRING)));
        self::assertSame('Post 2|Post 10', $titles($this->pages->sort($blog, 'title')));
        self::assertSame('Post 2|Post 10', $titles($this->pages->sort($blog, 'title', 'asc', SORT_NATURAL)));
    }

    public function testGetList(): void
    {
        $list = $this->pages->getList();
        self::assertIsArray($list);
        self::assertSame('&mdash;-&rtrif; Home', $list['/']);
        self::assertSame('&mdash;-&rtrif; Blog', $list['/blog']);
    }

    public function testTranslatedLanguages(): void
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $folder = $locator->findResource('tests://');

        $page = $this->pages->get($folder . '/fake/simple-site/user/pages/04.page-translated');
        $this->assertInstanceOf(PageInterface::class, $page);
        $translatedLanguages = $page->translatedLanguages();
        $this->assertIsArray($translatedLanguages);
        $this->assertSame(["en" => "/page-translated", "fr" => "/page-translated"], $translatedLanguages);
    }

    public function testLongPathTranslatedLanguages(): void
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $folder = $locator->findResource('tests://');
        $page = $this->pages->get($folder . '/fake/simple-site/user/pages/05.translatedlong/part2');
        $this->assertInstanceOf(PageInterface::class, $page);
        $translatedLanguages = $page->translatedLanguages();
        $this->assertIsArray($translatedLanguages);
        $this->assertSame(["en" => "/translatedlong/part2", "fr" => "/translatedlong/part2"], $translatedLanguages);
    }

    public function testTranslatedLanguagesLocalizedSlug(): void
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $folder = $locator->findResource('tests://');

        $page = $this->pages->get($folder . '/fake/simple-site/user/pages/06.localized-slug');
        $this->assertInstanceOf(PageInterface::class, $page);
        $translatedLanguages = $page->translatedLanguages();
        $this->assertIsArray($translatedLanguages);
        // The fr translation declares `slug: slug-localise`, so its route must use
        // the localized slug rather than mirroring the default-language route.
        $this->assertSame(["en" => "/localized-slug", "fr" => "/slug-localise"], $translatedLanguages);
    }

    public function testTranslatedLanguagesLocalizedAncestorSlug(): void
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $folder = $locator->findResource('tests://');

        $page = $this->pages->get($folder . '/fake/simple-site/user/pages/07.localized-category/01.item');
        $this->assertInstanceOf(PageInterface::class, $page);
        $translatedLanguages = $page->translatedLanguages();
        $this->assertIsArray($translatedLanguages);
        // Regression test for getgrav/grav#4186: the ancestor `localized-category`
        // declares `slug: categorie-localisee` in fr and the leaf declares
        // `slug: article`, so BOTH segments must be localized — not just the leaf.
        $this->assertSame(
            ["en" => "/localized-category/item", "fr" => "/categorie-localisee/article"],
            $translatedLanguages
        );
    }

    public function testTranslatedRouteFollowsContentFallback(): void
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $folder = $locator->findResource('tests://');

        $language = $this->grav['language'];
        $config = $this->grav['config'];
        $languages = $language->getLanguages();
        $fallback = $config->get('system.languages.content_fallback');

        try {
            // fr-ca has no page files of its own and falls back to fr (then en), so its
            // route must use the fr slug Grav actually serves, not the default-language one.
            $language->setLanguages(array_merge($languages, ['fr-ca']));
            $config->set('system.languages.content_fallback', ['fr-ca' => 'fr,en']);
            $language->resetFallbackPageExtensions();

            $page = $this->pages->get($folder . '/fake/simple-site/user/pages/07.localized-category/01.item');
            $this->assertInstanceOf(PageInterface::class, $page);
            $this->assertSame('/categorie-localisee/article', $page->translatedRoute('fr-ca'));
            $this->assertSame('/localized-category/item', $page->translatedRoute('en'));
        } finally {
            $language->setLanguages($languages);
            $config->set('system.languages.content_fallback', $fallback);
            $language->resetFallbackPageExtensions();
        }
    }

    public function testGetTypes(): void
    {
    }

    public function testTypes(): void
    {
    }

    public function testModularTypes(): void
    {
    }

    public function testPageTypes(): void
    {
    }

    public function testAccessLevels(): void
    {
    }

    public function testParents(): void
    {
    }

    public function testParentsRawRoutes(): void
    {
    }

    public function testGetHomeRoute(): void
    {
    }

    public function testResetPages(): void
    {
    }
}
