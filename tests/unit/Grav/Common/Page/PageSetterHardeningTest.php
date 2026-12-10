<?php

use Codeception\Util\Fixtures;
use Grav\Common\Cache;
use Grav\Common\Filesystem\Folder;
use Grav\Common\Grav;
use Grav\Common\Page\Header;
use Grav\Common\Page\Media;
use Grav\Common\Page\Page;
use Grav\Framework\Flex\Flex;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

/**
 * Class PageSetterHardeningTest
 *
 * Page accessors double as setters. What they are given only ever changes the
 * page object they are called on: a header holds plain data, metadata content
 * is escaped like the metadata built from the header, and media or content set
 * in memory get an id of their own instead of sharing the page's cache entries.
 */
class PageSetterHardeningTest extends \Codeception\Test\Unit
{
    /** @var Grav */
    protected $grav;

    /** @var string */
    protected $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();

        $this->folder = sys_get_temp_dir() . '/grav-page-setters-' . bin2hex(random_bytes(4));
        Folder::create($this->folder . '/01.page');
        Folder::create($this->folder . '/media');
        file_put_contents($this->folder . '/01.page/default.md', "---\ntitle: Page\n---\nBody\n");
        file_put_contents($this->folder . '/media/other.txt', 'x');
    }

    protected function tearDown(): void
    {
        Folder::delete($this->folder);
        parent::tearDown();
    }

    public function testHeaderKeepsPlainDataOnly(): void
    {
        $page = $this->page();
        $page->header(['title' => 'New', 'nested' => ['config' => $this->grav['config'], 'list' => [1, 2]], 'grav' => $this->grav]);

        $header = $page->header();
        $this->assertSame('New', $header->title);
        $this->assertSame(['config' => null, 'list' => [1, 2]], $header->nested);
        $this->assertNull($header->grav);

        $page->header($this->grav['config']);
        $this->assertSame([], (array) $page->header());
    }

    public function testHeaderPlainDataKeepsHeadersAndStdClass(): void
    {
        $object = new \stdClass();
        $object->title = 'T';
        $object->inner = (object) ['uri' => $this->grav['uri'], 'ok' => true];

        $plain = Header::plainData($object);
        $this->assertInstanceOf(\stdClass::class, $plain);
        $this->assertSame('T', $plain->title);
        $this->assertNull($plain->inner->uri);
        $this->assertTrue($plain->inner->ok);

        $this->assertSame(['a' => ['b' => 1]], Header::plainData(new Header(['a' => ['b' => 1]])));
    }

    public function testMetadataSetterEscapesContent(): void
    {
        $page = $this->page();
        $page->metadata([
            'note' => ['name' => 'note', 'content' => '"><b>x</b>'],
            'done' => ['name' => 'done', 'content' => 'Tom &amp; Jerry'],
            'object' => ['name' => 'object', 'content' => $this->grav['uri']],
            'scalar' => 'value',
        ]);

        $metadata = $page->metadata();
        $this->assertSame('&quot;&gt;&lt;b&gt;x&lt;/b&gt;', $metadata['note']['content']);
        $this->assertSame('Tom &amp; Jerry', $metadata['done']['content']);
        $this->assertNull($metadata['object']['content']);
        $this->assertArrayNotHasKey('scalar', $metadata);
    }

    public function testMetadataAndTaxonomySettersDoNotCastObjectsToTheirInternals(): void
    {
        $flex = new Flex([], ['object' => $this->grav['config']->get('system.flex', [])]);
        $flex->addDirectoryType('pages', 'blueprints://flex/pages.yaml', ['enabled' => true]);
        $flexPage = $flex->getDirectory('pages')->createObject(['header' => ['title' => 'Page'], 'markdown' => 'Text'], 'page');

        foreach ([$this->page(), $flexPage] as $page) {
            $this->assertSame([], $page->metadata($this->grav), $page::class);
            $this->assertSame(
                ['note' => ['name' => 'note', 'extra' => null]],
                $page->metadata(['note' => ['name' => 'note', 'extra' => $this->grav]]),
                $page::class
            );
            $this->assertSame(['u' => [], 'tag' => ['a', '1']], $page->taxonomy(['u' => $this->grav['uri'], 'tag' => ['a', 1]]), $page::class);
        }

        $this->assertSame([], $this->page()->taxonomy($this->page()));
        $this->assertSame(['tag' => ['a']], $this->page()->taxonomy((object) ['tag' => 'a']));
        $this->assertSame(['note' => ['name' => 'note']], $this->page()->metadata((object) ['note' => ['name' => 'note']]));
    }

    public function testTitleAndMenuSettersKeepTextOnly(): void
    {
        $page = $this->page();

        $this->assertSame('<b>x</b>', $page->title(new \Twig\Markup('<b>x</b>', 'UTF-8')));
        $this->assertSame('<i>y</i>', $page->menu(new \Twig\Markup('<i>y</i>', 'UTF-8')));
        $this->assertSame('Plain', $page->title('Plain'));
        $this->assertSame('5', $page->menu(5));

        $this->assertIsString($page->title($this->grav));
        $this->assertIsString($page->menu($this->grav));
    }

    public function testMediaSetterDoesNotChangeTheSharedMediaCache(): void
    {
        $page = $this->page();
        $id = $page->id();
        $own = $page->media();
        $other = new Media($this->folder . '/media');

        $page->media($other);

        $this->assertSame($other, $page->media());
        $this->assertNotSame($id, $page->id());

        // A fresh object for the same page still finds its own folder's media.
        $fresh = $this->page();
        $fresh->id($id);
        $this->assertSame(array_keys($own->all()), array_keys($fresh->media()->all()));
        $this->assertArrayNotHasKey('other.txt', $fresh->media()->all());
    }

    public function testContentSetterUsesAnIdTheIndexNeverGives(): void
    {
        $page = $this->page();
        $indexId = time() . md5((string) $page->filePath());
        $page->id($indexId);
        $page->process(['twig' => false, 'markdown' => false]);

        $page->content('Changed');

        $this->assertStringNotContainsString($indexId, $page->id());
        $this->assertStringStartsWith('mem-', substr($page->id(), strlen((string) $this->grav['language']->getLanguage())));

        $page->header(['title' => 'Other']);
        $this->assertStringContainsString('mem-', $page->id());
        $this->assertNotSame($indexId, $page->getCacheKey());
    }

    public function testDefaultIdIsNotIndexShaped(): void
    {
        // A page that was never given an id.
        $page = new Page();

        $this->assertStringContainsString('mem-', $page->id());
    }

    public function testInitKeepsTheIdOfTheFile(): void
    {
        // The id is the cache key of the page's content and media: a page built
        // from the same file on the next request has to find them again.
        $id = $this->page()->id();

        $this->assertStringNotContainsString('mem-', $id);
        $this->assertSame($id, $this->page()->id());
    }

    public function testMemoryIdKeepsContentAndMediaOutOfTheCache(): void
    {
        $this->grav['config']->set('system.cache.enabled', true);
        file_put_contents($this->folder . '/01.page/notes.txt', 'x');

        // An in-memory cache, so the test can see what the page stores.
        $cache = new class($this->grav) extends \TestCache {
            /** @var array<string, mixed> */
            public $store = [];
            /** @var ArrayAdapter|null */
            public $media;

            public function fetch($id)
            {
                return $this->store[$id] ?? false;
            }

            public function save($id, $data, $lifetime = null)
            {
                $this->store[$id] = $data;
            }

            public function getSimpleCache()
            {
                $this->media ??= new ArrayAdapter();

                return new Psr16Cache($this->media);
            }
        };
        unset($this->grav['cache']);
        $this->grav['cache'] = $cache;
        // Entries of the content cache and of the media cache (which also lists its misses, as null).
        $stored = static fn(): array => [count($cache->store), count(array_filter($cache->media->getValues()))];

        // A page built from its file on every request, as plugins build theirs, stores once.
        foreach ([1, 2] as $request) {
            $page = $this->page();
            $page->process(['twig' => false, 'markdown' => false]);
            $page->content();
            $page->media();
        }
        $this->assertSame([1, 1], $stored());

        // Content set in memory gets an id no other request has, so storing it would
        // only leave an entry behind on each request.
        foreach ([1, 2] as $request) {
            $page = $this->page();
            $page->process(['twig' => false, 'markdown' => false]);
            $page->content('Changed');
            $page->media();

            $this->assertSame('Changed', $page->content());
            $this->assertArrayHasKey('notes.txt', $page->media()->all());
        }
        $this->assertSame([1, 1], $stored());
    }

    public function testHeaderLanguageIsALanguageCode(): void
    {
        $page = $this->page();
        $this->assertNull($page->language());

        // Callers build the page's file name from the language: <template>.<language>.md
        foreach (['x/y', 'x/../../media/other', '..', 'fr.md', "f\0r", ['fr']] as $language) {
            $page->header(['title' => 'Page', 'language' => $language]);
            $this->assertNull($page->language());
        }

        foreach (['fr', 'pt-BR', 'zh_Hans', ''] as $language) {
            $page->header(['title' => 'Page', 'language' => " {$language} "]);
            $this->assertSame($language, $page->language());
        }
    }

    public function testNameIsAFileInThePageFolder(): void
    {
        $page = $this->page();

        $page->name('item.x/../../media/other.md');
        $this->assertSame('other.md', $page->name());
        $this->assertSame($this->folder . '/01.page/other.md', $page->filePath());

        $page->name('item.fr.md');
        $this->assertSame('item.fr.md', $page->name());
    }

    private function page(): Page
    {
        $page = new Page();
        $page->init(new \SplFileInfo($this->folder . '/01.page/default.md'));

        return $page;
    }
}
