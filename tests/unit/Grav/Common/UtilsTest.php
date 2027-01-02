<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Common\Uri;
use Grav\Common\Utils;
use RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator;

/**
 * Class UtilsTest
 */
class UtilsTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav $grav */
    protected $grav;

    /** @var Uri $uri */
    protected $uri;

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();
        $this->uri = $this->grav['uri'];
    }

    protected function tearDown(): void
    {
    }

    public function testStartsWith(): void
    {
        self::assertTrue(Utils::startsWith('english', 'en'));
        self::assertTrue(Utils::startsWith('English', 'En'));
        self::assertTrue(Utils::startsWith('ENGLISH', 'EN'));
        self::assertTrue(Utils::startsWith(
            'ENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISH',
            'EN'
        ));

        self::assertFalse(Utils::startsWith('english', 'En'));
        self::assertFalse(Utils::startsWith('English', 'EN'));
        self::assertFalse(Utils::startsWith('ENGLISH', 'en'));
        self::assertFalse(Utils::startsWith(
            'ENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISH',
            'e'
        ));

        self::assertTrue(Utils::startsWith('english', 'En', false));
        self::assertTrue(Utils::startsWith('English', 'EN', false));
        self::assertTrue(Utils::startsWith('ENGLISH', 'en', false));
        self::assertTrue(Utils::startsWith(
            'ENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISH',
            'e',
            false
        ));
    }

    public function testEndsWith(): void
    {
        self::assertTrue(Utils::endsWith('english', 'sh'));
        self::assertTrue(Utils::endsWith('EngliSh', 'Sh'));
        self::assertTrue(Utils::endsWith('ENGLISH', 'SH'));
        self::assertTrue(Utils::endsWith(
            'ENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISH',
            'ENGLISH'
        ));

        self::assertFalse(Utils::endsWith('english', 'de'));
        self::assertFalse(Utils::endsWith('EngliSh', 'sh'));
        self::assertFalse(Utils::endsWith('ENGLISH', 'Sh'));
        self::assertFalse(Utils::endsWith(
            'ENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISH',
            'DEUSTCH'
        ));

        self::assertTrue(Utils::endsWith('english', 'SH', false));
        self::assertTrue(Utils::endsWith('EngliSh', 'sH', false));
        self::assertTrue(Utils::endsWith('ENGLISH', 'sh', false));
        self::assertTrue(Utils::endsWith(
            'ENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISH',
            'english',
            false
        ));
    }

    public function testContains(): void
    {
        self::assertTrue(Utils::contains('english', 'nglis'));
        self::assertTrue(Utils::contains('EngliSh', 'gliSh'));
        self::assertTrue(Utils::contains('ENGLISH', 'ENGLI'));
        self::assertTrue(Utils::contains(
            'ENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISH',
            'ENGLISH'
        ));

        self::assertFalse(Utils::contains('EngliSh', 'GLI'));
        self::assertFalse(Utils::contains('EngliSh', 'English'));
        self::assertFalse(Utils::contains('ENGLISH', 'SCH'));
        self::assertFalse(Utils::contains(
            'ENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISH',
            'DEUSTCH'
        ));

        self::assertTrue(Utils::contains('EngliSh', 'GLI', false));
        self::assertTrue(Utils::contains('EngliSh', 'ENGLISH', false));
        self::assertTrue(Utils::contains('ENGLISH', 'ish', false));
        self::assertTrue(Utils::contains(
            'ENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISHENGLISH',
            'english',
            false
        ));
    }

    public function testSubstrToString(): void
    {
        self::assertEquals('en', Utils::substrToString('english', 'glish'));
        self::assertEquals('english', Utils::substrToString('english', 'test'));
        self::assertNotEquals('en', Utils::substrToString('english', 'lish'));

        self::assertEquals('en', Utils::substrToString('english', 'GLISH', false));
        self::assertEquals('english', Utils::substrToString('english', 'TEST', false));
        self::assertNotEquals('en', Utils::substrToString('english', 'LISH', false));
    }

    public function testMergeObjects(): void
    {
        $obj1 = new stdClass();
        $obj1->test1 = 'x';
        $obj2 = new stdClass();
        $obj2->test2 = 'y';

        $objMerged = Utils::mergeObjects($obj1, $obj2);

        self::assertArrayHasKey('test1', (array) $objMerged);
        self::assertArrayHasKey('test2', (array) $objMerged);
    }

    public function testDateFormats(): void
    {
        $dateFormats = Utils::dateFormats();
        self::assertIsArray($dateFormats);
        self::assertContainsOnly('string', $dateFormats);

        $default_format = $this->grav['config']->get('system.pages.dateformat.default');

        if ($default_format !== null) {
            self::assertArrayHasKey($default_format, $dateFormats);
        }
    }

    public function testTruncate(): void
    {
        self::assertEquals('engli' . '&hellip;', Utils::truncate('english', 5));
        self::assertEquals('english', Utils::truncate('english'));
        self::assertEquals('This is a string to truncate', Utils::truncate('This is a string to truncate'));
        self::assertEquals('Th' . '&hellip;', Utils::truncate('This is a string to truncate', 2));
        self::assertEquals('engli' . '...', Utils::truncate('english', 5, true, " ", "..."));
        self::assertEquals('english', Utils::truncate('english'));
        self::assertEquals('This is a string to truncate', Utils::truncate('This is a string to truncate'));
        self::assertEquals('This' . '&hellip;', Utils::truncate('This is a string to truncate', 3, true));
        self::assertEquals('<input' . '&hellip;', Utils::truncate('<input type="file" id="file" multiple />', 6, true));
    }

    public function testSafeTruncate(): void
    {
        self::assertEquals('This' . '&hellip;', Utils::safeTruncate('This is a string to truncate', 1));
        self::assertEquals('This' . '&hellip;', Utils::safeTruncate('This is a string to truncate', 4));
        self::assertEquals('This is' . '&hellip;', Utils::safeTruncate('This is a string to truncate', 5));
    }

    public function testTruncateHtml(): void
    {
        self::assertEquals('T...', Utils::truncateHtml('This is a string to truncate', 1));
        self::assertEquals('This is...', Utils::truncateHtml('This is a string to truncate', 7));
        self::assertEquals('<p>T...</p>', Utils::truncateHtml('<p>This is a string to truncate</p>', 1));
        self::assertEquals('<p>This...</p>', Utils::truncateHtml('<p>This is a string to truncate</p>', 4));
        self::assertEquals('<p>This is a...</p>', Utils::truncateHtml('<p>This is a string to truncate</p>', 10));
        self::assertEquals('<p>This is a string to truncate</p>', Utils::truncateHtml('<p>This is a string to truncate</p>', 100));
        self::assertEquals('<input type="file" id="file" multiple />', Utils::truncateHtml('<input type="file" id="file" multiple />', 6));
        self::assertEquals('<ol><li>item 1 <i>som...</i></li></ol>', Utils::truncateHtml('<ol><li>item 1 <i>something</i></li><li>item 2 <strong>bold</strong></li></ol>', 10));
        self::assertEquals("<p>This is a string.</p>\n<p>It splits two lines.</p>", Utils::truncateHtml("<p>This is a string.</p>\n<p>It splits two lines.</p>", 100));

        // Exactly at the limit: nothing is cut, so no ellipsis is added.
        self::assertEquals('abc', Utils::truncateHtml('abc', 3));
        self::assertEquals('<p>abc</p>', Utils::truncateHtml('<p>abc</p>', 3));
        self::assertEquals('<p>ab</p><p>c</p>', Utils::truncateHtml('<p>ab</p><p>c</p>', 3));
        self::assertEquals('abc<br>', Utils::truncateHtml('abc<br>', 3));
        self::assertEquals('<p>a</p><p>bc</p>', Utils::truncateHtml('<p>a</p><p>bc</p>', 3));
        self::assertEquals('a<b>b</b>c', Utils::truncateHtml('a<b>b</b>c', 3));
        self::assertEquals('<p>a<em>b</em>c...</p>', Utils::truncateHtml('<p>a<em>b</em>c</p><p>d</p>', 3));
        self::assertEquals('ab...', Utils::truncateHtml('abc', 2));
        self::assertEquals('<p>abc...</p>', Utils::truncateHtml('<p>abcd</p>', 3));
    }

    public function testSafeTruncateHtml(): void
    {
        self::assertEquals('This...', Utils::safeTruncateHtml('This is a string to truncate', 1));
        self::assertEquals('This is a...', Utils::safeTruncateHtml('This is a string to truncate', 3));
        self::assertEquals('<p>This...</p>', Utils::safeTruncateHtml('<p>This is a string to truncate</p>', 1));
        self::assertEquals('<p>This is...</p>', Utils::safeTruncateHtml('<p>This is a string to truncate</p>', 2));
        self::assertEquals('<p>This is a string to...</p>', Utils::safeTruncateHtml('<p>This is a string to truncate</p>', 5));
        self::assertEquals('<p>This is a string to truncate</p>', Utils::safeTruncateHtml('<p>This is a string to truncate</p>', 20));
        self::assertEquals('<input type="file" id="file" multiple />', Utils::safeTruncateHtml('<input type="file" id="file" multiple />', 6));
        self::assertEquals('<ol><li>item 1 <i>something</i></li><li>item 2...</li></ol>', Utils::safeTruncateHtml('<ol><li>item 1 <i>something</i></li><li>item 2 <strong>bold</strong></li></ol>', 5));

        // Exactly at the limit: nothing is cut, so no ellipsis is added.
        self::assertEquals('one two three', Utils::safeTruncateHtml('one two three', 3));
        self::assertEquals('one two three ', Utils::safeTruncateHtml('one two three ', 3));
        self::assertEquals('<p>one two</p><p>three</p>', Utils::safeTruncateHtml('<p>one two</p><p>three</p>', 3));
        self::assertEquals('<p>one two</p><p>three...</p>', Utils::safeTruncateHtml('<p>one two</p><p>three four</p>', 3));
    }

    public function testDecodeNonAsciiEntities(): void
    {
        self::assertSame('<p>é … 中 😀 ©</p>', Utils::decodeNonAsciiEntities('<p>&eacute; &hellip; &#20013; &#x1F600; &copy;</p>'));
        self::assertSame('é … 中', Utils::decodeNonAsciiEntities(Utils::truncateHtml('é … 中 and more', 5, '')));

        // Entities that stand for ASCII characters keep text apart from markup and must stay as written.
        $kept = [
            '&lt;b&gt;', '&LT;b&GT;', '&#60;b&#62;', '&#x3c;b&#X3E;', '&#0060;b', '&nvlt;b&nvgt;', '&amp;lt;', '&#38;lt;',
            '<a title="&quot; onclick=&quot;x">', "<a title='&#39; onclick=&apos;x'>", '<a title=x&#32;onclick&equals;x&Tab;y>',
            '&unknown;', '&lt', '& ;'
        ];
        foreach ($kept as $html) {
            self::assertSame($html, Utils::decodeNonAsciiEntities($html));
        }
    }

    public function testGenerateRandomString(): void
    {
        self::assertNotEquals(Utils::generateRandomString(), Utils::generateRandomString());
        self::assertNotEquals(Utils::generateRandomString(20), Utils::generateRandomString(20));
    }

    public function testGetByteRange(): void
    {
        self::assertSame([0, 2], Utils::getByteRange('bytes=0-2', 10));
        self::assertSame([0, 0], Utils::getByteRange('bytes=0-0', 10));
        self::assertSame([4, 9], Utils::getByteRange('bytes=4-', 10));
        self::assertSame([7, 9], Utils::getByteRange('bytes=-3', 10));
        self::assertSame([0, 9], Utils::getByteRange('bytes=-99', 10));
        self::assertSame([3, 5], Utils::getByteRange('bytes=3-5,7-8', 10));

        // The range never reaches past the end of the file.
        self::assertSame([0, 9], Utils::getByteRange('bytes=0-99999999', 10));
        self::assertSame([0, 9], Utils::getByteRange('bytes=0-99999999999999999999999', 10));

        // Malformed and unsatisfiable headers are ignored instead of raising an error.
        foreach (['', 'x', '=', 'bytes', 'bytes=', 'bytes=5', 'bytes=-', 'bytes=a-b', 'bytes=1-2-3', "bytes=0-2\n", 'items=0-2'] as $header) {
            self::assertNull(Utils::getByteRange($header, 10), $header);
        }
        foreach (['bytes=5-2', 'bytes=10-', 'bytes=10-12', 'bytes=-0', 'bytes=99999999999999999999999-'] as $header) {
            self::assertNull(Utils::getByteRange($header, 10), $header);
        }
        self::assertNull(Utils::getByteRange('bytes=0-', 0));
        self::assertNull(Utils::getByteRange('bytes=-5', 0));
    }

    public function download(): void
    {
    }

    public function testGetMimeByExtension(): void
    {
        self::assertEquals('application/octet-stream', Utils::getMimeByExtension(''));
        self::assertEquals('text/html', Utils::getMimeByExtension('html'));
        self::assertEquals('application/json', Utils::getMimeByExtension('json'));
        self::assertEquals('application/atom+xml', Utils::getMimeByExtension('atom'));
        self::assertEquals('application/rss+xml', Utils::getMimeByExtension('rss'));
        self::assertEquals('image/jpeg', Utils::getMimeByExtension('jpg'));
        self::assertEquals('image/png', Utils::getMimeByExtension('png'));
        self::assertEquals('text/plain', Utils::getMimeByExtension('txt'));
        self::assertEquals('application/msword', Utils::getMimeByExtension('doc'));
        self::assertEquals('application/octet-stream', Utils::getMimeByExtension('foo'));
        self::assertEquals('foo/bar', Utils::getMimeByExtension('foo', 'foo/bar'));
        self::assertEquals('text/html', Utils::getMimeByExtension('foo', 'text/html'));
    }

    public function testGetMimeByExtensionHonoursMediaTypesOverride(): void
    {
        $config = $this->grav['config'];
        $original = $config->get('media.types.rss');

        // A site can change the type served for an output format in its own media.yaml,
        // for example application/xml so an RSS feed can be styled with XSLT (#3735).
        $config->set('media.types.rss.mime', 'application/xml');
        self::assertEquals('application/xml', Utils::getMimeByExtension('rss'));
        self::assertEquals('application/xml', Utils::getMimeByExtension('RSS'));

        $config->set('media.types.rss', $original);
        self::assertEquals('application/rss+xml', Utils::getMimeByExtension('rss'));
    }

    public function testGetExtensionByMime(): void
    {
        self::assertEquals('html', Utils::getExtensionByMime('*/*'));
        self::assertEquals('html', Utils::getExtensionByMime('text/*'));
        self::assertEquals('html', Utils::getExtensionByMime('text/html'));
        self::assertEquals('json', Utils::getExtensionByMime('application/json'));
        self::assertEquals('atom', Utils::getExtensionByMime('application/atom+xml'));
        self::assertEquals('rss', Utils::getExtensionByMime('application/rss+xml'));
        self::assertEquals('jpg', Utils::getExtensionByMime('image/jpeg'));
        self::assertEquals('png', Utils::getExtensionByMime('image/png'));
        self::assertEquals('txt', Utils::getExtensionByMime('text/plain'));
        self::assertEquals('doc', Utils::getExtensionByMime('application/msword'));
        self::assertEquals('html', Utils::getExtensionByMime('foo/bar'));
        self::assertEquals('baz', Utils::getExtensionByMime('foo/bar', 'baz'));
    }

    public function testNormalizePath(): void
    {
        self::assertEquals('/test', Utils::normalizePath('/test'));
        self::assertEquals('test', Utils::normalizePath('test'));
        self::assertEquals('test', Utils::normalizePath('../test'));
        self::assertEquals('/test', Utils::normalizePath('/../test'));
        self::assertEquals('/test2', Utils::normalizePath('/test/../test2'));
        self::assertEquals('/test3', Utils::normalizePath('/test/../test2/../test3'));

        self::assertEquals('//cdnjs.cloudflare.com/ajax/libs/Leaflet.awesome-markers/2.0.2/leaflet.awesome-markers.css', Utils::normalizePath('//cdnjs.cloudflare.com/ajax/libs/Leaflet.awesome-markers/2.0.2/leaflet.awesome-markers.css'));
        self::assertEquals('//use.fontawesome.com/releases/v5.8.1/css/all.css', Utils::normalizePath('//use.fontawesome.com/releases/v5.8.1/css/all.css'));
        self::assertEquals('//use.fontawesome.com/releases/v5.8.1/webfonts/fa-brands-400.eot', Utils::normalizePath('//use.fontawesome.com/releases/v5.8.1/css/../webfonts/fa-brands-400.eot'));

        self::assertEquals('http://cdnjs.cloudflare.com/ajax/libs/Leaflet.awesome-markers/2.0.2/leaflet.awesome-markers.css', Utils::normalizePath('http://cdnjs.cloudflare.com/ajax/libs/Leaflet.awesome-markers/2.0.2/leaflet.awesome-markers.css'));
        self::assertEquals('http://use.fontawesome.com/releases/v5.8.1/css/all.css', Utils::normalizePath('http://use.fontawesome.com/releases/v5.8.1/css/all.css'));
        self::assertEquals('http://use.fontawesome.com/releases/v5.8.1/webfonts/fa-brands-400.eot', Utils::normalizePath('http://use.fontawesome.com/releases/v5.8.1/css/../webfonts/fa-brands-400.eot'));

        self::assertEquals('https://cdnjs.cloudflare.com/ajax/libs/Leaflet.awesome-markers/2.0.2/leaflet.awesome-markers.css', Utils::normalizePath('https://cdnjs.cloudflare.com/ajax/libs/Leaflet.awesome-markers/2.0.2/leaflet.awesome-markers.css'));
        self::assertEquals('https://use.fontawesome.com/releases/v5.8.1/css/all.css', Utils::normalizePath('https://use.fontawesome.com/releases/v5.8.1/css/all.css'));
        self::assertEquals('https://use.fontawesome.com/releases/v5.8.1/webfonts/fa-brands-400.eot', Utils::normalizePath('https://use.fontawesome.com/releases/v5.8.1/css/../webfonts/fa-brands-400.eot'));
    }

    public function testIsFunctionDisabled(): void
    {
        $disabledFunctions = explode(',', ini_get('disable_functions'));

        if ($disabledFunctions[0]) {
            self::assertEquals(Utils::isFunctionDisabled($disabledFunctions[0]), true);
        }
    }

    public function testTimezones(): void
    {
        $timezones = Utils::timezones();

        self::assertIsArray($timezones);
        self::assertContainsOnly('string', $timezones);
    }

    public function testArrayFilterRecursive(): void
    {
        $array = [
            'test'  => '',
            'test2' => 'test2'
        ];

        $array = Utils::arrayFilterRecursive($array, fn($k, $v) => !(is_null($v) || $v === ''));

        self::assertContainsOnly('string', $array);
        self::assertArrayNotHasKey('test', $array);
        self::assertArrayHasKey('test2', $array);
        self::assertEquals('test2', $array['test2']);
    }

    public function testPathPrefixedByLangCode(): void
    {
        $languagesEnabled = $this->grav['config']->get('system.languages.supported', []);
        $arrayOfLanguages = ['en', 'de', 'it', 'es', 'dk', 'el'];
        $languagesNotEnabled = array_diff($arrayOfLanguages, $languagesEnabled);
        $oneLanguageNotEnabled = reset($languagesNotEnabled);

        if (count($languagesEnabled)) {
            $languageCodePathPrefix = Utils::pathPrefixedByLangCode('/' . $languagesEnabled[0] . '/test');
            $this->assertIsString($languageCodePathPrefix);
            $this->assertTrue(in_array($languageCodePathPrefix, $languagesEnabled));
        }

        self::assertFalse(Utils::pathPrefixedByLangCode('/' . $oneLanguageNotEnabled . '/test'));
        self::assertFalse(Utils::pathPrefixedByLangCode('/test'));
        self::assertFalse(Utils::pathPrefixedByLangCode('/xx'));
        self::assertFalse(Utils::pathPrefixedByLangCode('/xx/'));
        self::assertFalse(Utils::pathPrefixedByLangCode('/'));
    }

    public function testDate2timestamp(): void
    {
        $timestamp = strtotime('10 September 2000');
        self::assertSame($timestamp, Utils::date2timestamp('10 September 2000'));
        self::assertSame($timestamp, Utils::date2timestamp('2000-09-10 00:00:00'));
    }

    public function testDate2timestampWithNonStringDate(): void
    {
        // An unquoted YAML date header such as `date: 2000-09-10` never reaches
        // us as a string: the YAML parser reads it as a date and hands over a
        // Unix timestamp, which strtotime() then misreads as a year in the far
        // future. Accept these directly instead. Fixes #3812.
        $timestamp = (new DateTime('2000-09-10 00:00:00'))->getTimestamp();

        self::assertSame($timestamp, Utils::date2timestamp($timestamp));
        self::assertSame($timestamp, Utils::date2timestamp((float) $timestamp));
        self::assertSame($timestamp, Utils::date2timestamp(new DateTime('2000-09-10 00:00:00')));
        self::assertSame($timestamp, Utils::date2timestamp(new DateTimeImmutable('2000-09-10 00:00:00')));
    }

    public function testDate2timestampKeepsReadingBareNumericDates(): void
    {
        // `date: 20000910` is also an int by the time it arrives, but it is the
        // number the author typed rather than a timestamp, and it has always
        // been read correctly as a date. Treating every int as a timestamp
        // would silently move these pages to 1970.
        $timestamp = (new DateTime('2000-09-10 00:00:00'))->getTimestamp();

        self::assertSame($timestamp, Utils::date2timestamp(20000910));
        self::assertSame($timestamp, Utils::date2timestamp('20000910'));
    }

    public function testResolve(): void
    {
        $array = [
            'test' => [
                'test2' => 'test2Value'
            ]
        ];

        self::assertEquals('test2Value', Utils::resolve($array, 'test.test2'));
    }

    public function testGetDotNotation(): void
    {
        $array = [
            'test' => [
                'test2' => 'test2Value',
                'test3' => [
                    'test4' => 'test4Value'
                ]
            ]
        ];

        self::assertEquals('test2Value', Utils::getDotNotation($array, 'test.test2'));
        self::assertEquals('test4Value', Utils::getDotNotation($array, 'test.test3.test4'));
        self::assertEquals('defaultValue', Utils::getDotNotation($array, 'test.non_existent', 'defaultValue'));
    }

    public function testSetDotNotation(): void
    {
        $array = [
            'test' => [
                'test2' => 'test2Value',
                'test3' => [
                    'test4' => 'test4Value'
                ]
            ]
        ];

        $new = [
            'test1' => 'test1Value'
        ];

        Utils::setDotNotation($array, 'test.test3.test4', $new);
        self::assertEquals('test1Value', $array['test']['test3']['test4']['test1']);
    }

    public function testIsPositive(): void
    {
        self::assertTrue(Utils::isPositive(true));
        self::assertTrue(Utils::isPositive(1));
        self::assertTrue(Utils::isPositive('1'));
        self::assertTrue(Utils::isPositive('yes'));
        self::assertTrue(Utils::isPositive('on'));
        self::assertTrue(Utils::isPositive('true'));
        self::assertFalse(Utils::isPositive(false));
        self::assertFalse(Utils::isPositive(0));
        self::assertFalse(Utils::isPositive('0'));
        self::assertFalse(Utils::isPositive('no'));
        self::assertFalse(Utils::isPositive('off'));
        self::assertFalse(Utils::isPositive('false'));
        self::assertFalse(Utils::isPositive('some'));
        self::assertFalse(Utils::isPositive(2));
    }

    public function testGetNonce(): void
    {
        self::assertIsString(Utils::getNonce('test-action'));
        self::assertIsString(Utils::getNonce('test-action', true));
        self::assertSame(Utils::getNonce('test-action'), Utils::getNonce('test-action'));
        self::assertNotSame(Utils::getNonce('test-action'), Utils::getNonce('test-action2'));
    }

    public function testVerifyNonce(): void
    {
        self::assertTrue(Utils::verifyNonce(Utils::getNonce('test-action'), 'test-action'));
    }

    public function testGetPagePathFromToken(): void
    {
        self::assertEquals('', Utils::getPagePathFromToken(''));
        self::assertEquals('/test/path', Utils::getPagePathFromToken('/test/path'));
    }

    public function testUrl(): void
    {
        $this->uri->initializeWithUrl('http://testing.dev/path1/path2')->init();

        // Fail hard
        self::assertSame(false, Utils::url('', true));
        self::assertSame(false, Utils::url(''));
        self::assertSame(false, Utils::url(new stdClass()));
        self::assertSame(false, Utils::url(['foo','bar','baz']));
        self::assertSame(false, Utils::url('user://does/not/exist'));

        // Fail Gracefully
        self::assertSame('/', Utils::url('/', false, true));
        self::assertSame('/', Utils::url('', false, true));
        self::assertSame('/', Utils::url(new stdClass(), false, true));
        self::assertSame('/', Utils::url(['foo','bar','baz'], false, true));
        self::assertSame('/user/does/not/exist', Utils::url('user://does/not/exist', false, true));

        // Simple paths
        self::assertSame('/', Utils::url('/'));
        self::assertSame('/path1', Utils::url('/path1'));
        self::assertSame('/path1/path2', Utils::url('/path1/path2'));
        self::assertSame('/random/path1/path2', Utils::url('/random/path1/path2'));
        self::assertSame('/foobar.jpg', Utils::url('/foobar.jpg'));
        self::assertSame('/path1/foobar.jpg', Utils::url('/path1/foobar.jpg'));
        self::assertSame('/path1/path2/foobar.jpg', Utils::url('/path1/path2/foobar.jpg'));
        self::assertSame('/random/path1/path2/foobar.jpg', Utils::url('/random/path1/path2/foobar.jpg'));

        // Simple paths with domain
        self::assertSame('http://testing.dev/', Utils::url('/', true));
        self::assertSame('http://testing.dev/path1', Utils::url('/path1', true));
        self::assertSame('http://testing.dev/path1/path2', Utils::url('/path1/path2', true));
        self::assertSame('http://testing.dev/random/path1/path2', Utils::url('/random/path1/path2', true));
        self::assertSame('http://testing.dev/foobar.jpg', Utils::url('/foobar.jpg', true));
        self::assertSame('http://testing.dev/path1/foobar.jpg', Utils::url('/path1/foobar.jpg', true));
        self::assertSame('http://testing.dev/path1/path2/foobar.jpg', Utils::url('/path1/path2/foobar.jpg', true));
        self::assertSame('http://testing.dev/random/path1/path2/foobar.jpg', Utils::url('/random/path1/path2/foobar.jpg', true));

        // Relative paths from Grav root.
        self::assertSame('/subdir', Utils::url('subdir'));
        self::assertSame('/subdir/path1', Utils::url('subdir/path1'));
        self::assertSame('/subdir/path1/path2', Utils::url('subdir/path1/path2'));
        self::assertSame('/path1', Utils::url('path1'));
        self::assertSame('/path1/path2', Utils::url('path1/path2'));
        self::assertSame('/foobar.jpg', Utils::url('foobar.jpg'));
        self::assertSame('http://testing.dev/foobar.jpg', Utils::url('foobar.jpg', true));

        // Relative paths from Grav root with domain.
        self::assertSame('http://testing.dev/foobar.jpg', Utils::url('foobar.jpg', true));
        self::assertSame('http://testing.dev/foobar.jpg', Utils::url('/foobar.jpg', true));
        self::assertSame('http://testing.dev/path1/foobar.jpg', Utils::url('/path1/foobar.jpg', true));

        // All Non-existing streams should be treated as external URI / protocol.
        self::assertSame('http://domain.com/path', Utils::url('http://domain.com/path'));
        self::assertSame('ftp://domain.com/path', Utils::url('ftp://domain.com/path'));
        self::assertSame('sftp://domain.com/path', Utils::url('sftp://domain.com/path'));
        self::assertSame('ssh://domain.com', Utils::url('ssh://domain.com'));
        self::assertSame('pop://domain.com', Utils::url('pop://domain.com'));
        self::assertSame('foo://bar/baz', Utils::url('foo://bar/baz'));
        self::assertSame('foo://bar/baz', Utils::url('foo://bar/baz', true));
        self::assertSame('mailto:joe@domain.com', Utils::url('mailto:joe@domain.com', true)); // FIXME <-
    }

    public function testUrlWithRoot(): void
    {
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/path1/path2', '/subdir')->init();

        // Fail hard
        self::assertSame(false, Utils::url('', true));
        self::assertSame(false, Utils::url(''));
        self::assertSame(false, Utils::url(new stdClass()));
        self::assertSame(false, Utils::url(['foo','bar','baz']));
        self::assertSame(false, Utils::url('user://does/not/exist'));

        // Fail Gracefully
        self::assertSame('/subdir/', Utils::url('/', false, true));
        self::assertSame('/subdir/', Utils::url('', false, true));
        self::assertSame('/subdir/', Utils::url(new stdClass(), false, true));
        self::assertSame('/subdir/', Utils::url(['foo','bar','baz'], false, true));
        self::assertSame('/subdir/user/does/not/exist', Utils::url('user://does/not/exist', false, true));

        // Simple paths
        self::assertSame('/subdir/', Utils::url('/'));
        self::assertSame('/subdir/path1', Utils::url('/path1'));
        self::assertSame('/subdir/path1/path2', Utils::url('/path1/path2'));
        self::assertSame('/subdir/random/path1/path2', Utils::url('/random/path1/path2'));
        self::assertSame('/subdir/foobar.jpg', Utils::url('/foobar.jpg'));
        self::assertSame('/subdir/path1/foobar.jpg', Utils::url('/path1/foobar.jpg'));
        self::assertSame('/subdir/path1/path2/foobar.jpg', Utils::url('/path1/path2/foobar.jpg'));
        self::assertSame('/subdir/random/path1/path2/foobar.jpg', Utils::url('/random/path1/path2/foobar.jpg'));

        // Simple paths with domain
        self::assertSame('http://testing.dev/subdir/', Utils::url('/', true));
        self::assertSame('http://testing.dev/subdir/path1', Utils::url('/path1', true));
        self::assertSame('http://testing.dev/subdir/path1/path2', Utils::url('/path1/path2', true));
        self::assertSame('http://testing.dev/subdir/random/path1/path2', Utils::url('/random/path1/path2', true));
        self::assertSame('http://testing.dev/subdir/foobar.jpg', Utils::url('/foobar.jpg', true));
        self::assertSame('http://testing.dev/subdir/path1/foobar.jpg', Utils::url('/path1/foobar.jpg', true));
        self::assertSame('http://testing.dev/subdir/path1/path2/foobar.jpg', Utils::url('/path1/path2/foobar.jpg', true));
        self::assertSame('http://testing.dev/subdir/random/path1/path2/foobar.jpg', Utils::url('/random/path1/path2/foobar.jpg', true));

        // Absolute Paths including the grav base.
        self::assertSame('/subdir/', Utils::url('/subdir'));
        self::assertSame('/subdir/', Utils::url('/subdir/'));
        self::assertSame('/subdir/path1', Utils::url('/subdir/path1'));
        self::assertSame('/subdir/path1/path2', Utils::url('/subdir/path1/path2'));
        self::assertSame('/subdir/foobar.jpg', Utils::url('/subdir/foobar.jpg'));
        self::assertSame('/subdir/path1/foobar.jpg', Utils::url('/subdir/path1/foobar.jpg'));

        // Absolute paths from Grav root with domain.
        self::assertSame('http://testing.dev/subdir/', Utils::url('/subdir', true));
        self::assertSame('http://testing.dev/subdir/', Utils::url('/subdir/', true));
        self::assertSame('http://testing.dev/subdir/path1', Utils::url('/subdir/path1', true));
        self::assertSame('http://testing.dev/subdir/path1/path2', Utils::url('/subdir/path1/path2', true));
        self::assertSame('http://testing.dev/subdir/foobar.jpg', Utils::url('/subdir/foobar.jpg', true));
        self::assertSame('http://testing.dev/subdir/path1/foobar.jpg', Utils::url('/subdir/path1/foobar.jpg', true));

        // Relative paths from Grav root.
        self::assertSame('/subdir/sub', Utils::url('/sub'));
        self::assertSame('/subdir/subdir', Utils::url('subdir'));
        self::assertSame('/subdir/subdir2/sub', Utils::url('/subdir2/sub'));
        self::assertSame('/subdir/subdir/path1', Utils::url('subdir/path1'));
        self::assertSame('/subdir/subdir/path1/path2', Utils::url('subdir/path1/path2'));
        self::assertSame('/subdir/path1', Utils::url('path1'));
        self::assertSame('/subdir/path1/path2', Utils::url('path1/path2'));
        self::assertSame('/subdir/foobar.jpg', Utils::url('foobar.jpg'));
        self::assertSame('http://testing.dev/subdir/foobar.jpg', Utils::url('foobar.jpg', true));

        // All Non-existing streams should be treated as external URI / protocol.
        self::assertSame('http://domain.com/path', Utils::url('http://domain.com/path'));
        self::assertSame('ftp://domain.com/path', Utils::url('ftp://domain.com/path'));
        self::assertSame('sftp://domain.com/path', Utils::url('sftp://domain.com/path'));
        self::assertSame('ssh://domain.com', Utils::url('ssh://domain.com'));
        self::assertSame('pop://domain.com', Utils::url('pop://domain.com'));
        self::assertSame('foo://bar/baz', Utils::url('foo://bar/baz'));
        self::assertSame('foo://bar/baz', Utils::url('foo://bar/baz', true));
        // self::assertSame('mailto:joe@domain.com', Utils::url('mailto:joe@domain.com', true)); // FIXME <-
    }


    /**
     * The root-stripping used to run an unanchored regex, so any path containing a segment equal to the install
     * folder had that segment cut out of the middle: `/images/subdir/foo.png` came back `/subdir/imagesfoo.png`.
     */
    public function testUrlWithRootDoesNotStripMatchingSegmentFromTheMiddle(): void
    {
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/path1/path2', '/subdir')->init();

        self::assertSame('/subdir/images/subdir/foo.png', Utils::url('/images/subdir/foo.png'));
        self::assertSame('/subdir/path1/subdir', Utils::url('/path1/subdir'));
        self::assertSame('/subdir/a/subdir/b/subdir/c', Utils::url('/a/subdir/b/subdir/c'));

        // The leading occurrence is still stripped, and only on a segment boundary.
        self::assertSame('/subdir/path1', Utils::url('/subdir/path1'));
        self::assertSame('/subdir/subdir2/sub', Utils::url('/subdir2/sub'));
    }

    /**
     * A page route carrying a query string or fragment used to miss the page lookup entirely and fall through to a
     * raw path, losing both the language prefix and the configured url extension.
     */
    public function testUrlKeepsQueryAndFragmentWhilePageStillResolves(): void
    {
        $this->initPages();

        // The fixture keeps `include_default_lang` on, so even `en` is prefixed.
        self::assertSame('/en/blog', Utils::url('/blog'));
        self::assertSame('/en/blog?page=2', Utils::url('/blog?page=2'));
        self::assertSame('/en/blog#intro', Utils::url('/blog#intro'));
        self::assertSame('/en/blog?page=2#intro', Utils::url('/blog?page=2#intro'));

        // A non-page path is still passed through untouched.
        self::assertSame('/not-a-page?page=2', Utils::url('/not-a-page?page=2'));
    }

    /**
     * Page URLs carry the active language; asset-style paths deliberately do not, and `$lang` is the opt-in for
     * the language-sensitive routes in between (plugin routes, form actions).
     */
    public function testUrlLanguageHandling(): void
    {
        $this->initPages('fr');

        // Pages are language-aware on their own.
        self::assertSame('/fr/blog', Utils::url('/blog'));
        self::assertSame('/fr/blog?page=2', Utils::url('/blog?page=2'));

        // Non-page paths stay language-neutral by default: this is the branch asset URLs go through.
        self::assertSame('/user/themes/test/img.png', Utils::url('/user/themes/test/img.png'));
        self::assertSame('/search', Utils::url('/search'));
        self::assertSame('/search', Utils::url('/search', false, false, false));

        // ...and opt in for routes that need it.
        self::assertSame('/fr/search', Utils::url('/search', false, false, true));
        self::assertSame('/vi/search', Utils::url('/search', false, false, 'vi'));
        self::assertSame('/fr/search?q=x', Utils::url('/search?q=x', false, false, true));

        // An explicit language switches the prefix on a resolved page too.
        self::assertSame('/vi/blog', Utils::url('/blog', false, false, 'vi'));

        // Streams are never language-prefixed, whatever is asked for.
        self::assertSame('/user/does/not/exist', Utils::url('user://does/not/exist', false, true, 'vi'));

        // Relative paths are resolved from the Grav root and never treated as routes.
        self::assertSame('/blog', Utils::url('blog'));
    }

    /**
     * On a subfolder install the page lookup used to run against the un-stripped path, so it never matched and
     * every absolute link fell through to a raw path with no language prefix and no url extension.
     */
    public function testUrlResolvesPagesOnSubfolderInstall(): void
    {
        $this->uri->initializeWithUrlAndRootPath('http://testing.dev/subdir/blog', '/subdir')->init();
        $this->initPages('fr');

        self::assertSame('/subdir/fr/blog', Utils::url('/subdir/blog'));
        self::assertSame('/subdir/fr/blog', Utils::url('/blog'));
    }

    /**
     * Point the page stream at the simple-site fixture and build the index for the given language.
     *
     * @param string|null $lang
     * @return void
     */
    protected function initPages($lang = null): void
    {
        /** @var UniformResourceLocator $locator */
        $locator = $this->grav['locator'];
        $locator->addPath('page', '', 'tests/fake/simple-site/user/pages', false);

        if ($lang !== null) {
            $this->grav['language']->setActive($lang);
        }

        $this->grav['pages']->init();
    }

    public function testUrlWithStreams(): void
    {
    }

    public function testUrlwithExternals(): void
    {
        $this->uri->initializeWithUrl('http://testing.dev/path1/path2')->init();
        self::assertSame('http://foo.com', Utils::url('http://foo.com'));
        self::assertSame('https://foo.com', Utils::url('https://foo.com'));
        self::assertSame('//foo.com', Utils::url('//foo.com'));
        self::assertSame('//foo.com?param=x', Utils::url('//foo.com?param=x'));
    }

    public function testMultibyteParseUrlKeepsIpv6Hosts(): void
    {
        self::assertSame(
            ['scheme' => 'http', 'host' => '[2001:db8::1]', 'path' => '/docs'],
            Utils::multibyteParseUrl('http://[2001:db8::1]/docs')
        );
        self::assertSame(
            ['scheme' => 'https', 'host' => '[::1]', 'port' => '8443', 'path' => '/ü', 'query' => 'a=[1]'],
            Utils::multibyteParseUrl('https://[::1]:8443/ü?a=[1]')
        );
    }

    public function testShippedDangerousExtensionsRefuseRenderedXmlFormats(): void
    {
        /** @var \Grav\Common\Config\Config $config */
        $config = $this->grav['config'];
        $shipped = \Grav\Common\Yaml::parse((string)file_get_contents(GRAV_ROOT . '/system/config/security.yaml'));
        $config->set('security.uploads_dangerous_extensions', $shipped['uploads_dangerous_extensions']);

        foreach (['feed.xml', 'page.xhtm', 'style.xsl', 'style.xslt', 'news.atom', 'news.rss', 'data.rdf', 'formula.mml', 'FEED.XML', 'feed.xml.txt'] as $name) {
            self::assertFalse(Utils::checkFilename($name), $name);
        }
        self::assertTrue(Utils::checkFilename('photo.png'));
        self::assertTrue(Utils::checkFilename('report.pdf'));
    }

    public function testCheckFilenameRefusesApacheTypeMaps(): void
    {
        /** @var \Grav\Common\Config\Config $config */
        $config = $this->grav['config'];
        $shipped = \Grav\Common\Yaml::parse((string)file_get_contents(GRAV_ROOT . '/system/config/security.yaml'));
        self::assertContains('var', $shipped['uploads_dangerous_extensions']);

        // Refused whatever the site's own list says.
        foreach ([$shipped['uploads_dangerous_extensions'], []] as $list) {
            $config->set('security.uploads_dangerous_extensions', $list);
            foreach (['report.var', 'photo.var.jpg', 'photo.VAR.png', 'notes.en.var.txt'] as $name) {
                self::assertFalse(Utils::checkFilename($name), $name);
            }
            self::assertTrue(Utils::checkFilename('var.png'));
            self::assertTrue(Utils::checkFilename('variable.png'));
            self::assertTrue(Utils::checkFilename('a.variant.png'));
        }
    }

    public function testCheckFilename(): void
    {
        // configure extension for consistent results
        /** @var \Grav\Common\Config\Config $config */
        $config = $this->grav['config'];
        $config->set('security.uploads_dangerous_extensions', ['php', 'html', 'htm', 'exe', 'js']);

        self::assertFalse(Utils::checkFilename('foo.php'));
        self::assertFalse(Utils::checkFilename('foo.PHP'));
        self::assertFalse(Utils::checkFilename('bar.js'));

        self::assertTrue(Utils::checkFilename('foo.json'));
        self::assertTrue(Utils::checkFilename('foo.xml'));
        self::assertTrue(Utils::checkFilename('foo.yaml'));
        self::assertTrue(Utils::checkFilename('foo.yml'));

        // GHSA-76qg-8r9h-pxxr: HTML metacharacters in a filename are rejected so a
        // stored filename cannot carry an XSS payload into the DOM.
        self::assertFalse(Utils::checkFilename('<img src=x onerror=alert(1)>.png'));
        self::assertFalse(Utils::checkFilename('foo">bar.png'));
        self::assertFalse(Utils::checkFilename('a<b.png'));
        // `'` stays allowed — common in legitimate names, not a tag-breakout char.
        self::assertTrue(Utils::checkFilename("Bob's photo.png"));

        // A dangerous extension anywhere in the name is rejected, since AddHandler
        // servers run `evil.php.jpg` as PHP.
        self::assertFalse(Utils::checkFilename('evil.php.jpg'));
        self::assertFalse(Utils::checkFilename('evil.PhP.png'));
        self::assertFalse(Utils::checkFilename('page.html.txt'));
        self::assertTrue(Utils::checkFilename('report.v1.2.pdf'));
        self::assertTrue(Utils::checkFilename('archive.tar.gz'));

        // PHP-executable extensions stay blocked even when the config drops them.
        $config->set('security.uploads_dangerous_extensions', []);
        self::assertFalse(Utils::checkFilename('foo.php'));
        self::assertFalse(Utils::checkFilename('foo.phtml'));
        self::assertFalse(Utils::checkFilename('foo.pht'));
        self::assertFalse(Utils::checkFilename('foo.php7.gif'));
        self::assertTrue(Utils::checkFilename('foo.html'));
    }

    public function testReplaceLastOccurrenceWithMultibyteText(): void
    {
        self::assertSame('/blog/über-uns', Utils::replaceLastOccurrence('.json', '', '/blog/über-uns.json'));
        self::assertSame('/café/x/a/y', Utils::replaceLastOccurrence('/x', '/y', '/café/x/a/x'));
        self::assertSame('/日本語/ブログ', Utils::replaceLastOccurrence('.rss', '', '/日本語/ブログ.rss'));
        self::assertSame('/blog/feed', Utils::replaceLastOccurrence('.rss', '', '/blog/feed.rss'));
        self::assertSame('no match', Utils::replaceLastOccurrence('.rss', '', 'no match'));
    }
}
