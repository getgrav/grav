<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Common\Markdown\Parsedown;
use Grav\Common\Page\Markdown\Excerpts;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;

/**
 * Class GfmFeaturesTest
 *
 * Covers the GitHub Flavored Markdown built-ins (default on): highlight/sub/
 * superscript marks, task lists, and the tagfilter denylist.
 */
class GfmFeaturesTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav $grav */
    protected $grav;

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();
        $this->grav['config']->set('system.languages.supported', []);

        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $locator->addPath('page', '', 'tests/fake/nested-site/user/pages', false);
        $this->grav['pages']->init();
    }

    protected function parser(array $gfm = []): Parsedown
    {
        $markdown = ['extra' => false];
        if ($gfm !== []) {
            $markdown['gfm'] = $gfm;
        }
        $page = $this->grav['pages']->find('/item2/item2-2');

        return new Parsedown(new Excerpts($page, ['markdown' => $markdown, 'images' => []]));
    }

    public function testHighlight(): void
    {
        self::assertSame('<p>a <mark>b c</mark> d</p>', $this->parser()->text('a ==b c== d'));
    }

    public function testSubscript(): void
    {
        self::assertSame('<p>H<sub>2</sub>O</p>', $this->parser()->text('H~2~O'));
    }

    public function testSuperscript(): void
    {
        self::assertSame('<p>X<sup>2</sup></p>', $this->parser()->text('X^2^'));
    }

    /**
     * Strikethrough (double tilde) must still win over subscript (single tilde).
     */
    public function testStrikethroughStillWorks(): void
    {
        self::assertSame('<p><del>struck</del></p>', $this->parser()->text('~~struck~~'));
    }

    public function testTaskListUnchecked(): void
    {
        $html = $this->parser()->text("- [ ] todo");
        self::assertStringContainsString('<li class="task-list-item"><input type="checkbox" disabled="" /> todo</li>', $html);
    }

    public function testTaskListChecked(): void
    {
        $html = $this->parser()->text("- [x] done");
        self::assertStringContainsString('<input type="checkbox" disabled="" checked="" /> done', $html);
    }

    public function testTagfilterEscapesScript(): void
    {
        $html = $this->parser()->text('ok <script>alert(1)</script> end');
        self::assertStringContainsString('&lt;script>', $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    /**
     * Marks can be disabled via config; the markers then render literally.
     */
    public function testMarksCanBeDisabled(): void
    {
        self::assertSame('<p>a ==b== d</p>', $this->parser(['marks' => false])->text('a ==b== d'));
    }

    /**
     * Task lists can be disabled via config.
     */
    public function testTaskListsCanBeDisabled(): void
    {
        $html = $this->parser(['task_lists' => false])->text('- [ ] todo');
        self::assertStringContainsString('<li>[ ] todo</li>', $html);
    }

    public function testWwwAutolink(): void
    {
        self::assertSame(
            '<p>see <a href="http://www.example.com">www.example.com</a> now</p>',
            $this->parser()->text('see www.example.com now')
        );
    }

    public function testEmailAutolink(): void
    {
        self::assertSame(
            '<p>mail <a href="mailto:foo@example.com">foo@example.com</a> please</p>',
            $this->parser()->text('mail foo@example.com please')
        );
    }

    /**
     * Trailing sentence punctuation stays outside the link (GFM behavior).
     */
    public function testAutolinkTrimsTrailingPunctuation(): void
    {
        self::assertSame(
            '<p>visit www.example.com.</p>',
            str_replace(
                '<a href="http://www.example.com">www.example.com</a>',
                'www.example.com',
                $this->parser()->text('visit www.example.com.')
            )
        );
        // and the link itself excludes the trailing dot
        self::assertStringContainsString('<a href="http://www.example.com">www.example.com</a>.', $this->parser()->text('visit www.example.com.'));
    }

    /**
     * Only unbalanced closing parens at the very end leave the link (GFM behavior).
     *
     * @dataProvider providerAutolinkTrailing
     */
    public function testAutolinkTrimsUnbalancedParens(string $linked, string $trailing): void
    {
        self::assertSame(
            '<p><a href="http://' . $linked . '">' . $linked . '</a>' . $trailing . '</p>',
            $this->parser()->text($linked . $trailing)
        );
    }

    public static function providerAutolinkTrailing(): array
    {
        return [
            'nothing to trim' => ['www.example.com/a', ''],
            'punctuation run' => ['www.example.com/a', '?.,'],
            'balanced parens stay' => ['www.example.com/a-(b)', ''],
            'only the surplus goes' => ['www.example.com/a-(b)', '))'],
            'parens, then punctuation' => ['www.example.com/a', ').'],
            'punctuation before the parens stays' => ['www.example.com/a.', ')'],
            'surplus not at the end stays' => ['www.example.com/a)b', ')'],
        ];
    }

    /**
     * Trimming a long trailing run must stay linear.
     */
    public function testAutolinkTrimsLongTrailingRunInLinearTime(): void
    {
        $link = '<a href="http://www.example.com/a">www.example.com/a</a>';
        $start = microtime(true);

        foreach ([')', '.'] as $char) {
            $run = str_repeat($char, 200000);
            self::assertSame('<p>' . $link . $run . '</p>', $this->parser()->text('www.example.com/a' . $run));
        }

        self::assertLessThan(2.0, microtime(true) - $start);
    }

    /**
     * Autolinking must not touch URLs already inside an explicit markdown link.
     */
    public function testExplicitLinkNotDoubleLinked(): void
    {
        self::assertSame(
            '<p><a href="http://www.example.com">site</a></p>',
            $this->parser()->text('[site](http://www.example.com)')
        );
    }

    /**
     * A marker inside of a URL or an address (`_`, `=`, `&`, `:`, `~`, ...) doesn't cut the link.
     *
     * @dataProvider providerAutolinkWithMarkers
     */
    public function testAutolinkKeepsMarkers(string $markdown, string $html): void
    {
        self::assertSame('<p>' . $html . '</p>', $this->parser()->text($markdown));
    }

    public static function providerAutolinkWithMarkers(): array
    {
        return [
            'address with an underscore' => [
                'Mail first_last@example.com today',
                'Mail <a href="mailto:first_last@example.com">first_last@example.com</a> today',
            ],
            'address with an escaped underscore' => [
                'first\_last@example.com',
                '<a href="mailto:first_last@example.com">first_last@example.com</a>',
            ],
            'address in strong text' => [
                '**first_last@example.com**',
                '<strong><a href="mailto:first_last@example.com">first_last@example.com</a></strong>',
            ],
            'address between underscores' => [
                '_first_last@example.com_',
                '_<a href="mailto:first_last@example.com">first_last@example.com</a>_',
            ],
            'address at the end of a sentence' => [
                'a.b-c_d@a.b.',
                '<a href="mailto:a.b-c_d@a.b">a.b-c_d@a.b</a>.',
            ],
            'no address with a hyphen at the end' => ['a.b-c_d@a.b-', 'a.b-c_d@a.b-'],
            'two addresses in one word' => [
                'a_b@example.com,c_d@example.com',
                '<a href="mailto:a_b@example.com">a_b@example.com</a>,<a href="mailto:c_d@example.com">c_d@example.com</a>',
            ],
            'punctuation and a paren after a URL' => [
                '(see www.example.com/a_b!)',
                '(see <a href="http://www.example.com/a_b">www.example.com/a_b</a>!)',
            ],
            'underscores in a path' => [
                '(see www.example.com/a_b_c.html)',
                '(see <a href="http://www.example.com/a_b_c.html">www.example.com/a_b_c.html</a>)',
            ],
            'port and home directory' => [
                'www.example.com:8080/~joe/',
                '<a href="http://www.example.com:8080/~joe/">www.example.com:8080/~joe/</a>',
            ],
            'query string' => [
                'www.example.com/?a=1&b=2&amp;c=3.',
                '<a href="http://www.example.com/?a=1&amp;b=2&amp;c=3">www.example.com/?a=1&amp;b=2&amp;c=3</a>.',
            ],
            'entity after a URL' => [
                'www.example.com/&nbsp;| www.example.com/a_b&hellip;',
                '<a href="http://www.example.com/">www.example.com/</a>&nbsp;| <a href="http://www.example.com/a_b">www.example.com/a_b</a>&hellip;',
            ],
            'quoted URL' => [
                '"www.example.com/a_b"',
                '&quot;<a href="http://www.example.com/a_b">www.example.com/a_b</a>&quot;',
            ],
            'emphasis next to a URL' => [
                'www.example.com/a_b *c* ==d==',
                '<a href="http://www.example.com/a_b">www.example.com/a_b</a> <em>c</em> <mark>d</mark>',
            ],
            'escaped underscores in a path' => [
                'www.example.com/\_\_init\_\_.py',
                '<a href="http://www.example.com/__init__.py">www.example.com/__init__.py</a>',
            ],
            'escaped asterisks around a URL' => [
                '\*www.example.com/a\*',
                '*<a href="http://www.example.com/a">www.example.com/a</a>*',
            ],
            'escaped brackets around a URL' => [
                '\[www.example.com/a\]',
                '[<a href="http://www.example.com/a">www.example.com/a</a>]',
            ],
            'escaped parens around a URL' => [
                '\(www.example.com/a_b\)',
                '(<a href="http://www.example.com/a_b">www.example.com/a_b</a>)',
            ],
            'escaped full stop after a URL' => [
                'www.example.com/a\. Next',
                '<a href="http://www.example.com/a">www.example.com/a</a>. Next',
            ],
            'emphasis after a slash' => [
                'Mail/_info@example.com_',
                'Mail/<em><a href="mailto:info@example.com">info@example.com</a></em>',
            ],
            'path with an address' => ['path/first_last@example.com', 'path/first_last@example.com'],
            'handle with an underscore in front' => ['@_first_last@example.social', '@_first_last@example.social'],
            'handle' => ['@first_last@example.social', '@first_last@example.social'],
            'code' => ['`first_last@example.com`', '<code>first_last@example.com</code>'],
        ];
    }

    /**
     * The text of a raw HTML link is not linked again, just like the one of a Markdown link.
     *
     * @dataProvider providerRawLink
     */
    public function testRawLinkNotDoubleLinked(string $markdown, ?string $html = null): void
    {
        self::assertSame('<p>' . ($html ?? $markdown) . '</p>', $this->parser()->text($markdown));
    }

    public static function providerRawLink(): array
    {
        $mail = '<a href="mailto:info@example.com">info@example.com</a>';

        return [
            'address' => ['Mail <a class="button" href="mailto:info@example.com">info@example.com</a>'],
            'URL' => ['<a href="https://www.example.com/shop" target="_blank">www.example.com</a>'],
            'Markdown in the text' => [
                '<a href="/contact">**info@example.com** or a_b@example.com</a>',
                '<a href="/contact"><strong>info@example.com</strong> or a_b@example.com</a>',
            ],
            'address after the link' => ['<a href="/contact">Contact</a> info@example.com', '<a href="/contact">Contact</a> ' . $mail],
            'anchor without a target' => ['<a name="top"></a>info@example.com', '<a name="top"></a>' . $mail],
        ];
    }

    /**
     * Autolinks can be disabled via config.
     */
    public function testAutolinksCanBeDisabled(): void
    {
        self::assertSame('<p>see www.example.com now</p>', $this->parser(['autolinks' => false])->text('see www.example.com now'));
    }
}
