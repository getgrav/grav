<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Security;
use Grav\Common\Twig\Sandbox\PageWriteGuard;
use Grav\Common\Twig\Twig;
use PHPUnit\Framework\TestCase;

/**
 * Content reaches other pages through `page.find()`, `page.parent`, collections
 * and the like. It may read the body and header of a page anyone could open at
 * its own URL, but not of one that is unpublished or has access rules: the
 * rendered content is shown, and cached, for every visitor.
 */
class PageReadGuardTest extends TestCase
{
    /** @var Grav */
    private $grav;

    protected function setUp(): void
    {
        parent::setUp();

        $reflection = new ReflectionClass(Security::class);
        foreach (['twigSandboxPolicy', 'twigSandboxPolicyKey'] as $prop) {
            if ($reflection->hasProperty($prop)) {
                $reflection->getProperty($prop)->setValue(null, null);
            }
        }

        $this->grav = Fixtures::get('grav')();
        $this->grav['config']->set('system.home.alias', '/home');
        $this->grav['config']->set('plugins.login.parent_acl', false);
        $this->grav['locator']->addPath('page', '', 'tests/fake/simple-site/user/pages', false);
        $this->grav['locator']->addPath('theme', '', 'tests/fake/twig-first-site/user/themes/testing', false);
        $this->grav['pages']->init();
    }

    public static function readProvider(): array
    {
        return [
            'header property'  => ["{{ page.find('/blog').header.note }}"],
            'header method'    => ["{{ page.find('/blog').header().note }}"],
            'value'            => ["{{ page.find('/blog').value('header.note') }}"],
            'content'          => ["{{ page.find('/blog').content }}"],
            'summary'          => ["{{ page.find('/blog').summary }}"],
            'attribute()'      => ["{{ attribute(page.find('/blog'), 'header').note }}"],
            'children'         => ["{% for p in page.parent.children %}{{ p.header.note }}{% endfor %}"],
            'collection'       => ["{% for p in page.collection({items: {'@root.children': true}, filter: {published: false}}) %}{{ p.header.note }}{% endfor %}"],
            'theme_var'        => ["{{ theme_var('note', null, page.find('/blog')) }}"],
            'header_var'       => ["{{ header_var('note', [page.find('/blog')]) }}"],
            'theme_var on a page set as page'  => ["{% set page = page.find('/blog') %}{{ theme_var('note') }}"],
            'header_var on a page set as page' => ["{% set page = page.find('/blog') %}{{ header_var('note') }}"],
        ];
    }

    /**
     * @dataProvider readProvider
     */
    public function testPublicPageIsReadable(string $content): void
    {
        $this->blog()->header()->note = 'Marker';

        $output = $this->process($this->page('/about'), $content);

        if (str_contains($content, 'content') || str_contains($content, 'summary')) {
            self::assertStringContainsString('Lorem ipsum', $output);
        } elseif (!str_contains($content, 'filter: {published: false}')) {
            self::assertStringContainsString('Marker', $output);
        }
    }

    /**
     * @dataProvider readProvider
     */
    public function testUnpublishedPageIsNotRead(string $content): void
    {
        $blog = $this->blog();
        $blog->header()->note = 'Marker';
        $blog->published(false);

        $this->assertNotRead($this->process($this->page('/about'), $content));
    }

    /**
     * @dataProvider readProvider
     */
    public function testPageWithAccessRulesIsNotRead(string $content): void
    {
        $blog = $this->blog();
        $blog->header()->note = 'Marker';
        $blog->header()->access = ['admin.super' => true];

        $this->assertNotRead($this->process($this->page('/about'), $content));
    }

    public function testParentAccessRulesFollowTheLoginSetting(): void
    {
        $blog = $this->blog();
        $blog->header()->access = ['site.login' => true];
        $post = $this->page('/blog/post-one');
        $post->header()->note = 'Marker';
        $content = "{{ page.find('/blog/post-one').header.note }}";

        self::assertSame('Marker', $this->process($this->page('/about'), $content));

        $this->grav['config']->set('plugins.login.parent_acl', true);
        $this->assertNotRead($this->process($this->page('/about'), $content));
    }

