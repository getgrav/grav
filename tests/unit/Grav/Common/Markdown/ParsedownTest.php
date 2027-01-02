<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Common\Page\Markdown\Excerpts;
use Grav\Common\Uri;
use Grav\Common\Config\Config;
use Grav\Common\Page\Pages;
use Grav\Common\Markdown\Parsedown;
use Grav\Common\Language\Language;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;

/**
 * Class ParsedownTest
 */
class ParsedownTest extends \PHPUnit\Framework\TestCase
{
    /** @var Parsedown $parsedown */
    protected $parsedown;

    /** @var Grav $grav */
    protected $grav;

    /** @var Pages $pages */
    protected $pages;

    /** @var Config $config */
    protected $config;

    /** @var  Uri $uri */
    protected $uri;

    /** @var  Language $language */
    protected $language;

    protected $old_home;

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();
        $this->pages = $this->grav['pages'];
        $this->config = $this->grav['config'];
        $this->uri = $this->grav['uri'];
        $this->language = $this->grav['language'];
        $this->old_home = $this->config->get('system.home.alias');
        $this->config->set('system.home.alias', '/item1');
        $this->config->set('system.absolute_urls', false);
        $this->config->set('system.languages.supported', []);

        unset($this->grav['language']);
        $this->grav['language'] = new Language($this->grav);

        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $locator->addPath('page', '', 'tests/fake/nested-site/user/pages', false);
        $this->pages->init();

        $defaults = [
            'markdown' => [
                'extra'            => false,
                'auto_line_breaks' => false,
                'auto_url_links'   => false,
                'escape_markup'    => false,
                'special_chars'    => ['>' => 'gt', '<' => 'lt'],
            ],
            'images' => $this->config->get('system.images', [])
        ];
        $page = $this->pages->find('/item2/item2-2');

