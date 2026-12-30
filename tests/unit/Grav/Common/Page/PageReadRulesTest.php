<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Common\Helpers\FileReader;
use Grav\Common\Page\PageReadRules;
use Grav\Common\Page\Pages;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;

/**
 * A page whose `permissions` deny `read` to a group is shown by another page (a collection, an included
 * file) only when that group can't edit the other page either, or when anyone may open the page anyway.
 */
class PageReadRulesTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav */
    protected $grav;
    /** @var string */
    protected $root;
    /** @var array<string,mixed> */
    protected $configBefore = [];
    /** @var string[] */
    protected $scanFilesBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        $grav = Fixtures::get('grav');
        $this->grav = $grav();

        $config = $this->grav['config'];
        foreach (['system.cache.enabled', 'system.pages.lazy_index', 'system.home.alias', 'security.read_file.allowed_streams', 'security.read_file.allowed_extensions'] as $key) {
            $this->configBefore[$key] = $config->get($key);
        }
        $config->set('system.cache.enabled', true);
        $config->set('system.cache.check.method', 'file');
        $config->set('system.cache.check.interval', 0);
        $config->set('system.pages.lazy_index', false);
        $config->set('system.languages.supported', []);
        $config->set('system.home.alias', '/home');
        $config->set('site.taxonomies', ['category', 'tag']);
        $config->set('security.read_file.allowed_streams', ['page']);
        $config->set('security.read_file.allowed_extensions', ['md', 'txt']);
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

        $this->root = sys_get_temp_dir() . '/grav-page-read-rules-' . bin2hex(random_bytes(4));

        $deny = ['groups' => ['editors' => ['read' => false]]];
        $members = ['site.login' => true];
        $blog = ['taxonomy' => ['category' => ['blog']]];

        $this->writePage('01.home/default.md', ['title' => 'Home', 'content' => ['items' => '@root.descendants']]);
        $this->writePage('02.public/default.md', ['title' => 'Public'] + $blog);
        // Everyone can open it, so listing it tells nobody anything new.
        $this->writePage('03.open/default.md', ['title' => 'Open', 'permissions' => $deny] + $blog);
        // Members only, with no rule for editors: teasers of such pages are a normal thing to list.
        $this->writePage('04.teaser/default.md', ['title' => 'Teaser', 'access' => $members] + $blog);
        // Members only, and closed to editors along with everything below.
        $this->writePage('05.members/default.md', ['title' => 'Members', 'access' => $members, 'permissions' => $deny, 'content' => ['items' => '@self.children']] + $blog);
        $this->writePage('05.members/01.inside/default.md', ['title' => 'Inside', 'access' => $members] + $blog);
        $this->writePage('05.members/02.own/default.md', ['title' => 'Own rules', 'access' => $members, 'permissions' => ['inherit' => false]] + $blog);
        $this->writePage('05.members/03.granted/default.md', ['title' => 'Granted', 'access' => $members, 'permissions' => ['groups' => ['editors' => 'r']]] + $blog);
        $this->writePage('06.draft/default.md', ['title' => 'Draft', 'published' => false, 'permissions' => ['groups' => ['defaults' => '-r']]] + $blog);
        // Editors can't change this page, so they can't have put the list there.
        $this->writePage('07.board/default.md', ['title' => 'Board', 'permissions' => ['groups' => ['editors' => '-u']], 'content' => ['items' => ['@page.page' => '/members']]]);
        file_put_contents($this->root . '/pages/03.open/notes.txt', 'open notes');

        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $locator->addPath('page', '', $this->root . '/pages', false);

        $this->scanFilesBefore = glob($this->scanDir() . '/*') ?: [];
    }

    protected function tearDown(): void
    {
        foreach ($this->configBefore as $key => $value) {
            $this->grav['config']->set($key, $value);
        }
        $this->grav['config']->set('groups', []);
        foreach (array_diff(glob($this->scanDir() . '/*') ?: [], $this->scanFilesBefore) as $file) {
            @unlink($file);
        }
        $this->removeDir($this->root);

        parent::tearDown();
    }

    /**
     * @dataProvider provideRequests
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideRequests')]
    public function testCollectionLeavesOutPagesItsEditorsMayNotRead(bool $lazy, bool $warm): void
    {
        if ($lazy && !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('The lazy page index needs pdo_sqlite.');
        }
        $this->grav['config']->set('system.pages.lazy_index', $lazy);

        $pages = $this->request();
        if ($warm) {
            $pages = $this->request();
        }

        self::assertSame(
            ['Board', 'Granted', 'Home', 'Open', 'Own rules', 'Public', 'Teaser'],
            $this->titles($pages->find('/home')->collection())
        );
    }

    /**
     * @return array<string,array{0: bool, 1: bool}>
     */
    public static function provideRequests(): array
    {
        return ['built' => [false, false], 'cached' => [false, true], 'lazy index, built' => [true, false], 'lazy index, cached' => [true, true]];
    }

    public function testNamedAndTaxonomyItemsFollowTheSameRule(): void
    {
        $home = $this->request()->find('/home');

        self::assertSame([], $this->titles($home->collection(['items' => ['@page.page' => '/members']])));
        self::assertSame([], $this->titles($home->evaluate(['@page.page' => '/members/inside'])));
        self::assertSame([], $this->titles($home->collection(['items' => ['@page.page' => '/draft'], 'filter' => ['published' => false]])));
        self::assertSame(
            ['Granted', 'Open', 'Own rules', 'Public', 'Teaser'],
            $this->titles($home->collection(['items' => ['@taxonomy.category' => 'blog']]))
        );
    }

    public function testLimitCountsOnlyThePagesThatAreListed(): void
    {
        $items = [['@page.page' => '/members'], ['@page.page' => '/public'], ['@page.page' => '/teaser']];
        $collection = $this->request()->find('/home')->collection(['items' => $items, 'limit' => 2]);

        self::assertSame(['Public', 'Teaser'], $this->titles($collection));
    }

    public function testPageClosedToTheSameGroupStillListsIt(): void
    {
        $pages = $this->request();

        self::assertSame(['Granted', 'Inside', 'Own rules'], $this->titles($pages->find('/members')->collection()));
        self::assertSame(['Members'], $this->titles($pages->find('/board')->collection()));
    }

    public function testCollectionOutsideAPageIsNotLimited(): void
    {
        self::assertSame(['Members'], $this->titles($this->request()->getCollection(['items' => ['@page.page' => '/members']])));
    }

    public function testDenialForAnotherGroupDoesNotCoverTheList(): void
    {
        $pages = $this->request();

        // `defaults` is everyone who signs in; Board is closed to editors only.
        self::assertTrue(PageReadRules::isDenied($pages->find('/draft', true), $pages->find('/board')));
        self::assertFalse(PageReadRules::isDenied($pages->find('/members'), $pages->find('/board')));
        self::assertFalse(PageReadRules::isDenied($pages->find('/members'), $pages->find('/members')));
    }

    public function testIncludedFileFollowsTheReadRuleOfItsPage(): void
    {
        $pages = $this->request();

        self::assertFalse(FileReader::read('page://03.open/notes.txt', $pages->find('/home')));
        self::assertSame('open notes', FileReader::read('page://03.open/notes.txt', $pages->find('/open')));
        self::assertSame('open notes', FileReader::read('page://03.open/notes.txt', $pages->find('/board')));
    }

    public function testRulesInRootFileCoverEveryPage(): void
    {
        $this->writePage('root.md', ['title' => 'Root', 'permissions' => ['groups' => ['writers' => ['read' => false]]]]);
        $this->writePage('08.writers/default.md', ['title' => 'Writers', 'permissions' => ['groups' => ['writers' => 'ru']], 'content' => ['items' => ['@page.page' => '/teaser']]]);
        $pages = $this->request();

        // Writers can't edit Home either, but Writers is their page.
        self::assertSame(['Teaser'], $this->titles($pages->find('/home')->collection(['items' => ['@page.page' => '/teaser']])));
        self::assertSame([], $this->titles($pages->find('/writers')->collection()));

        // An edit to root.md counts on the next request, though the cached index doesn't follow the file.
        unlink($this->root . '/pages/root.md');
        clearstatcache();
        self::assertSame(['Teaser'], $this->titles($this->request()->find('/writers')->collection()));
    }

    public function testGrantOnTheListWinsOverADenialAboveIt(): void
    {
        // Editors can't edit the section, but its authors, writers and page editors named here can.
        $this->writePage('08.section/default.md', ['title' => 'Section', 'permissions' => ['groups' => ['editors' => '-u', 'defaults' => '-u']]]);
        foreach (['writers', 'authors'] as $i => $group) {
            $this->writePage("08.section/0{$i}.{$group}/default.md", ['title' => $group, 'permissions' => ['groups' => [$group => 'ru']], 'content' => ['items' => ['@page.page' => '/members']]]);
        }
        $this->writePage('08.section/03.none/default.md', ['title' => 'none', 'content' => ['items' => ['@page.page' => '/members']]]);
        $pages = $this->request();

        self::assertSame([], $this->titles($pages->find('/section/writers')->collection()));
        self::assertSame([], $this->titles($pages->find('/section/authors')->collection()));
        self::assertSame(['Members'], $this->titles($pages->find('/section/none')->collection()));
    }

    public function testModuleFollowsTheRulesOfThePageThatHoldsIt(): void
    {
        $this->writePage('05.members/_news/default.md', ['title' => 'News', 'permissions' => ['inherit' => false]]);
        $news = $this->request()->find('/members/_news', true);

        self::assertSame([], $this->titles($news->collection(['items' => ['@page.page' => '/members']])));
    }

    public function testDisabledGroupHasNoSay(): void
    {
        $this->grav['config']->set('groups.editors.enabled', false);

        self::assertSame(['Members'], $this->titles($this->request()->find('/home')->collection(['items' => ['@page.page' => '/members']])));
    }

    public function testSecondFileInAFolderFollowsItsOwnRule(): void
    {
        $this->writePage('02.public/notes.md', ['title' => 'Notes', 'permissions' => ['groups' => ['editors' => ['read' => false]]]]);
        $pages = $this->request();

        self::assertFalse(FileReader::read('page://02.public/notes.md', $pages->find('/home')));
        self::assertNotFalse(FileReader::read('page://02.public/default.md', $pages->find('/home')));
    }

    public function testPagesBelowARuleTheListSharesAreNotLoaded(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('The lazy page index needs pdo_sqlite.');
        }
        $this->grav['config']->set('system.pages.lazy_index', true);
        $this->request();
        $pages = $this->request();

        $collection = $pages->find('/members')->collection(['items' => '@self.children'], false);
        self::assertCount(3, $collection);
        self::assertTrue($pages->isLazilyIndexed($this->root . '/pages/05.members/01.inside'));
    }

    /**
     * @return string[]
     */
    private function titles(iterable $collection): array
    {
        $titles = [];
        foreach ($collection as $page) {
            $titles[] = $page->title();
        }
        sort($titles);

        return $titles;
    }

    private function request(): Pages
    {
        $pages = new Pages($this->grav);
        unset($this->grav['pages']);
        $this->grav['pages'] = $pages;
        $pages->init();

        return $pages;
    }

    private function writePage(string $path, array $header): void
    {
        $file = $this->root . '/pages/' . $path;
        is_dir(dirname($file)) || mkdir(dirname($file), 0777, true);
        file_put_contents($file, "---\n" . \Grav\Common\Yaml::dump($header) . "---\n\n{$header['title']} body\n");
        touch($file, time() - 3600);
        touch(dirname($file), time() - 3600);
        clearstatcache();
    }

    private function scanDir(): string
    {
        $dir = (string)$this->grav['locator']->findResource('cache://compiled/pages', true, true);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
            $path = $dir . '/' . $name;
            is_dir($path) && !is_link($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