    public static function serializeProvider(): array
    {
        return [
            'yaml_encode'         => ["{{ page.find('/blog')|yaml_encode }}"],
            'yaml_encode listing' => ["{% for p in page.parent.children %}{{ p|yaml_encode }}{% endfor %}"],
            'yaml_encode parent'  => ["{{ page.find('/blog/post-one').parent|yaml_encode }}"],
        ];
    }

    /**
     * @dataProvider serializeProvider
     */
    public function testSerializedPagesFollowTheSameRule(string $content): void
    {
        $blog = $this->blog();
        $blog->header()->note = 'Marker';

        self::assertStringContainsString('Marker', $this->process($this->page('/about'), $content));

        $blog->published(false);
        $output = $this->process($this->page('/about'), $content);
        self::assertStringNotContainsString('Marker', $output);
        self::assertStringNotContainsString('Lorem ipsum', $output);

        $blog->published(true);
        $blog->header()->access = ['site.login' => true];
        $output = $this->process($this->page('/about'), $content);
        self::assertStringNotContainsString('Marker', $output);
        self::assertStringNotContainsString('Lorem ipsum', $output);
    }

    public function testThePageBeingRenderedSerializesItself(): void
    {
        $blog = $this->blog();
        $blog->header()->note = 'Marker';
        $blog->published(false);

        self::assertStringContainsString('Marker', $this->process($blog, '{{ page|yaml_encode }}'));
    }

    public function testHeaderVarsAreNotInheritedFromAParentContentMayNotRead(): void
    {
        $blog = $this->blog();
        $blog->header()->note = 'Marker';
        $content = "{{ theme_var('note', null, page.find('/blog/post-one')) }}|{% set page = page.find('/blog/post-one') %}{{ header_var('note') }}";

        self::assertSame('Marker|Marker', $this->process($this->page('/about'), $content));

        $blog->header()->access = ['site.login' => true];
        $this->assertNotRead($this->process($this->page('/about'), $content));
    }

    public function testBodyClassFollowsTheSameRule(): void
    {
        $blog = $this->blog();
        $blog->header()->body_classes = 'Marker';
        $content = "{% set page = page.find('/blog') %}{{ body_class('x') }}";

        self::assertSame('Marker', $this->process($this->page('/about'), $content));

        $blog->published(false);
        $this->assertNotRead($this->process($this->page('/about'), $content));
    }

    public function testAModuleIsReadWhereItsPageIs(): void
    {
        $this->grav['locator']->resetScheme('page');
        $this->grav['locator']->addPath('page', '', 'tests/fake/modular-cache-site/user/pages', false);
        $this->grav['pages']->reset();
        $this->grav['pages']->init();
        $folder = $this->grav['locator']->findResource('page://01.landing');
        $landing = $this->grav['pages']->get($folder);
        $intro = $this->grav['pages']->get($folder . '/_01.intro');
        $intro->header()->note = 'Marker';
        $plain = $this->grav['pages']->get(dirname($folder) . '/02.plain');
        $content = "{% for m in page.find('" . $landing->route() . "').children %}{{ m.header.note }}{% endfor %}";

        self::assertSame('Marker', $this->process($plain, $content));

        $landing->header()->access = ['site.login' => true];
        self::assertSame('', $this->process($plain, $content));
        // The page, and a module in it, still reads its modules.
        $signup = $this->grav['pages']->get($folder . '/_03.signup');
        self::assertTrue(PageWriteGuard::rendering($landing, static fn() => PageWriteGuard::mayRead($intro)));
        self::assertTrue(PageWriteGuard::rendering($signup, static fn() => PageWriteGuard::mayRead($intro)));
        self::assertFalse(PageWriteGuard::rendering($plain, static fn() => PageWriteGuard::mayRead($intro)));

        // The same when pages follow the access rules of their parents.
        $this->grav['config']->set('plugins.login.parent_acl', true);
        try {
            self::assertTrue(PageWriteGuard::rendering($landing, static fn() => PageWriteGuard::mayRead($intro)));
            self::assertFalse(PageWriteGuard::rendering($plain, static fn() => PageWriteGuard::mayRead($intro)));
        } finally {
            $this->grav['config']->set('plugins.login.parent_acl', false);
        }
    }