        $excerpts = new Excerpts($page, $defaults);
        $this->parsedown = new Parsedown($excerpts);
    }

    protected function tearDown(): void
    {
        $this->config->set('system.home.alias', $this->old_home);
    }

    public function testImages(): void
    {
        $this->config->set('system.languages.supported', ['fr','en']);
        unset($this->grav['language']);
        $this->grav['language'] = new Language($this->grav);
        $this->uri->initializeWithURL('http://testing.dev/fr/item2/item2-2')->init();

        self::assertSame(
            '<p><img alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg)')
        );
        self::assertMatchesRegularExpression(
            '|<p><img alt="" src="\/images\/.*-cache-image.jpe?g\?foo=1" \/><\/p>|',
            $this->parsedown->text('![](cache-image.jpg?cropResize=200,200&foo)')
        );

        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertSame(
            '<p><img alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg)')
        );
        self::assertMatchesRegularExpression(
            '|<p><img alt="" src="\/images\/.*-cache-image.jpe?g\?foo=1" \/><\/p>|',
            $this->parsedown->text('![](cache-image.jpg?cropResize=200,200&foo)')
        );
        self::assertMatchesRegularExpression(
            '|<p><img alt="" src="\/images\/.*-home-cache-image.jpe?g" \/><\/p>|',
            $this->parsedown->text('![](/home-cache-image.jpg?cache)')
        );
        self::assertSame(
            '<p><img src="/item2/item2-2/missing-image.jpg" alt="" /></p>',
            $this->parsedown->text('![](missing-image.jpg)')
        );
        self::assertSame(
            '<p><img src="/home-missing-image.jpg" alt="" /></p>',
            $this->parsedown->text('![](/home-missing-image.jpg)')
        );
        self::assertSame(
            '<p><img src="/home-missing-image.jpg" alt="" /></p>',
            $this->parsedown->text('![](/home-missing-image.jpg)')
        );
        self::assertSame(
            '<p><img src="https://getgrav-grav.netdna-ssl.com/user/pages/media/grav-logo.svg" alt="" /></p>',
            $this->parsedown->text('![](https://getgrav-grav.netdna-ssl.com/user/pages/media/grav-logo.svg)')
        );
    }

    public function testImagesSubDir(): void
    {
        $this->config->set('system.images.cache_all', false);
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertMatchesRegularExpression(
            '|<p><img alt="" src="\/subdir\/images\/.*-home-cache-image.jpe?g" \/><\/p>|',
            $this->parsedown->text('![](/home-cache-image.jpg?cache)')
        );
        self::assertSame(
            '<p><img alt="" src="/subdir/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg)')
        );
        self::assertMatchesRegularExpression(
            '|<p><img alt="" src="\/subdir\/images\/.*-cache-image.jpe?g" \/><\/p>|',
            $this->parsedown->text('![](cache-image.jpg?cache)')
        );
        self::assertSame(
            '<p><img src="/subdir/item2/item2-2/missing-image.jpg" alt="" /></p>',
            $this->parsedown->text('![](missing-image.jpg)')
        );
        self::assertSame(
            '<p><img src="/subdir/home-missing-image.jpg" alt="" /></p>',
            $this->parsedown->text('![](/home-missing-image.jpg)')
        );
    }

    public function testImagesAbsoluteUrls(): void
    {
        $this->config->set('system.absolute_urls', true);
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertSame(
            '<p><img alt="" src="http://testing.dev/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg)')
        );
        self::assertMatchesRegularExpression(
            '|<p><img alt="" src="http:\/\/testing.dev\/images\/.*-cache-image.jpe?g" \/><\/p>|',
            $this->parsedown->text('![](cache-image.jpg?cache)')
        );
        self::assertMatchesRegularExpression(
            '|<p><img alt="" src="http:\/\/testing.dev\/images\/.*-home-cache-image.jpe?g" \/><\/p>|',
            $this->parsedown->text('![](/home-cache-image.jpg?cache)')
        );
        self::assertSame(
            '<p><img src="http://testing.dev/item2/item2-2/missing-image.jpg" alt="" /></p>',
            $this->parsedown->text('![](missing-image.jpg)')
        );
        self::assertSame(
            '<p><img src="http://testing.dev/home-missing-image.jpg" alt="" /></p>',
            $this->parsedown->text('![](/home-missing-image.jpg)')
        );
    }

    public function testImagesSubDirAbsoluteUrls(): void
    {
        $this->config->set('system.absolute_urls', true);
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertSame(
            '<p><img alt="" src="http://testing.dev/subdir/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg)')
        );
        self::assertMatchesRegularExpression(
            '|<p><img alt="" src="http:\/\/testing.dev\/subdir\/images\/.*-cache-image.jpe?g" \/><\/p>|',
            $this->parsedown->text('![](cache-image.jpg?cache)')
        );
        self::assertMatchesRegularExpression(
            '|<p><img alt="" src="http:\/\/testing.dev\/subdir\/images\/.*-home-cache-image.jpe?g" \/><\/p>|',
            $this->parsedown->text('![](/home-cache-image.jpg?cropResize=200,200)')
        );
        self::assertSame(
            '<p><img src="http://testing.dev/subdir/item2/item2-2/missing-image.jpg" alt="" /></p>',
            $this->parsedown->text('![](missing-image.jpg)')
        );
        self::assertSame(
            '<p><img src="http://testing.dev/subdir/home-missing-image.jpg" alt="" /></p>',
            $this->parsedown->text('![](/home-missing-image.jpg)')
        );
    }

    public function testImagesAttributes(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertSame(
            '<p><img title="My Title" alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg "My Title")')
        );
        self::assertSame(
            '<p><img alt="" class="foo" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg?classes=foo)')
        );
        self::assertSame(
            '<p><img alt="" class="foo bar" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg?classes=foo,bar)')
        );
        self::assertSame(
            '<p><img alt="" id="foo" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg?id=foo)')
        );
        self::assertSame(
            '<p><img alt="Alt Text" id="foo" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![Alt Text](sample-image.jpg?id=foo)')
        );
        self::assertSame(
            '<p><img alt="Alt Text" class="bar" id="foo" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![Alt Text](sample-image.jpg?class=bar&id=foo)')
        );
        self::assertSame(
            '<p><img title="My Title" alt="Alt Text" class="bar" id="foo" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![Alt Text](sample-image.jpg?class=bar&id=foo "My Title")')
        );
    }

    public function testImagesDefaults(): void
    {
        /**
         * Testing default 'loading'
        */

        $this->setImagesDefaults(['loading' => 'auto']);


        // loading should NOT be added to image by default
        self::assertSame(
            '<p><img alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg)')
        );

        // loading="lazy" should be added when default is overridden by ?loading=lazy
        self::assertSame(
            '<p><img loading="lazy" alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg?loading=lazy)')
        );

        $this->setImagesDefaults(['loading' => 'lazy']);

        // loading="lazy" should be added by default
        self::assertSame(
            '<p><img loading="lazy" alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg)')
        );

        // loading should not be added when default is overridden by ?loading=auto
        self::assertSame(
            '<p><img alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg?loading=auto)')
        );

        // loading="eager" should be added when default is overridden by ?loading=eager
        self::assertSame(
            '<p><img loading="eager" alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg?loading=eager)')
        );

    }

    public function testCLSAutoSizes(): void
    {
        $this->config->set('system.images.cls.auto_sizes', false);
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertSame(
            '<p><img alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg)')
        );

        self::assertSame(
            '<p><img height="1" width="1" alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg?height=1&width=1)')
        );

        self::assertSame(
            '<p><img alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" width="1024" height="768" /></p>',
            $this->parsedown->text('![](sample-image.jpg?autoSizes=true)')
        );

        $this->config->set('system.images.cls.auto_sizes', true);

        self::assertSame(
            '<p><img alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" width="1024" height="768" /></p>',
            $this->parsedown->text('![](sample-image.jpg?reset)')
        );

        self::assertSame(
            '<p><img height="1" width="1" alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg?height=1&width=1)')
        );

        self::assertSame(
            '<p><img alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg?autoSizes=false)')
        );

        self::assertMatchesRegularExpression(
            '/width="400" height="200"/',
            $this->parsedown->text('![](sample-image.jpg?reset&resize=400,200)')
        );

        $this->config->set('system.images.cls.retina_scale', 2);


        self::assertMatchesRegularExpression(
            '/width="400" height="200"/',
            $this->parsedown->text('![](sample-image.jpg?reset&resize=800,400)')
        );

        $this->config->set('system.images.cls.retina_scale', 4);

        self::assertMatchesRegularExpression(
            '/width="200" height="100"/',
            $this->parsedown->text('![](sample-image.jpg?reset&resize=800,400)')
        );

        self::assertMatchesRegularExpression(
            '/width="266" height="133"/',
            $this->parsedown->text('![](sample-image.jpg?reset&resize=800,400&retinaScale=3)')
        );

        $this->config->set('system.images.cls.aspect_ratio', true);

        self::assertMatchesRegularExpression(
            '/style="--aspect-ratio: 800\/400;"/',
            $this->parsedown->text('![](sample-image.jpg?reset&resize=800,400)')
        );

        $this->config->set('system.images.cls.aspect_ratio', false);

        self::assertMatchesRegularExpression(
            '/style="--aspect-ratio: 800\/400;"/',
            $this->parsedown->text('![](sample-image.jpg?reset&resize=800,400&aspectRatio=true)')
        );

    }

    public function testRootImages(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/')->init();

        $defaults = [
            'markdown' => [
                'extra'            => false,
                'auto_line_breaks' => false,
                'auto_url_links'   => false,
                'escape_markup'    => false,
                'special_chars'    => ['>' => 'gt', '<' => 'lt'],
            ],
            'images' => $this->config->get('system.images', [])
        ];
        $page = $this->pages->find('/');
        $excerpts = new Excerpts($page, $defaults);
        $this->parsedown = new Parsedown($excerpts);

        self::assertSame(
            '<p><img alt="" src="/tests/fake/nested-site/user/pages/01.item1/home-sample-image.jpg" /></p>',
            $this->parsedown->text('![](home-sample-image.jpg)')
        );
        self::assertMatchesRegularExpression(
            '|<p><img alt="" src="\/images\/.*-home-cache-image.jpe?g" \/><\/p>|',
            $this->parsedown->text('![](home-cache-image.jpg?cache)')
        );
        self::assertMatchesRegularExpression(
            '|<p><img alt="" src="\/images\/.*-home-cache-image.jpe?g\?foo=1" \/><\/p>|',
            $this->parsedown->text('![](home-cache-image.jpg?cropResize=200,200&foo)')
        );
        self::assertSame(
            '<p><img src="/home-missing-image.jpg" alt="" /></p>',
            $this->parsedown->text('![](/home-missing-image.jpg)')
        );

        $this->config->set('system.languages.supported', ['fr','en']);
        unset($this->grav['language']);
        $this->grav['language'] = new Language($this->grav);
        $this->uri->initializeWithURL('http://testing.dev/fr/item2/item2-2')->init();

        self::assertSame(
            '<p><img alt="" src="/tests/fake/nested-site/user/pages/01.item1/home-sample-image.jpg" /></p>',
            $this->parsedown->text('![](home-sample-image.jpg)')
        );
    }

    public function testRootImagesSubDirAbsoluteUrls(): void
    {
        $this->config->set('system.absolute_urls', true);
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertSame(
            '<p><img alt="" src="http://testing.dev/subdir/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
            $this->parsedown->text('![](sample-image.jpg)')
        );
        self::assertMatchesRegularExpression(
            '|<p><img alt="" src="http:\/\/testing.dev\/subdir\/images\/.*-cache-image.jpe?g" \/><\/p>|',
            $this->parsedown->text('![](cache-image.jpg?cache)')
        );
        self::assertMatchesRegularExpression(
            '|<p><img alt="" src="http:\/\/testing.dev\/subdir\/images\/.*-home-cache-image.jpe?g" \/><\/p>|',
            $this->parsedown->text('![](/home-cache-image.jpg?cropResize=200,200)')
        );
        self::assertSame(
            '<p><img src="http://testing.dev/subdir/item2/item2-2/missing-image.jpg" alt="" /></p>',
            $this->parsedown->text('![](missing-image.jpg)')
        );
        self::assertSame(
            '<p><img src="http://testing.dev/subdir/home-missing-image.jpg" alt="" /></p>',
            $this->parsedown->text('![](/home-missing-image.jpg)')
        );
    }

    public function testRootAbsoluteLinks(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/')->init();

        $defaults = [
            'markdown' => [
                'extra'            => false,
                'auto_line_breaks' => false,
                'auto_url_links'   => false,
                'escape_markup'    => false,
                'special_chars'    => ['>' => 'gt', '<' => 'lt'],
            ],
            'images' => $this->config->get('system.images', [])
        ];
        $page = $this->pages->find('/');
        $excerpts = new Excerpts($page, $defaults);
        $this->parsedown = new Parsedown($excerpts);

        self::assertSame(
            '<p><a href="/item1/item1-3">Down a Level</a></p>',
            $this->parsedown->text('[Down a Level](item1-3)')
        );

        self::assertSame(
            '<p><a href="/item2">Peer Page</a></p>',
            $this->parsedown->text('[Peer Page](../item2)')
        );

        self::assertSame(
            '<p><a href="/?foo=bar">With Query</a></p>',
            $this->parsedown->text('[With Query](?foo=bar)')
        );
        self::assertSame(
            '<p><a href="/foo:bar">With Param</a></p>',
            $this->parsedown->text('[With Param](/foo:bar)')
        );
        self::assertSame(
            '<p><a href="#foo">With Anchor</a></p>',
            $this->parsedown->text('[With Anchor](#foo)')
        );

        $this->config->set('system.languages.supported', ['fr','en']);
        unset($this->grav['language']);
        $this->grav['language'] = new Language($this->grav);
        $this->uri->initializeWithURL('http://testing.dev/fr/item2/item2-2')->init();

        self::assertSame(
            '<p><a href="/fr/item2">Peer Page</a></p>',
            $this->parsedown->text('[Peer Page](../item2)')
        );
        self::assertSame(
            '<p><a href="/fr/item1/item1-3">Down a Level</a></p>',
            $this->parsedown->text('[Down a Level](item1-3)')
        );
        self::assertSame(
            '<p><a href="/fr/?foo=bar">With Query</a></p>',
            $this->parsedown->text('[With Query](?foo=bar)')
        );
        self::assertSame(
            '<p><a href="/fr/foo:bar">With Param</a></p>',
            $this->parsedown->text('[With Param](/foo:bar)')
        );
        self::assertSame(
            '<p><a href="#foo">With Anchor</a></p>',
            $this->parsedown->text('[With Anchor](#foo)')
        );
    }


    public function testAnchorLinksLangRelativeUrls(): void
    {
        $this->config->set('system.languages.supported', ['fr','en']);
        unset($this->grav['language']);
        $this->grav['language'] = new Language($this->grav);
        $this->uri->initializeWithURL('http://testing.dev/fr/item2/item2-2')->init();

        self::assertSame(
            '<p><a href="#foo">Current Anchor</a></p>',
            $this->parsedown->text('[Current Anchor](#foo)')
        );
        self::assertSame(
            '<p><a href="/fr/#foo">Root Anchor</a></p>',
            $this->parsedown->text('[Root Anchor](/#foo)')
        );
        self::assertSame(
            '<p><a href="/fr/item2/item2-1#foo">Peer Anchor</a></p>',
            $this->parsedown->text('[Peer Anchor](../item2-1#foo)')
        );
        self::assertSame(
            '<p><a href="/fr/item2/item2-1#foo">Peer Anchor 2</a></p>',
            $this->parsedown->text('[Peer Anchor 2](../item2-1/#foo)')
        );
    }

    public function testAnchorLinksLangAbsoluteUrls(): void
    {
        $this->config->set('system.absolute_urls', true);
        $this->config->set('system.languages.supported', ['fr','en']);
        unset($this->grav['language']);
        $this->grav['language'] = new Language($this->grav);
        $this->uri->initializeWithURL('http://testing.dev/fr/item2/item2-2')->init();

        self::assertSame(
            '<p><a href="#foo">Current Anchor</a></p>',
            $this->parsedown->text('[Current Anchor](#foo)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/fr/item2/item2-1#foo">Peer Anchor</a></p>',
            $this->parsedown->text('[Peer Anchor](../item2-1#foo)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/fr/item2/item2-1#foo">Peer Anchor 2</a></p>',
            $this->parsedown->text('[Peer Anchor 2](../item2-1/#foo)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/fr/#foo">Root Anchor</a></p>',
            $this->parsedown->text('[Root Anchor](/#foo)')
        );
    }


    public function testExternalLinks(): void
    {
        self::assertSame(
            '<p><a href="http://www.cnn.com">cnn.com</a></p>',
            $this->parsedown->text('[cnn.com](http://www.cnn.com)')
        );
        self::assertSame(
            '<p><a href="https://www.google.com">google.com</a></p>',
            $this->parsedown->text('[google.com](https://www.google.com)')
        );
        self::assertSame(
            '<p><a href="https://github.com/getgrav/grav/issues/new?title=%5Badd-resource%5D%20New%20Plugin%2FTheme&amp;body=Hello%20%2A%2AThere%2A%2A">complex url</a></p>',
            $this->parsedown->text('[complex url](https://github.com/getgrav/grav/issues/new?title=[add-resource]%20New%20Plugin/Theme&body=Hello%20**There**)')
        );
    }

    public function testExternalLinksToIpv6Hosts(): void
    {
        self::assertSame(
            '<p><a href="http://[2001:db8::1]/docs">docs</a></p>',
            $this->parsedown->text('[docs](http://[2001:db8::1]/docs)')
        );
        self::assertSame(
            '<p>Open <a href="http://[::1]/">local</a> here</p>',
            $this->parsedown->text('Open [local](http://[::1]/) here')
        );
        self::assertSame(
            '<p>See <a href="https://[2001:db8::1]:8443/status?full=1">status</a></p>',
            $this->parsedown->text('See [status](https://[2001:db8::1]:8443/status?full=1)')
        );
        self::assertSame(
            '<p><img src="http://[2001:db8::1]/chart.png" alt="chart" /></p>',
            $this->parsedown->text('![chart](http://[2001:db8::1]/chart.png)')
        );
    }

    public function testExternalLinksSubDir(): void
    {
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertSame(
            '<p><a href="http://www.cnn.com">cnn.com</a></p>',
            $this->parsedown->text('[cnn.com](http://www.cnn.com)')
        );
        self::assertSame(
            '<p><a href="https://www.google.com">google.com</a></p>',
            $this->parsedown->text('[google.com](https://www.google.com)')
        );
    }

    public function testExternalLinksSubDirAbsoluteUrls(): void
    {
        $this->config->set('system.absolute_urls', true);
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertSame(
            '<p><a href="http://www.cnn.com">cnn.com</a></p>',
            $this->parsedown->text('[cnn.com](http://www.cnn.com)')
        );
        self::assertSame(
            '<p><a href="https://www.google.com">google.com</a></p>',
            $this->parsedown->text('[google.com](https://www.google.com)')
        );
    }

    public function testAnchorLinksRelativeUrls(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertSame(
            '<p><a href="#foo">Current Anchor</a></p>',
            $this->parsedown->text('[Current Anchor](#foo)')
        );
        self::assertSame(
            '<p><a href="/#foo">Root Anchor</a></p>',
            $this->parsedown->text('[Root Anchor](/#foo)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-1#foo">Peer Anchor</a></p>',
            $this->parsedown->text('[Peer Anchor](../item2-1#foo)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-1#foo">Peer Anchor 2</a></p>',
            $this->parsedown->text('[Peer Anchor 2](../item2-1/#foo)')
        );
    }

    public function testAnchorLinksAbsoluteUrls(): void
    {
        $this->config->set('system.absolute_urls', true);
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertSame(
            '<p><a href="#foo">Current Anchor</a></p>',
            $this->parsedown->text('[Current Anchor](#foo)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/item2/item2-1#foo">Peer Anchor</a></p>',
            $this->parsedown->text('[Peer Anchor](../item2-1#foo)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/item2/item2-1#foo">Peer Anchor 2</a></p>',
            $this->parsedown->text('[Peer Anchor 2](../item2-1/#foo)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/#foo">Root Anchor</a></p>',
            $this->parsedown->text('[Root Anchor](/#foo)')
        );
    }

    public function testAnchorLinksWithPortAbsoluteUrls(): void
    {
        $this->config->set('system.absolute_urls', true);
        $this->uri->initializeWithURL('http://testing.dev:8080/item2/item2-2')->init();

        self::assertSame(
            '<p><a href="http://testing.dev:8080/item2/item2-1#foo">Peer Anchor</a></p>',
            $this->parsedown->text('[Peer Anchor](../item2-1#foo)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev:8080/item2/item2-1#foo">Peer Anchor 2</a></p>',
            $this->parsedown->text('[Peer Anchor 2](../item2-1/#foo)')
        );
        self::assertSame(
            '<p><a href="#foo">Current Anchor</a></p>',
            $this->parsedown->text('[Current Anchor](#foo)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev:8080/#foo">Root Anchor</a></p>',
            $this->parsedown->text('[Root Anchor](/#foo)')
        );
    }

    public function testAnchorLinksBehindReverseProxyAbsoluteUrls(): void
    {
        // The base URL and the cache key have no port behind a reverse proxy; links follow them.
        $this->config->set('system.absolute_urls', true);
        $this->config->set('system.reverse_proxy_setup', true);
        try {
            $this->uri->initializeWithURL('http://testing.dev:8080/item2/item2-2')->init();

            self::assertSame(
                '<p><a href="http://testing.dev/item2/item2-1#foo">Peer Anchor</a></p>',
                $this->parsedown->text('[Peer Anchor](../item2-1#foo)')
            );
            self::assertSame(
                '<p><a href="http://testing.dev/#foo">Root Anchor</a></p>',
                $this->parsedown->text('[Root Anchor](/#foo)')
            );
        } finally {
            $this->config->set('system.reverse_proxy_setup', false);
        }
    }

    public function testAnchorLinksSubDirRelativeUrls(): void
    {
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertSame(
            '<p><a href="/subdir/item2/item2-1#foo">Peer Anchor</a></p>',
            $this->parsedown->text('[Peer Anchor](../item2-1#foo)')
        );
        self::assertSame(
            '<p><a href="/subdir/item2/item2-1#foo">Peer Anchor 2</a></p>',
            $this->parsedown->text('[Peer Anchor 2](../item2-1/#foo)')
        );
        self::assertSame(
            '<p><a href="#foo">Current Anchor</a></p>',
            $this->parsedown->text('[Current Anchor](#foo)')
        );
        self::assertSame(
            '<p><a href="/subdir/#foo">Root Anchor</a></p>',
            $this->parsedown->text('[Root Anchor](/#foo)')
        );
    }

    public function testAnchorLinksSubDirAbsoluteUrls(): void
    {
        $this->config->set('system.absolute_urls', true);
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2/item2-1#foo">Peer Anchor</a></p>',
            $this->parsedown->text('[Peer Anchor](../item2-1#foo)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2/item2-1#foo">Peer Anchor 2</a></p>',
            $this->parsedown->text('[Peer Anchor 2](../item2-1/#foo)')
        );
        self::assertSame(
            '<p><a href="#foo">Current Anchor</a></p>',
            $this->parsedown->text('[Current Anchor](#foo)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/#foo">Root Anchor</a></p>',
            $this->parsedown->text('[Root Anchor](/#foo)')
        );
    }

    public function testSlugRelativeLinks(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertSame(
            '<p><a href="/">Up to Root Level</a></p>',
            $this->parsedown->text('[Up to Root Level](../..)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-1">Peer Page</a></p>',
            $this->parsedown->text('[Peer Page](../item2-1)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-2/item2-2-1">Down a Level</a></p>',
            $this->parsedown->text('[Down a Level](item2-2-1)')
        );
        self::assertSame(
            '<p><a href="/item2">Up a Level</a></p>',
            $this->parsedown->text('[Up a Level](..)')
        );
        self::assertSame(
            '<p><a href="/item3/item3-3">Up and Down</a></p>',
            $this->parsedown->text('[Up and Down](../../item3/item3-3)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-2/item2-2-1?foo=bar">Down a Level with Query</a></p>',
            $this->parsedown->text('[Down a Level with Query](item2-2-1?foo=bar)')
        );
        self::assertSame(
            '<p><a href="/item2?foo=bar">Up a Level with Query</a></p>',
            $this->parsedown->text('[Up a Level with Query](../?foo=bar)')
        );
        self::assertSame(
            '<p><a href="/item3/item3-3?foo=bar">Up and Down with Query</a></p>',
            $this->parsedown->text('[Up and Down with Query](../../item3/item3-3?foo=bar)')
        );
        self::assertSame(
            '<p><a href="/item3/item3-3/foo:bar">Up and Down with Param</a></p>',
            $this->parsedown->text('[Up and Down with Param](../../item3/item3-3/foo:bar)')
        );
        self::assertSame(
            '<p><a href="/item3/item3-3#foo">Up and Down with Anchor</a></p>',
            $this->parsedown->text('[Up and Down with Anchor](../../item3/item3-3#foo)')
        );
    }

    public function testSlugRelativeLinksAbsoluteUrls(): void
    {
        $this->config->set('system.absolute_urls', true);
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertSame(
            '<p><a href="http://testing.dev/item2/item2-1">Peer Page</a></p>',
            $this->parsedown->text('[Peer Page](../item2-1)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/item2/item2-2/item2-2-1">Down a Level</a></p>',
            $this->parsedown->text('[Down a Level](item2-2-1)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/item2">Up a Level</a></p>',
            $this->parsedown->text('[Up a Level](..)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/">Up to Root Level</a></p>',
            $this->parsedown->text('[Up to Root Level](../..)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/item3/item3-3">Up and Down</a></p>',
            $this->parsedown->text('[Up and Down](../../item3/item3-3)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/item2/item2-2/item2-2-1?foo=bar">Down a Level with Query</a></p>',
            $this->parsedown->text('[Down a Level with Query](item2-2-1?foo=bar)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/item2?foo=bar">Up a Level with Query</a></p>',
            $this->parsedown->text('[Up a Level with Query](../?foo=bar)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/item3/item3-3?foo=bar">Up and Down with Query</a></p>',
            $this->parsedown->text('[Up and Down with Query](../../item3/item3-3?foo=bar)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/item3/item3-3/foo:bar">Up and Down with Param</a></p>',
            $this->parsedown->text('[Up and Down with Param](../../item3/item3-3/foo:bar)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/item3/item3-3#foo">Up and Down with Anchor</a></p>',
            $this->parsedown->text('[Up and Down with Anchor](../../item3/item3-3#foo)')
        );
    }

    public function testSlugRelativeLinksSubDir(): void
    {
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertSame(
            '<p><a href="/subdir/item2/item2-1">Peer Page</a></p>',
            $this->parsedown->text('[Peer Page](../item2-1)')
        );
        self::assertSame(
            '<p><a href="/subdir/item2/item2-2/item2-2-1">Down a Level</a></p>',
            $this->parsedown->text('[Down a Level](item2-2-1)')
        );
        self::assertSame(
            '<p><a href="/subdir/item2">Up a Level</a></p>',
            $this->parsedown->text('[Up a Level](..)')
        );
        self::assertSame(
            '<p><a href="/subdir">Up to Root Level</a></p>',
            $this->parsedown->text('[Up to Root Level](../..)')
        );
        self::assertSame(
            '<p><a href="/subdir/item3/item3-3">Up and Down</a></p>',
            $this->parsedown->text('[Up and Down](../../item3/item3-3)')
        );
        self::assertSame(
            '<p><a href="/subdir/item2/item2-2/item2-2-1?foo=bar">Down a Level with Query</a></p>',
            $this->parsedown->text('[Down a Level with Query](item2-2-1?foo=bar)')
        );
        self::assertSame(
            '<p><a href="/subdir/item2?foo=bar">Up a Level with Query</a></p>',
            $this->parsedown->text('[Up a Level with Query](../?foo=bar)')
        );
        self::assertSame(
            '<p><a href="/subdir/item3/item3-3?foo=bar">Up and Down with Query</a></p>',
            $this->parsedown->text('[Up and Down with Query](../../item3/item3-3?foo=bar)')
        );
        self::assertSame(
            '<p><a href="/subdir/item3/item3-3/foo:bar">Up and Down with Param</a></p>',
            $this->parsedown->text('[Up and Down with Param](../../item3/item3-3/foo:bar)')
        );
        self::assertSame(
            '<p><a href="/subdir/item3/item3-3#foo">Up and Down with Anchor</a></p>',
            $this->parsedown->text('[Up and Down with Anchor](../../item3/item3-3#foo)')
        );
    }

    public function testSlugRelativeLinksSubDirAbsoluteUrls(): void
    {
        $this->config->set('system.absolute_urls', true);
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2/item2-1">Peer Page</a></p>',
            $this->parsedown->text('[Peer Page](../item2-1)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2/item2-2/item2-2-1">Down a Level</a></p>',
            $this->parsedown->text('[Down a Level](item2-2-1)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2">Up a Level</a></p>',
            $this->parsedown->text('[Up a Level](..)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir">Up to Root Level</a></p>',
            $this->parsedown->text('[Up to Root Level](../..)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item3/item3-3">Up and Down</a></p>',
            $this->parsedown->text('[Up and Down](../../item3/item3-3)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2/item2-2/item2-2-1?foo=bar">Down a Level with Query</a></p>',
            $this->parsedown->text('[Down a Level with Query](item2-2-1?foo=bar)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2?foo=bar">Up a Level with Query</a></p>',
            $this->parsedown->text('[Up a Level with Query](../?foo=bar)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item3/item3-3?foo=bar">Up and Down with Query</a></p>',
            $this->parsedown->text('[Up and Down with Query](../../item3/item3-3?foo=bar)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item3/item3-3/foo:bar">Up and Down with Param</a></p>',
            $this->parsedown->text('[Up and Down with Param](../../item3/item3-3/foo:bar)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item3/item3-3#foo">Up and Down with Anchor</a></p>',
            $this->parsedown->text('[Up and Down with Anchor](../../item3/item3-3#foo)')
        );
    }


    public function testDirectoryRelativeLinks(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertSame(
            '<p><a href="/item3/item3-3/foo:bar">Up and Down with Param</a></p>',
            $this->parsedown->text('[Up and Down with Param](../../03.item3/03.item3-3/foo:bar)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-1">Peer Page</a></p>',
            $this->parsedown->text('[Peer Page](../01.item2-1)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-2/item2-2-1">Down a Level</a></p>',
            $this->parsedown->text('[Down a Level](01.item2-2-1)')
        );
        self::assertSame(
            '<p><a href="/item3/item3-3">Up and Down</a></p>',
            $this->parsedown->text('[Up and Down](../../03.item3/03.item3-3)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-2/item2-2-1?foo=bar">Down a Level with Query</a></p>',
            $this->parsedown->text('[Down a Level with Query](01.item2-2-1?foo=bar)')
        );
        self::assertSame(
            '<p><a href="/item3/item3-3?foo=bar">Up and Down with Query</a></p>',
            $this->parsedown->text('[Up and Down with Query](../../03.item3/03.item3-3?foo=bar)')
        );
        self::assertSame(
            '<p><a href="/item3/item3-3#foo">Up and Down with Anchor</a></p>',
            $this->parsedown->text('[Up and Down with Anchor](../../03.item3/03.item3-3#foo)')
        );
    }


    public function testAbsoluteLinks(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertSame(
            '<p><a href="/">Root</a></p>',
            $this->parsedown->text('[Root](/)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-1">Peer Page</a></p>',
            $this->parsedown->text('[Peer Page](/item2/item2-1)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-2/item2-2-1">Down a Level</a></p>',
            $this->parsedown->text('[Down a Level](/item2/item2-2/item2-2-1)')
        );
        self::assertSame(
            '<p><a href="/item2">Up a Level</a></p>',
            $this->parsedown->text('[Up a Level](/item2)')
        );
        self::assertSame(
            '<p><a href="/item2?foo=bar">With Query</a></p>',
            $this->parsedown->text('[With Query](/item2?foo=bar)')
        );
        self::assertSame(
            '<p><a href="/item2/foo:bar">With Param</a></p>',
            $this->parsedown->text('[With Param](/item2/foo:bar)')
        );
        self::assertSame(
            '<p><a href="/item2#foo">With Anchor</a></p>',
            $this->parsedown->text('[With Anchor](/item2#foo)')
        );
    }

    public function testDirectoryAbsoluteLinksSubDir(): void
    {
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertSame(
            '<p><a href="/subdir/">Root</a></p>',
            $this->parsedown->text('[Root](/)')
        );
        self::assertSame(
            '<p><a href="/subdir/item2/item2-1">Peer Page</a></p>',
            $this->parsedown->text('[Peer Page](/item2/item2-1)')
        );
        self::assertSame(
            '<p><a href="/subdir/item2/item2-2/item2-2-1">Down a Level</a></p>',
            $this->parsedown->text('[Down a Level](/item2/item2-2/item2-2-1)')
        );
        self::assertSame(
            '<p><a href="/subdir/item2">Up a Level</a></p>',
            $this->parsedown->text('[Up a Level](/item2)')
        );
        self::assertSame(
            '<p><a href="/subdir/item2?foo=bar">With Query</a></p>',
            $this->parsedown->text('[With Query](/item2?foo=bar)')
        );
        self::assertSame(
            '<p><a href="/subdir/item2/foo:bar">With Param</a></p>',
            $this->parsedown->text('[With Param](/item2/foo:bar)')
        );
        self::assertSame(
            '<p><a href="/subdir/item2#foo">With Anchor</a></p>',
            $this->parsedown->text('[With Anchor](/item2#foo)')
        );
    }

    public function testDirectoryAbsoluteLinksSubDirAbsoluteUrl(): void
    {
        $this->config->set('system.absolute_urls', true);
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertSame(
            '<p><a href="http://testing.dev/subdir/">Root</a></p>',
            $this->parsedown->text('[Root](/)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2/item2-1">Peer Page</a></p>',
            $this->parsedown->text('[Peer Page](/item2/item2-1)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2/item2-2/item2-2-1">Down a Level</a></p>',
            $this->parsedown->text('[Down a Level](/item2/item2-2/item2-2-1)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2">Up a Level</a></p>',
            $this->parsedown->text('[Up a Level](/item2)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2?foo=bar">With Query</a></p>',
            $this->parsedown->text('[With Query](/item2?foo=bar)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2/foo:bar">With Param</a></p>',
            $this->parsedown->text('[With Param](/item2/foo:bar)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2#foo">With Anchor</a></p>',
            $this->parsedown->text('[With Anchor](/item2#foo)')
        );
    }

    public function testSpecialProtocols(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertSame(
            '<p><a href="mailto:user@domain.com">mailto</a></p>',
            $this->parsedown->text('[mailto](mailto:user@domain.com)')
        );
        self::assertSame(
            '<p><a href="xmpp:xyx@domain.com">xmpp</a></p>',
            $this->parsedown->text('[xmpp](xmpp:xyx@domain.com)')
        );
        self::assertSame(
            '<p><a href="tel:123-555-12345">tel</a></p>',
            $this->parsedown->text('[tel](tel:123-555-12345)')
        );
        self::assertSame(
            '<p><a href="sms:123-555-12345">sms</a></p>',
            $this->parsedown->text('[sms](sms:123-555-12345)')
        );
        self::assertSame(
            '<p><a href="rdp://ts.example.com">ts.example.com</a></p>',
            $this->parsedown->text('[ts.example.com](rdp://ts.example.com)')
        );
    }

    public function testSpecialProtocolsSubDir(): void
    {
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertSame(
            '<p><a href="mailto:user@domain.com">mailto</a></p>',
            $this->parsedown->text('[mailto](mailto:user@domain.com)')
        );
        self::assertSame(
            '<p><a href="xmpp:xyx@domain.com">xmpp</a></p>',
            $this->parsedown->text('[xmpp](xmpp:xyx@domain.com)')
        );
        self::assertSame(
            '<p><a href="tel:123-555-12345">tel</a></p>',
            $this->parsedown->text('[tel](tel:123-555-12345)')
        );
        self::assertSame(
            '<p><a href="sms:123-555-12345">sms</a></p>',
            $this->parsedown->text('[sms](sms:123-555-12345)')
        );
        self::assertSame(
            '<p><a href="rdp://ts.example.com">ts.example.com</a></p>',
            $this->parsedown->text('[ts.example.com](rdp://ts.example.com)')
        );
    }

    public function testSpecialProtocolsSubDirAbsoluteUrl(): void
    {
        $this->config->set('system.absolute_urls', true);
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertSame(
            '<p><a href="mailto:user@domain.com">mailto</a></p>',
            $this->parsedown->text('[mailto](mailto:user@domain.com)')
        );
        self::assertSame(
            '<p><a href="xmpp:xyx@domain.com">xmpp</a></p>',
            $this->parsedown->text('[xmpp](xmpp:xyx@domain.com)')
        );
        self::assertSame(
            '<p><a href="tel:123-555-12345">tel</a></p>',
            $this->parsedown->text('[tel](tel:123-555-12345)')
        );
        self::assertSame(
            '<p><a href="sms:123-555-12345">sms</a></p>',
            $this->parsedown->text('[sms](sms:123-555-12345)')
        );
        self::assertSame(
            '<p><a href="rdp://ts.example.com">ts.example.com</a></p>',
            $this->parsedown->text('[ts.example.com](rdp://ts.example.com)')
        );
    }

    public function testReferenceLinks(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        $sample = '[relative link][r_relative]
                   [r_relative]: ../item2-3#blah';
        self::assertSame(
            '<p><a href="/item2/item2-3#blah">relative link</a></p>',
            $this->parsedown->text($sample)
        );

        $sample = '[absolute link][r_absolute]
                   [r_absolute]: /item3#blah';
        self::assertSame(
            '<p><a href="/item3#blah">absolute link</a></p>',
            $this->parsedown->text($sample)
        );

        $sample = '[external link][r_external]
                   [r_external]: http://www.cnn.com';
        self::assertSame(
            '<p><a href="http://www.cnn.com">external link</a></p>',
            $this->parsedown->text($sample)
        );
    }

    public function testAttributeLinks(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertSame(
            '<p><a href="#something" class="button">Anchor Class</a></p>',
            $this->parsedown->text('[Anchor Class](?classes=button#something)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-3" class="button">Relative Class</a></p>',
            $this->parsedown->text('[Relative Class](../item2-3?classes=button)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-3" id="unique">Relative ID</a></p>',
            $this->parsedown->text('[Relative ID](../item2-3?id=unique)')
        );
        self::assertSame(
            '<p><a href="https://github.com/getgrav/grav" class="button big">External</a></p>',
            $this->parsedown->text('[External](https://github.com/getgrav/grav?classes=button,big)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-3?id=unique">Relative Noprocess</a></p>',
            $this->parsedown->text('[Relative Noprocess](../item2-3?id=unique&noprocess)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-3" target="_blank">Relative Target</a></p>',
            $this->parsedown->text('[Relative Target](../item2-3?target=_blank)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-3" rel="nofollow">Relative Rel</a></p>',
            $this->parsedown->text('[Relative Rel](../item2-3?rel=nofollow)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-3?foo=bar&amp;baz=qux" rel="nofollow" class="button">Relative Mixed</a></p>',
            $this->parsedown->text('[Relative Mixed](../item2-3?foo=bar&baz=qux&rel=nofollow&class=button)')
        );
    }

    public function testInvalidLinks(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertSame(
            '<p><a href="/item2/item2-2/no-page">Non Existent Page</a></p>',
            $this->parsedown->text('[Non Existent Page](no-page)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-2/existing-file.zip">Existent File</a></p>',
            $this->parsedown->text('[Existent File](existing-file.zip)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-2/missing-file.zip">Non Existent File</a></p>',
            $this->parsedown->text('[Non Existent File](missing-file.zip)')
        );
    }

    public function testInvalidLinksSubDir(): void
    {
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertSame(
            '<p><a href="/subdir/item2/item2-2/no-page">Non Existent Page</a></p>',
            $this->parsedown->text('[Non Existent Page](no-page)')
        );
        self::assertSame(
            '<p><a href="/subdir/item2/item2-2/existing-file.zip">Existent File</a></p>',
            $this->parsedown->text('[Existent File](existing-file.zip)')
        );
        self::assertSame(
            '<p><a href="/subdir/item2/item2-2/missing-file.zip">Non Existent File</a></p>',
            $this->parsedown->text('[Non Existent File](missing-file.zip)')
        );
    }

    public function testInvalidLinksSubDirAbsoluteUrl(): void
    {
        $this->config->set('system.absolute_urls', true);
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/item2/item2-2', '/subdir')->init();

        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2/item2-2/no-page">Non Existent Page</a></p>',
            $this->parsedown->text('[Non Existent Page](no-page)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2/item2-2/existing-file.zip">Existent File</a></p>',
            $this->parsedown->text('[Existent File](existing-file.zip)')
        );
        self::assertSame(
            '<p><a href="http://testing.dev/subdir/item2/item2-2/missing-file.zip">Non Existent File</a></p>',
            $this->parsedown->text('[Non Existent File](missing-file.zip)')
        );
    }

    /**
     * The rendered content is cached under a key made of the site's origin, which a full
     * `custom_base_url` or `reverse_proxy_setup` takes away from the request. Absolute links
     * have to carry that origin too, or the Host header of the first request to render a
     * page decides where its links point for everyone.
     *
     * @dataProvider absoluteUrlOriginProvider
     */
    public function testAbsoluteUrlsUseSiteOrigin(string $custom_base, bool $reverse_proxy, string $request, string $origin): void
    {
        $current_base = $this->config->get('system.custom_base_url');
        $current_proxy = $this->config->get('system.reverse_proxy_setup');
        $this->config->set('system.absolute_urls', true);
        $this->config->set('system.custom_base_url', $custom_base);
        $this->config->set('system.reverse_proxy_setup', $reverse_proxy);

        try {
            $this->uri->initializeWithURL($request . '/item2/item2-2')->init();

            self::assertSame($origin, $this->uri->rootUrl(true));
            self::assertSame(
                '<p><a href="' . $origin . '/item2/item2-1">Peer Item</a></p>',
                $this->parsedown->text('[Peer Item](../item2-1)')
            );
            self::assertSame(
                '<p><a href="' . $origin . '/item2/item2-2/no-page">Non Existent Page</a></p>',
                $this->parsedown->text('[Non Existent Page](no-page)')
            );
            self::assertSame(
                '<p><img src="' . $origin . '/home-missing-image.jpg" alt="" /></p>',
                $this->parsedown->text('![](/home-missing-image.jpg)')
            );
        } finally {
            $this->config->set('system.custom_base_url', $current_base);
            $this->config->set('system.reverse_proxy_setup', $current_proxy);
        }
    }

    public static function absoluteUrlOriginProvider(): array
    {
        return [
            'request origin by default' => ['', false, 'https://testing.dev:8443', 'https://testing.dev:8443'],
            'custom base url, other host' => ['http://testing.dev', false, 'https://evil.example:8443', 'http://testing.dev'],
            'custom base url with port' => ['https://testing.dev:8443', false, 'http://evil.example', 'https://testing.dev:8443'],
            'reverse proxy, other port' => ['', true, 'http://testing.dev:8443', 'http://testing.dev'],
        ];
    }

    /**
     * An image written with the site's full URL is page media whichever host the request
     * rendering the page came in on, as that result is cached in the same way.
     */
    public function testImagesWithSiteHostAreLocalUnderCustomBaseUrl(): void
    {
        $current_base = $this->config->get('system.custom_base_url');
        $this->config->set('system.custom_base_url', 'http://testing.dev');

        try {
            $this->uri->initializeWithURL('http://evil.example/item2/item2-2')->init();

            self::assertSame(
                '<p><img alt="" src="/tests/fake/nested-site/user/pages/02.item2/02.item2-2/sample-image.jpg" /></p>',
                $this->parsedown->text('![](http://testing.dev/item2/item2-2/sample-image.jpg)')
            );
            self::assertSame(
                '<p><img src="http://evil.example/item2/item2-2/sample-image.jpg" alt="" /></p>',
                $this->parsedown->text('![](http://evil.example/item2/item2-2/sample-image.jpg)')
            );
        } finally {
            $this->config->set('system.custom_base_url', $current_base);
        }
    }

    /**
     * A pasted image is stored as a base64 data: URI. Its '+' characters were
     * decoded to spaces, so the image failed to load on the frontend
     * (getgrav/grav-premium-issues#628).
     */
    public function testDataUriImagesAreLeftAsWritten(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        $png = 'data:image/png;base64,iVBORw0KGgo+AAAANSUhEUg/AAA+BAAAAAQ==';
        self::assertSame(
            '<p><img src="' . $png . '" alt="pasted" /></p>',
            $this->parsedown->text('![pasted](' . $png . ')')
        );
        self::assertSame(
            '<p><img src="' . $png . '" alt="" /></p>',
            $this->parsedown->text('![](<' . $png . '>)')
        );

        // Percent-encoded SVG keeps its '+' in the media type and its %23,
        // which decoded to '#' would cut the image off at a fragment.
        $svg = 'data:image/svg+xml,%3Csvg%20fill=%23f00%3E%3C/svg%3E';
        self::assertSame(
            '<p><img src="' . $svg . '" alt="" /></p>',
            $this->parsedown->text('![](' . $svg . ')')
        );
        self::assertSame(
            '<p><a href="' . $svg . '">svg</a></p>',
            $this->parsedown->text('[svg](' . $svg . ')')
        );
    }

    /**
     * A '+' in an image path is a literal plus, as it already is for links.
     */
    public function testPlusInImagePathIsNotDecodedToASpace(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertSame(
            '<p><img src="https://example.com/a+b.png" alt="" /></p>',
            $this->parsedown->text('![](https://example.com/a+b.png)')
        );
        self::assertSame(
            '<p><img src="/item2/item2-2/missing+image.jpg" alt="" /></p>',
            $this->parsedown->text('![](missing+image.jpg)')
        );
    }

    /**
     * A literal `,` separates the arguments of a media action, an encoded `%2C` is part
     * of one argument, and `+` is a space, as in the docs' `sizes` example. The query
     * used to be decoded whole before it was split, so `%2C` split `sizes` in two and
     * the second half was dropped. getgrav/grav#4473.
     */
    public function testEncodedMediaActionArguments(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();

        self::assertStringContainsString(
            ' sizes="(max-width:26em) 100vw, 50vw"',
            $this->parsedown->text('![](sample-image.jpg?derivatives=320,1600,300&sizes=%28max-width%3A26em%29+100vw%2C+50vw)')
        );
        // A `sizes` list written with literal commas, or set in `images.defaults`, is kept whole.
        self::assertStringContainsString(
            ' sizes="(max-width:26em) 100vw, 50vw"',
            $this->parsedown->text('![](sample-image.jpg?derivatives=320,1600,300&sizes=(max-width:26em)+100vw,+50vw)')
        );
        // A literal comma still separates the arguments: the attribute name from its value.
        self::assertStringContainsString(
            ' title="Hello, world"',
            $this->parsedown->text('![](sample-image.jpg?attribute=title,Hello%2C+world)')
        );
        // A bracketed list is still one array argument.
        self::assertMatchesRegularExpression(
            '/srcset="[^"]+360w, [^"]+720w, [^"]+1024w"/',
            $this->parsedown->text('![](sample-image.jpg?derivatives=[360,720])')
        );
        // The query of an image that is not page media is written out as it was given.
        self::assertSame(
            '<p><img src="https://example.com/x.png?sig=a%2Bb%26c&amp;w=1" alt="" /></p>',
            $this->parsedown->text('![](https://example.com/x.png?sig=a%2Bb%26c&w=1)')
        );

        $this->setImagesDefaults(['derivatives' => '320,1600,300', 'sizes' => '(max-width:26em) 100vw, 50vw']);
        self::assertStringContainsString(
            ' sizes="(max-width:26em) 100vw, 50vw"',
            $this->parsedown->text('![](sample-image.jpg)')
        );
    }

    /**
     * A file name with a `%`, `#` or `?` in it can only be written percent-encoded,
     * and the encoded form has to stay part of the name: decoding it before the URL
     * was split read `%23` as a fragment and `%3F` as a query. The URL written out
     * encodes those characters again, so it names the same file. getgrav/grav#4388.
     */
    public function testPercentEncodedReservedCharactersInMediaFileName(): void
    {
        $this->uri->initializeWithURL('http://testing.dev/item2/item2-2')->init();
        $folder = '/tests/fake/nested-site/user/pages/02.item2/02.item2-2/';

        // Page media image `a#b 100%.jpg`, encoded and in angle brackets.
        self::assertSame(
            '<p><img alt="" src="' . $folder . 'a%23b%20100%25.jpg" /></p>',
            $this->parsedown->text('![](a%23b%20100%25.jpg)')
        );
        self::assertSame(
            '<p><img alt="" src="' . $folder . 'a%23b%20100%25.jpg" /></p>',
            $this->parsedown->text('![](<a%23b 100%25.jpg>)')
        );
        // Media actions still apply to it.
        self::assertMatchesRegularExpression(
            '|<p><img alt="" src="/images/./././././[0-9a-f]+-ab-100\.jpg" /></p>|',
            $this->parsedown->text('![](a%23b%20100%25.jpg?resize=10,10)')
        );

        // Links: the encoded characters stay in the path, a real fragment and query still work.
        self::assertSame(
            '<p><a href="/item2/item2-2/Invoice%20%2312%20%3F%20100%25.pdf#page=2">x</a></p>',
            $this->parsedown->text('[x](Invoice%20%2312%20%3F%20100%25.pdf#page=2)')
        );
        self::assertSame(
            '<p><a href="/item2/item2-2/my%20doc.pdf" target="_blank">x</a></p>',
            $this->parsedown->text('[x](<my doc.pdf?target=_blank>)')
        );
        // A literal `%20` in a name is written `%2520` and stays that.
        self::assertSame(
            '<p><a href="/item2/item2-2/100%2520x.pdf">x</a></p>',
            $this->parsedown->text('[x](100%2520x.pdf)')
        );
        // Stream links resolve the decoded name and encode it again.
        self::assertSame(
            '<p><a href="/user/pages/02.item2/02.item2-2/a%23b.pdf">x</a></p>',
            $this->parsedown->text('[x](user://pages/02.item2/02.item2-2/a%23b.pdf)')
        );
    }

    public function testTwigTagAsLinkDestination(): void
    {
        self::assertSame(
            '<p><a href="{{ url }}">a</a> <img src="{% x %}" alt="b" /> <a href="{# c #}">d [e]</a></p>',
            $this->parsedown->text('[a]({{ url }}) ![b]({% x %}) [d [e]]({# c #})')
        );
        self::assertSame(
            '<p><a href="{{ a }}{{ b }}">a</a> <a href="{{' . "\n" . 'c' . "\n" . '}}">b</a></p>',
            $this->parsedown->text('[a]({{ a }}{{ b }}) [b]({{' . "\n" . 'c' . "\n" . '}})')
        );
        self::assertSame(
            '<p><a href="{{ a }}"><img src="{{ a }}" alt="i" /></a></p>',
            $this->parsedown->text('[![i]({{ a }})]({{ a }})')
        );
        self::assertSame(
            '<p><a href="{{ u }}">{{ u }}</a> x</p>',
            $this->parsedown->text('[{{ u }}]({{ u }}) x')
        );
    }

    /**
     * The Twig tag used to be looked for anywhere behind the marker, not only in the link
     * that starts there, and a later `[label]` was taken for that of a `[` never closed.
     */
    public function testLinkStartsAtItsMarker(): void
    {
        self::assertSame(
            '<p>Wow! [x] <a href="/item1">a</a> <a href="{{ u }}">b</a></p>',
            $this->parsedown->text('Wow! [x] [a](/item1) [b]({{ u }})')
        );
        self::assertSame(
            '<p>[b <a href="/item1">a</a> ![ <a href="/item1">a</a></p>',
            $this->parsedown->text('[b [a] ![ [a]' . "\n\n" . '[a]: /item1')
        );
    }

    /**
     * The link lookups run at every `!` and `[` of a text, so they must fail fast
     * instead of searching the whole remainder each time.
     */
    public function testLinkLookupFailsFast(): void
    {
        $tail = '[' . str_repeat(']({{', 500) . ')';

        $started = microtime(true);
        $this->parsedown->text(str_repeat('!', 4000) . $tail);
        $this->parsedown->text(str_repeat('[', 4000) . $tail);
        $this->parsedown->text(str_repeat('[a]({{', 4000) . ')');

        self::assertLessThan(3, microtime(true) - $started);
    }


    /**
     * @param $string
     *
     * @return mixed
     */
    private function stripLeadingWhitespace($string)
    {
        return preg_replace('/^\s*(.*)/', '', (string) $string);
    }

    private function setImagesDefaults($defaults) {
        $defaults = [
            'images' => [
                'defaults' => $defaults
            ],
        ];
        $page = $this->pages->find('/item2/item2-2');
        $excerpts = new Excerpts($page, $defaults);
        $this->parsedown = new Parsedown($excerpts);
    }
}
