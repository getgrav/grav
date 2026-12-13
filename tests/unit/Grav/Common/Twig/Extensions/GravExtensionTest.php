<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Common\Twig\Extension\GravExtension;
use Twig\Error\RuntimeError;

/**
 * Class GravExtensionTest
 */
class GravExtensionTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav $grav */
    protected $grav;

    /** @var  GravExtension $twig_ext */
    protected $twig_ext;

    protected function setUp(): void
    {
        parent::setUp();
        $this->grav = Fixtures::get('grav');
        $this->twig_ext = new GravExtension();
    }

    public function testInflectorFilter(): void
    {
        self::assertSame('people', $this->twig_ext->inflectorFilter('plural', 'person'));
        self::assertSame('shoe', $this->twig_ext->inflectorFilter('singular', 'shoes'));
        self::assertSame('Welcome Page', $this->twig_ext->inflectorFilter('title', 'welcome page'));
        self::assertSame('SendEmail', $this->twig_ext->inflectorFilter('camel', 'send_email'));
        self::assertSame('camel_cased', $this->twig_ext->inflectorFilter('underscor', 'CamelCased'));
        self::assertSame('something-text', $this->twig_ext->inflectorFilter('hyphen', 'Something Text'));
        self::assertSame('Something text to read', $this->twig_ext->inflectorFilter('human', 'something_text_to_read'));
        self::assertSame(5, $this->twig_ext->inflectorFilter('month', '175'));
        self::assertSame('10th', $this->twig_ext->inflectorFilter('ordinal', '10'));
    }

    public function testMd5Filter(): void
    {
        self::assertSame(md5('grav'), $this->twig_ext->md5Filter('grav'));
        self::assertSame(md5('devs@getgrav.org'), $this->twig_ext->md5Filter('devs@getgrav.org'));
    }

    public function testKsortFilter(): void
    {
        $object = ["name"=>"Bob", "age"=>8, "colour"=>"red"];
        self::assertSame(["age"=>8, "colour"=>"red", "name"=>"Bob"], $this->twig_ext->ksortFilter($object));
    }

    public function testContainsFilter(): void
    {
        self::assertTrue($this->twig_ext->containsFilter('grav', 'grav'));
        self::assertTrue($this->twig_ext->containsFilter('So, I found this new cms, called grav, and it\'s pretty awesome guys', 'grav'));
    }

    public function testWordCountFilter(): void
    {
        self::assertSame(3, $this->twig_ext->wordCountFilter('Hello <em>big</em> world'));
        self::assertSame(3, $this->twig_ext->wordCountFilter('Привет, большой мир!'));
        self::assertSame(3, $this->twig_ext->wordCountFilter('Γειά σου Κόσμε'));
        self::assertSame(2, $this->twig_ext->wordCountFilter('مرحبا بالعالم'));
        self::assertSame(2, $this->twig_ext->wordCountFilter('one&nbsp;two'));
        self::assertSame(2, $this->twig_ext->wordCountFilter('2026 — été'));
        self::assertSame(0, $this->twig_ext->wordCountFilter('— … !'));
        self::assertSame(0, $this->twig_ext->wordCountFilter(''));
        self::assertSame(3, $this->twig_ext->wordCountFilter("caf\xE9 au lait"));
    }

    public function testNicetimeFilter(): void
    {
        $now = time();
        $threeMinutes = time() - (60*3);
        $threeHours   = time() - (60*60*3);
        $threeDays    = time() - (60*60*24*3);
        $threeMonths  = time() - (60*60*24*30*3);
        $threeYears   = time() - (60*60*24*365*3);
        $measures = ['minutes','hours','days','months','years'];

        self::assertSame('No date provided', $this->twig_ext->nicetimeFunc(null));

        for ($i=0; $i<count($measures); $i++) {
            $time = 'three' . ucfirst($measures[$i]);
            self::assertSame('3 ' . $measures[$i] . ' ago', $this->twig_ext->nicetimeFunc(${$time}));
        }
    }

    public function testRandomizeFilter(): void
    {
        $array = [1,2,3,4,5];
        self::assertContains(2, $this->twig_ext->randomizeFilter($array));
        self::assertSame($array, $this->twig_ext->randomizeFilter($array, 5));
        self::assertSame($array[0], $this->twig_ext->randomizeFilter($array, 1)[0]);
        self::assertSame($array[3], $this->twig_ext->randomizeFilter($array, 4)[3]);
        self::assertSame($array[1], $this->twig_ext->randomizeFilter($array, 4)[1]);
    }

    public function testModulusFilter(): void
    {
        self::assertSame(3, $this->twig_ext->modulusFilter(3, 4));
        self::assertSame(1, $this->twig_ext->modulusFilter(11, 2));
        self::assertSame(0, $this->twig_ext->modulusFilter(10, 2));
        self::assertSame(2, $this->twig_ext->modulusFilter(10, 4));
    }

    public function testAbsoluteUrlFilter(): void
    {
        $base = Grav::instance()['uri']->base();

        self::assertSame(
            '<a href="' . $base . '/blog/post">post</a> <img src=\'' . $base . '/user/a.png\'>',
            $this->twig_ext->absoluteUrlFilter('<a href="/blog/post">post</a> <img src=\'/user/a.png\'>')
        );

        $urls = ['https://getgrav.org', 'ftp://example.com/a', 'mailto:devs@getgrav.org', 'tel:+123', '#top', '//cdn.example.com/a.js', 'data:image/gif;base64,R0lGOD'];
        foreach ($urls as $url) {
            $html = '<a href="' . $url . '">link</a>';
            self::assertSame($html, $this->twig_ext->absoluteUrlFilter($html));
        }
    }

    public function testMarkdownFilter(): void
    {
    }

    public function testStartsWithFilter(): void
    {
    }

    public function testEndsWithFilter(): void
    {
    }

    public function testDefinedDefaultFilter(): void
    {
    }

    public function testRtrimFilter(): void
    {
    }

    public function testLtrimFilter(): void
    {
    }

    public function testRepeatFunc(): void
    {
    }

    public function testRegexReplace(): void
    {
    }

    public function testUrlFunc(): void
    {
    }

    public function testEvaluateFunc(): void
    {
    }

    public function testDump(): void
    {
    }

    public function testGistFunc(): void
    {
    }

    public function testRandomStringFunc(): void
    {
    }

    public function testPadFilter(): void
    {
    }

    public function testArrayFunc(): void
    {
        self::assertSame(
            'this is my text',
            $this->twig_ext->regexReplace('<p>this is my text</p>', '(<\/?p>)', '')
        );
        self::assertSame(
            '<i>this is my text</i>',
            $this->twig_ext->regexReplace('<p>this is my text</p>', ['(<p>)','(<\/p>)'], ['<i>','</i>'])
        );
    }

    public function testArrayKeyValue(): void
    {
        self::assertSame(
            ['meat' => 'steak'],
            $this->twig_ext->arrayKeyValueFunc('meat', 'steak')
        );
        self::assertSame(
            ['fruit' => 'apple', 'meat' => 'steak'],
            $this->twig_ext->arrayKeyValueFunc('meat', 'steak', ['fruit' => 'apple'])
        );

        $object = new \ArrayObject(['fruit' => 'apple']);
        self::assertSame(
            ['meat' => 'steak'],
            $this->twig_ext->arrayKeyValueFunc('meat', 'steak', $object)
        );
        self::assertSame(['fruit' => 'apple'], $object->getArrayCopy());
    }

    public function stringFunc(): void
    {
    }

    public function testRangeFunc(): void
    {
        $hundred = [];
        for ($i = 0; $i <= 100; $i++) {
            $hundred[] = $i;
        }


        self::assertSame([0], $this->twig_ext->rangeFunc(0, 0));
        self::assertSame([0, 1, 2], $this->twig_ext->rangeFunc(0, 2));

        self::assertSame([0, 5, 10, 15], $this->twig_ext->rangeFunc(0, 16, 5));

        // default (min 0, max 100, step 1)
        self::assertSame($hundred, $this->twig_ext->rangeFunc());

        // 95 items, starting from 5, (min 5, max 100, step 1)
        self::assertSame(array_slice($hundred, 5), $this->twig_ext->rangeFunc(5));

        // reversed range
        self::assertSame(array_reverse($hundred), $this->twig_ext->rangeFunc(100, 0));
        self::assertSame([4, 2, 0], $this->twig_ext->rangeFunc(4, 0, 2));
    }

    public function testArrayGroupByFilterByArrayKey(): void
    {
        $items = [
            ['type' => 'fruit', 'name' => 'apple'],
            ['type' => 'veg', 'name' => 'carrot'],
            ['type' => 'fruit', 'name' => 'banana'],
        ];

        $result = $this->twig_ext->arrayGroupByFilter(false, $items, 'type');

        self::assertCount(2, $result);
        self::assertCount(2, $result['fruit']);
        self::assertCount(1, $result['veg']);
        self::assertSame('apple', $result['fruit'][0]['name']);
        self::assertSame('banana', $result['fruit'][1]['name']);
        self::assertSame('carrot', $result['veg'][0]['name']);
    }

    public function testArrayGroupByFilterByObjectProperty(): void
    {
        $apple = new \stdClass();
        $apple->type = 'fruit';
        $apple->name = 'apple';

        $carrot = new \stdClass();
        $carrot->type = 'veg';
        $carrot->name = 'carrot';

        $result = $this->twig_ext->arrayGroupByFilter(false, [$apple, $carrot], 'type');

        self::assertCount(1, $result['fruit']);
        self::assertSame('apple', $result['fruit'][0]->name);
        self::assertCount(1, $result['veg']);
        self::assertSame('carrot', $result['veg'][0]->name);
    }

    public function testArrayGroupByFilterByClosure(): void
    {
        $items = [1, 2, 3, 4, 5];

        $result = $this->twig_ext->arrayGroupByFilter(false, $items, fn($v) => $v % 2 === 0 ? 'even' : 'odd');

        self::assertSame([1, 3, 5], $result['odd']);
        self::assertSame([2, 4], $result['even']);
    }

    public function testArrayGroupByFilterByCallable(): void
    {
        $items = [1, 2, 3, 4, 5];

        // A non-string, non-Closure callable (array callable) exercises the
        // call_user_func branch and locks in its ($item, $key) signature.
        $grouper = new class {
            public function bucket($value): string
            {
                return $value > 2 ? 'big' : 'small';
            }
        };

        $result = $this->twig_ext->arrayGroupByFilter(false, $items, [$grouper, 'bucket']);

        self::assertSame([1, 2], $result['small']);
        self::assertSame([3, 4, 5], $result['big']);
    }

    public function testArrayGroupByFilterAcceptsClosureInSandbox(): void
    {
        $items = [1, 2, 3, 4];

        $result = $this->twig_ext->arrayGroupByFilter(true, $items, fn($v) => $v % 2 === 0 ? 'even' : 'odd');

        self::assertSame([1, 3], $result['odd']);
        self::assertSame([2, 4], $result['even']);
    }

    public function testArrayGroupByFilterRejectsNonClosureInSandbox(): void
    {
        $this->expectException(RuntimeError::class);

        $this->twig_ext->arrayGroupByFilter(true, [1, 2, 3], 'strval');
    }

    // GHSA-xx48-97m4-h7qm: find/sort must reject a dangerous string callable
    // even outside the sandbox (Twig core only checks it when sandboxed), since
    // editor-authorable strings can be rendered unsandboxed (Email plugin params).

    public function testFindFuncRejectsDangerousStringCallable(): void
    {
        $this->expectException(RuntimeError::class);

        $env = new \Twig\Environment(new \Twig\Loader\ArrayLoader());
        $this->twig_ext->findFunc($env, false, ['id;whoami'], 'system');
    }

    public function testFindFuncAllowsClosure(): void
    {
        $env = new \Twig\Environment(new \Twig\Loader\ArrayLoader());

        self::assertSame(3, $this->twig_ext->findFunc($env, false, [1, 2, 3, 4], static fn($v) => $v > 2));
    }

    public function testSortFuncRejectsDangerousStringCallable(): void
    {
        $this->expectException(RuntimeError::class);

        $env = new \Twig\Environment(new \Twig\Loader\ArrayLoader());
        $this->twig_ext->sortFunc($env, false, [3, 1, 2], 'system');
    }

    public function testSortFuncPlainSortStillWorks(): void
    {
        $env = new \Twig\Environment(new \Twig\Loader\ArrayLoader());

        self::assertSame([1, 2, 3], array_values($this->twig_ext->sortFunc($env, false, [3, 1, 2])));
    }

    public function testVardumpPrintsEscapedTextWhateverTheAcceptHeader(): void
    {
        $previous = $_SERVER['HTTP_ACCEPT'] ?? null;
        try {
            foreach (['text/html', 'application/json'] as $accept) {
                $_SERVER['HTTP_ACCEPT'] = $accept;
                ob_start();
                $this->twig_ext->vardumpFunc(['x' => '<img src=x onerror=alert(1)>']);
                $out = (string) ob_get_clean();

                self::assertStringStartsWith('<pre class="vardump">', $out);
                self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $out);
                self::assertStringNotContainsString('<img', $out);
                self::assertStringNotContainsString('<script', $out);
            }
        } finally {
            if ($previous === null) {
                unset($_SERVER['HTTP_ACCEPT']);
            } else {
                $_SERVER['HTTP_ACCEPT'] = $previous;
            }
        }
    }
}