    public function testListingSkipsOnlyTheRestrictedPage(): void
    {
        $blog = $this->blog();
        $blog->header()->access = ['site.login' => true];
        $blog->header()->note = 'Hidden';
        $this->page('/about')->header()->note = 'Shown';

        $output = $this->process(
            $this->page('/about'),
            "{% for p in page.parent.children %}[{{ p.title }}:{{ p.header.note }}]{% endfor %}"
        );

        self::assertStringContainsString('[Blog:]', $output);
        self::assertStringContainsString(':Shown]', $output);
        self::assertStringNotContainsString('Hidden', $output);
    }

    public function testDefinedAndDefaultTestsStillCompile(): void
    {
        $blog = $this->blog();
        $blog->header()->note = 'Marker';
        $content = "{{ page.find('/blog').header.note ?? 'none' }}|{{ page.find('/blog').header.note is defined ? 'yes' : 'no' }}|{{ page.find('/blog').header.note|default('none') }}";

        self::assertSame('Marker|yes|Marker', $this->process($this->page('/about'), $content));

        $blog->published(false);
        self::assertSame('none|no|none', $this->process($this->page('/about'), $content));
    }

    public function testWhereAPageIsStaysReadable(): void
    {
        $blog = $this->blog();
        $blog->published(false);
        $blog->header()->access = ['admin.super' => true];

        self::assertSame(
            'Blog|' . $blog->url() . '|unpublished',
            $this->process($this->page('/about'), "{{ page.find('/blog').title }}|{{ page.find('/blog').url }}|{{ page.find('/blog').published ? 'published' : 'unpublished' }}")
        );
    }

    public function testThePageBeingRenderedReadsItself(): void
    {
        $blog = $this->blog();
        $blog->header()->note = 'Marker';
        $blog->header()->access = ['admin.super' => true];
        $blog->published(false);

        self::assertSame('Marker|Marker', $this->process($blog, "{{ page.header.note }}|{{ page.value('header.note') }}"));
    }

    public function testTrustedTemplatesAreUntouched(): void
    {
        $twig = $this->twig();
        $blog = $this->blog();
        $blog->header()->note = 'Marker';
        $blog->published(false);

        $twig->twig()->setLoader(new \Twig\Loader\ChainLoader([
            new \Twig\Loader\ArrayLoader(['partials/note.html.twig' => '{{ other.header.note }}']),
            $twig->twig()->getLoader(),
        ]));

        self::assertSame('Marker', PageWriteGuard::rendering($this->page('/about'), fn () => $twig->twig()->render('partials/note.html.twig', ['other' => $blog])));
    }

    // =========================================================================

    private function assertNotRead(string $output): void
    {
        self::assertStringNotContainsString('Marker', $output);
        self::assertStringNotContainsString('Lorem ipsum', $output);
        // The read is skipped, not refused: the content still renders.
        self::assertStringNotContainsString('{{', $output);
        self::assertStringNotContainsString('{%', $output);
    }

    private function blog(): PageInterface
    {
        return $this->page('/blog');
    }

    private function twig(): Twig
    {
        /** @var Twig $twig */
        $twig = $this->grav['twig'];
        $twig->init();

        return $twig;
    }

    private function page(string $route): PageInterface
    {
        $page = $this->grav['pages']->find($route);
        self::assertInstanceOf(PageInterface::class, $page, $route);

        return $page;
    }

    private function process(PageInterface $page, string $content): string
    {
        $twig = $this->twig();
        $page->process(['twig' => true, 'markdown' => false]);

        return trim((string) $twig->processPage($page, $content));
    }
}
