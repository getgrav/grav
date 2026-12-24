<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Grav\Common\Assets;
use Grav\Common\Browser;
use Grav\Common\Config\CompiledBase;
use Grav\Common\Config\Languages;
use Grav\Common\Config\Setup;
use Grav\Common\Data\BlueprintSchema;
use Grav\Common\Data\Data;
use Grav\Common\Helpers\PluginAutoloader;
use Grav\Common\Inflector;
use Grav\Common\Service\SessionServiceProvider;
use Grav\Common\Twig\Sandbox\GravSecurityPolicy;
use Twig\Sandbox\SecurityNotAllowedFunctionError;
use Twig\Sandbox\SecurityNotAllowedMethodError;

/**
 * Unit tests verifying functional parity of initialization and page-render optimizations.
 */
class PerformanceOptimizationsTest extends \PHPUnit\Framework\TestCase
{
    public function testCompiledBaseEncodeCompiledRoundTrip(): void
    {
        $payload = [
            '@class' => 'Grav\\Common\\Config\\CompiledConfig',
            'timestamp' => 1700000000,
            'flag' => true,
            'nothing' => null,
            'float' => 3.14,
            'nested' => [
                'quoted' => "it's a \"test\"\nline2",
                'list' => [1, 2, 3],
                'empty' => [],
                'obj' => (object)['a' => 'b'],
            ],
        ];

        $php = 'return ' . CompiledBase::encodeCompiled($payload) . ';';
        $decoded = eval($php);

        $expected = $payload;
        $expected['nested']['obj'] = ['a' => 'b'];
        self::assertSame($expected, $decoded);
    }

    public function testDataJoinSkipsBlueprintsWhenNoArrayOverlap(): void
    {
        $called = false;
        $data = new Data(
            ['plugins' => ['demo' => ['enabled' => false, 'nested' => ['a' => 1]]]],
            static function () use (&$called): BlueprintSchema {
                $called = true;
                return new BlueprintSchema();
            }
        );

        // Scalar override of scalar key + adding a new array key: no array-array overlap.
        $data->join('plugins/demo', ['enabled' => true, 'extra' => ['x' => 2]], '/');
        self::assertFalse($called, 'Blueprints should not be loaded when no key is an array on both sides');
        self::assertSame(
            ['enabled' => true, 'nested' => ['a' => 1], 'extra' => ['x' => 2]],
            $data->get('plugins.demo')
        );

        // Overlapping array key MUST consult blueprints.
        $data->join('plugins/demo', ['nested' => ['b' => 2]], '/');
        self::assertTrue($called, 'Blueprints must be loaded when a key is an array in both old and new data');
    }

    public function testLazyGravSecurityPolicyDefersBuildAndEnforcesRules(): void
    {
        $builds = 0;
        $policy = GravSecurityPolicy::lazy(static function () use (&$builds): GravSecurityPolicy {
            $builds++;
            return new GravSecurityPolicy(
                allowedTags: ['if'],
                allowedFilters: ['escape'],
                allowedMethods: [stdClass::class => ['allowed']],
                allowedProperties: [stdClass::class => ['ok']],
                allowedFunctions: ['range']
            );
        });

        self::assertInstanceOf(GravSecurityPolicy::class, $policy);
        self::assertSame(0, $builds, 'Factory must not run until a security check is invoked');

        $policy->checkSecurity(['if'], ['escape'], ['range']);
        self::assertSame(1, $builds);

        // Subsequent checks reuse the resolved policy.
        self::assertTrue($policy->isClassAllowed(new stdClass()));
        self::assertSame(1, $builds);

        $this->expectException(SecurityNotAllowedFunctionError::class);
        $policy->checkSecurity([], [], ['system']);
    }

    public function testLazyGravSecurityPolicyBlocksDisallowedMethod(): void
    {
        $policy = GravSecurityPolicy::lazy(static fn(): GravSecurityPolicy => new GravSecurityPolicy(
            allowedMethods: [stdClass::class => ['safe']]
        ));

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new stdClass(), 'unsafe');
    }

    public function testBrowserLazyUserAgentParsingPreservesSnapshot(): void
    {
        $orig = $_SERVER['HTTP_USER_AGENT'] ?? null;
        try {
            $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';
            $browser = new Browser();

            // Mutate $_SERVER after construction to ensure Browser captured the UA at construct time.
            $_SERVER['HTTP_USER_AGENT'] = 'curl/8.0.0';

            self::assertSame('chrome', $browser->getBrowser());
            self::assertSame('macintosh', $browser->getPlatform());
            self::assertSame(130, $browser->getVersion());
            self::assertTrue($browser->isHuman());

            unset($_SERVER['HTTP_USER_AGENT']);
            $empty = new Browser();
            self::assertSame('', $empty->getBrowser());
            self::assertFalse($empty->isHuman());
        } finally {
            if ($orig === null) {
                unset($_SERVER['HTTP_USER_AGENT']);
            } else {
                $_SERVER['HTTP_USER_AGENT'] = $orig;
            }
        }
    }

    public function testSessionPrefixDefersInflectorWhenValid(): void
    {
        $called = false;
        $factory = static function () use (&$called): Inflector {
            $called = true;
            return new Inflector();
        };

        self::assertSame('grav-site', SessionServiceProvider::resolveSessionPrefix($factory, 'grav-site'));
        self::assertSame('__Secure-grav-site', SessionServiceProvider::resolveSessionPrefix($factory, '__Secure-grav-site'));
        self::assertSame('__Host-grav-site', SessionServiceProvider::resolveSessionPrefix($factory, '__Host-grav-site'));
        self::assertFalse($called, 'Inflector factory must not be called for valid cookie names');

        // Invalid cookie name (contains spaces/dot) must fall back to inflector.
        self::assertSame('__Secure-my-site', SessionServiceProvider::resolveSessionPrefix($factory, '__Secure-My Site'));
        self::assertTrue($called);
    }

    public function testLanguagesMergeLanguageLazyLoadsOnlyRequestedCode(): void
    {
        $loaded = [];
        $languages = new Languages();
        $languages->setLoader(static function (string $code): array {
            return [$code => ['CORE' => strtoupper($code)]];
        }, ['en', 'fr', 'de']);

        $languages->mergeLanguageLazy('en', static function () use (&$loaded): array {
            $loaded[] = 'en';
            return ['THEME' => 'English Theme'];
        });
        $languages->mergeLanguageLazy('fr', static function () use (&$loaded): array {
            $loaded[] = 'fr';
            return ['THEME' => 'French Theme'];
        });

        self::assertSame([], $loaded);
        self::assertSame('English Theme', $languages->get('en.THEME'));
        self::assertSame('EN', $languages->get('en.CORE'));
        self::assertSame(['en'], $loaded, 'Only the requested language file should be loaded');

        // loadAll() (via toArray()) loads remaining lazy languages.
        $all = $languages->toArray();
        self::assertSame(['en', 'fr'], $loaded);
        self::assertSame('French Theme', $all['fr']['THEME']);
    }

    public function testPluginAutoloaderClassMapOrderAndAlwaysHandling(): void
    {
        $root = sys_get_temp_dir() . '/grav-perf-pa-' . bin2hex(random_bytes(4));
        mkdir($root . '/a', 0777, true);
        mkdir($root . '/b', 0777, true);
        file_put_contents($root . '/a/Item.php', "<?php\n");
        file_put_contents($root . '/b/Item.php', "<?php\n");

        try {
            $a = new ClassLoader();
            $a->addClassMap(['Demo\\Item' => $root . '/a/Item.php']);
            $b = new ClassLoader();
            $b->addClassMap(['Demo\\Item' => $root . '/b/Item.php']);
            $b->setApcuPrefix('test-apcu-prefix');

            $index = new PluginAutoloader([$a, $b]);
            self::assertSame($root . '/a/Item.php', $index->findFile('Demo\\Item'));
            self::assertFalse($index->findFile('NonExistent\\ClassName'));
        } finally {
            @unlink($root . '/a/Item.php');
            @unlink($root . '/b/Item.php');
            @rmdir($root . '/a');
            @rmdir($root . '/b');
            @rmdir($root);
        }
    }

    public function testTwigProcessStringNoSyntaxFastPathAndCrlfNormalization(): void
    {
        $grav = \Grav\Common\Grav::instance();
        $twig = new \Grav\Common\Twig\Twig($grav);
        $loaderArray = new \Twig\Loader\ArrayLoader([]);
        $prop = new \ReflectionProperty(\Grav\Common\Twig\Twig::class, 'loaderArray');
        $prop->setValue($twig, $loaderArray);
        $twig->twig = new \Grav\Common\Twig\TwigEnvironment($loaderArray);

        // Empty and plain HTML strings return unchanged without registering/compiling @Var: templates
        self::assertSame('', $twig->processString(''));
        self::assertSame('<p>Hello World</p>', $twig->processString('<p>Hello World</p>'));
        self::assertSame("line1\nline2\nline3", $twig->processString("line1\r\nline2\rline3"));
        self::assertSame('<p>Plain</p>', $twig->processTemplateString('<p>Plain</p>'));
        self::assertFalse($loaderArray->exists('@Var:<p>Hello World</p>'));
        self::assertFalse($loaderArray->exists('@Template:<p>Plain</p>'));

        // Strings with actual Twig delimiters still render normally
        self::assertSame('Hello Grav', $twig->processString('Hello {{ name }}', ['name' => 'Grav']));
        self::assertSame('OK', $twig->processString('{% if true %}OK{% endif %}'));
        self::assertSame('ab', $twig->processString('a{# comment #}b'));
        self::assertSame('Trusted 42', $twig->processTemplateString('Trusted {{ n }}', ['n' => 42]));
    }

    public function testTwigEnvironmentCachesEscaperExtensionShim(): void
    {
        $env = new \Grav\Common\Twig\TwigEnvironment(new \Twig\Loader\ArrayLoader([]));
        $first = $env->getExtension(\Twig\Extension\EscaperExtension::class);
        $second = $env->getExtension(\Twig\Extension\EscaperExtension::class);

        self::assertSame($first, $second);
    }

    public function testDeferredNodeVisitorSkippableHandlesDeferredAndEmbeds(): void
    {
        $env = new \Twig\Environment(new \Twig\Loader\ArrayLoader([
            'plain.twig' => '{% block a %}A{% endblock %}',
            'deferred.twig' => '{% block head deferred %}{{ x }}{% endblock %}{% set x = "AFTER" %}',
            'embed_base.twig' => '[{% block slot %}{% endblock %}]',
            'embed.twig' => '{% embed "embed_base.twig" %}{% block slot deferred %}{{ y }}{% endblock %}{% set y = "EMB" %}{% endembed %}',
        ]));
        $env->addExtension(new \Twig\DeferredExtension\DeferredExtension());

        self::assertSame('A', $env->render('plain.twig'));
        self::assertSame('AFTER', $env->render('deferred.twig'));
        self::assertSame('[EMB]', $env->render('embed.twig'));
    }

    public function testPageTaxonomyFastPathMatchesNormalizedBehavior(): void
    {
        $page = new \Grav\Common\Page\Page();

        // Already normalized array of string lists keeps same data
        $clean = ['category' => ['news', 'blog'], 'tag' => ['php']];
        self::assertSame($clean, $page->taxonomy($clean));

        // Scalar values and ints/nulls normalize identically to (array) + (string)
        $mixed = ['category' => 'single', 'year' => [2026], 'empty' => null];
        self::assertSame(['category' => ['single'], 'year' => ['2026'], 'empty' => []], $page->taxonomy($mixed));

        // Numeric order prefix helpers handle numbered and non-numbered folders cleanly
        $root = sys_get_temp_dir() . '/grav-page-scan-' . bin2hex(random_bytes(4));
        $dir = $root . '/02.hello-world';
        mkdir($dir, 0777, true);
        $md = $dir . '/default.md';
        file_put_contents($md, "---\ntitle: Hello\ntaxonomy:\n  tag: [fast]\n---\nBody");
        try {
            $p1 = new \Grav\Common\Page\Page();
            $p1->init(new \SplFileInfo($md), '.md');

            $p2 = new \Grav\Common\Page\Page();
            $p2->initFromScan($md, '.md', (int)filemtime($md), false);

            self::assertSame($p1->slug(), $p2->slug());
            self::assertSame($p1->visible(), $p2->visible());
            self::assertSame($p1->title(), $p2->title());
            self::assertSame($p1->taxonomy(), $p2->taxonomy());
            self::assertSame($p1->language(), $p2->language());
            self::assertSame($p1->published(), $p2->published());
            self::assertSame($p1->id(), $p2->id());
        } finally {
            @unlink($md);
            @rmdir($dir);
            @rmdir($root);
        }
    }

    public function testCompiledConfigMergeEqualsReplacementExactness(): void
    {
        $ref = new \ReflectionMethod(\Grav\Common\Config\CompiledConfig::class, 'mergeEqualsReplacement');

        self::assertTrue($ref->invoke(null, ['a' => 1, 'b' => 2], ['a' => 1, 'b' => 2]));
        self::assertTrue($ref->invoke(null, [], ['a' => 1]));
        self::assertTrue($ref->invoke(null, ['a' => 1, 'b' => 2], ['a' => 10, 'b' => 20, 'c' => 30]));
        self::assertTrue($ref->invoke(null, ['a' => ['x' => 1]], ['a' => ['x' => 2, 'y' => 3]]));

        // Missing key in replacement -> blueprint needed to decide merge vs replace
        self::assertFalse($ref->invoke(null, ['a' => 1, 'b' => 2], ['a' => 10]));
        // Nested missing key -> blueprint needed
        self::assertFalse($ref->invoke(null, ['a' => ['x' => 1, 'y' => 2]], ['a' => ['x' => 10]]));
        // Different key order -> blueprint needed to preserve exact === key ordering
        self::assertFalse($ref->invoke(null, ['a' => 1, 'b' => 2], ['b' => 20, 'a' => 10]));

        // Blueprint::setUseCompiledCache(false) loads identical data without writing cache/compiled/files
        $bpPath = sys_get_temp_dir() . '/grav-bp-nocache-' . bin2hex(random_bytes(4)) . '.yaml';
        file_put_contents($bpPath, "form:\n  fields:\n    title:\n      type: text\n");
        $compiledPath = CACHE_DIR . 'compiled/files/' . md5($bpPath) . '.yaml.php';
        @unlink($compiledPath);
        try {
            $bp = (new \Grav\Common\Data\Blueprint($bpPath))->setUseCompiledCache(false);
            $bp->load();
            self::assertSame('text', $bp->get('form/fields/title/type'));
            self::assertFileDoesNotExist($compiledPath);
        } finally {
            @unlink($bpPath);
            @unlink($compiledPath);
        }
    }

    public function testCompiledFileEncodeCompiledMatchesVarExport(): void
    {
        $file = \Grav\Common\File\CompiledYamlFile::instance(sys_get_temp_dir() . '/grav-enc-test.yaml');
        $ref = new \ReflectionMethod($file, 'encodeCompiled');

        $payload = [
            'str' => "hello 'world' \\ slash\nline2\r\t",
            'nul' => "a\0b",
            'int' => 42,
            'neg' => -7,
            'float' => 3.5,
            'bool_t' => true,
            'bool_f' => false,
            'nil' => null,
            'nested' => [0 => 'zero', 'k\'\\' => ['deep' => true]],
        ];

        $php = 'return ' . $ref->invoke($file, $payload) . ';';
        $decoded = eval($php);
        $file->free();

        self::assertSame($payload, $decoded);
    }

    public function testCacheClearStandardPreservesScanCacheWhileAllRemovesIt(): void
    {
        $grav = \Grav\Common\Grav::instance();
        /** @var \RocketTheme\Toolbox\ResourceLocator\UniformResourceLocator $locator */
        $locator = $grav['locator'];
        $pagesDir = $locator->findResource('cache://compiled/pages', true, true);
        if (!is_dir($pagesDir)) {
            mkdir($pagesDir, 0777, true);
        }

        $scanFile = $pagesDir . '/scan-unit-test-preserve.ser';
        $checkFile = $pagesDir . '/check-unit-test-preserve.ser';
        $indexFile = $pagesDir . '/index-unit-test-preserve.sqlite';
        file_put_contents($scanFile, 'scan-data');
        file_put_contents($checkFile, 'check-data');
        file_put_contents($indexFile, 'index-data');

        try {
            \Grav\Common\Cache::clearCache('standard');
            self::assertFileExists($scanFile, 'Standard cache clear must preserve scan-*.ser');
            self::assertFileDoesNotExist($checkFile, 'Standard cache clear must remove check-*.ser');
            self::assertFileDoesNotExist($indexFile, 'Standard cache clear must remove index-*.sqlite');

            \Grav\Common\Cache::clearCache('all');
            self::assertFileDoesNotExist($scanFile, 'All cache clear must remove scan-*.ser');
        } finally {
            @unlink($scanFile);
            @unlink($checkFile);
            @unlink($indexFile);
        }
    }

    public function testCompiledMarkdownFileSinglePassDecodeEdgeCases(): void
    {
        $path = sys_get_temp_dir() . '/grav-md-singlepass-' . bin2hex(random_bytes(4)) . '.md';
        try {
            // BOM + CRLF + tab-indented nested YAML + multiple blank lines after closing ---
            file_put_contents($path, "\xef\xbb\xbf---\r\ntitle: Hello\r\nmeta:\r\n\tkey: val\r\n---\r\n\r\nBody\r\nLine2");
            $file = \Grav\Common\File\CompiledMarkdownFile::instance($path);
            self::assertSame(['title' => 'Hello', 'meta' => ['key' => 'val']], $file->header());
            self::assertSame("Body\nLine2", $file->markdown());
            $file->free();

            // No frontmatter preserves leading whitespace in markdown
            file_put_contents($path, "  just markdown\r\nline 2");
            $file = \Grav\Common\File\CompiledMarkdownFile::instance($path);
            self::assertSame([], $file->header());
            self::assertSame('', $file->frontmatter());
            self::assertSame("  just markdown\nline 2", $file->markdown());
            $file->free();
        } finally {
            @unlink($path);
            @unlink(CACHE_DIR . 'compiled/files/' . md5($path) . '.md.php');
        }
    }

    public function testInitFromScanPreservesMultiLanguageIdPrefix(): void
    {
        $root = sys_get_temp_dir() . '/grav-page-lang-id-' . bin2hex(random_bytes(4));
        $dir = $root . '/01.home';
        mkdir($dir, 0777, true);
        $md = $dir . '/default.md';
        file_put_contents($md, "---\ntitle: Home\n---\nHello");
        $mtime = (int)filemtime($md);

        try {
            \Grav\Common\Page\Page::setScanConfig([
                'active_lang' => 'fr',
                'hide_home_route' => false,
                'home_alias' => '/home',
                'home_route' => '/home',
                'force_lowercase_urls' => false,
                'is_admin' => false,
                'process_frontmatter_twig' => false,
                'publish_dates' => false,
                'append_url_extension' => '',
                'process' => ['markdown' => true, 'twig' => false],
            ]);
            $pFr = new \Grav\Common\Page\Page();
            $pFr->initFromScan($md, '.md', $mtime, false);

            \Grav\Common\Page\Page::setScanConfig([
                'active_lang' => 'de',
                'hide_home_route' => false,
                'home_alias' => '/home',
                'home_route' => '/home',
                'force_lowercase_urls' => false,
                'is_admin' => false,
                'process_frontmatter_twig' => false,
                'publish_dates' => false,
                'append_url_extension' => '',
                'process' => ['markdown' => true, 'twig' => false],
            ]);
            $pDe = new \Grav\Common\Page\Page();
            $pDe->initFromScan($md, '.md', $mtime, false);

            self::assertSame('fr' . $mtime . md5($md), $pFr->id());
            self::assertSame('de' . $mtime . md5($md), $pDe->id());
            self::assertNotSame($pFr->id(), $pDe->id());
        } finally {
            \Grav\Common\Page\Page::setScanConfig(null);
            @unlink($md);
            @rmdir($dir);
            @rmdir($root);
        }
    }

    public function testLanguagesPendingQueuePreservesOrderBetweenLazyLoaderAndMerge(): void
    {
        $languages = new \Grav\Common\Config\Languages();
        $languages->setLoader(static fn(string $code): array => [
            $code => ['KEY' => 'from_base', 'BASE_ONLY' => 'yes'],
        ], ['fr']);

        // Theme registers a lazy loader first, then a plugin overrides the same key later.
        $languages->mergeLanguageLazy('fr', static fn(): array => ['KEY' => 'from_theme', 'THEME_ONLY' => 'yes']);
        $languages->mergeRecursive(['fr' => ['KEY' => 'from_plugin_override']]);

        self::assertSame('from_plugin_override', $languages->get('fr.KEY'));
        self::assertSame('yes', $languages->get('fr.THEME_ONLY'));
        self::assertSame('yes', $languages->get('fr.BASE_ONLY'));
    }

    public function testCachedScanHeaderCatchesMalformedFrontmatterYaml(): void
    {
        $root = sys_get_temp_dir() . '/grav-bad-fm-' . bin2hex(random_bytes(4));
        $dir = $root . '/01.broken';
        mkdir($dir, 0777, true);
        $md = $dir . '/default.md';
        $fm = $dir . '/frontmatter.yaml';
        file_put_contents($md, "---\ntitle: Valid\n---\nBody");
        // Backdate mtime so scan reuse (mtime < recorded_time) triggers.
        $past = time() - 10;
        touch($md, $past);
        file_put_contents($fm, "bad: [unclosed\n  invalid: :");

        $size = filesize($md);
        $key = 'k1';
        \Grav\Common\File\CompiledMarkdownFile::beginScan(
            [$key => ['title' => 'Valid']],
            [$md => [$past, $size, $key, $past + 5]]
        );
        try {
            $page = new \Grav\Common\Page\Page();
            $page->initFromScan($md, '.md', $past, true);

            // Must not throw: converts into per-page FRONTMATTER_ERROR_PAGE header/content.
            self::assertIsObject($page->header());
            self::assertNotEmpty($page->rawMarkdown());
        } finally {
            \Grav\Common\File\CompiledMarkdownFile::endScan();
            @unlink($fm);
            @unlink($md);
            @rmdir($dir);
            @rmdir($root);
        }
    }

    public function testLazySandboxPolicyRetriesAfterFactoryException(): void
    {
        $attempts = 0;
        $policy = \Grav\Common\Twig\Sandbox\GravSecurityPolicy::lazy(function () use (&$attempts) {
            $attempts++;
            if ($attempts === 1) {
                throw new \RuntimeException('transient');
            }

            return new \Grav\Common\Twig\Sandbox\GravSecurityPolicy(['if'], ['escape'], [], [], []);
        });

        try {
            $policy->checkSecurity(['if'], [], []);
            self::fail('Expected first call to throw');
        } catch (\RuntimeException $e) {
            self::assertSame('transient', $e->getMessage());
        }

        // Second call must retry factory rather than failing closed on an empty policy.
        $policy->checkSecurity(['if'], ['escape'], []);
        self::assertSame(2, $attempts);
    }

    public function testPluginGetPriorityWorksWhenSubclassOverwritesConfigWithArray(): void
    {
        $grav = \Grav\Common\Grav::instance();
        $plugin = new class('test-array-config', $grav) extends \Grav\Common\Plugin {
            public function enableWithArrayConfig(): void
            {
                // Some plugins (e.g. relatedpages) overwrite $this->config with a plain array.
                $this->config = ['enabled' => true];
                $this->enable(['onTestArrayConfigPriority' => ['onTestHandler', 10]]);
            }

            public function onTestHandler(): void
            {
            }
        };

        $plugin->enableWithArrayConfig();
        $listeners = $grav['events']->getListeners('onTestArrayConfigPriority');
        self::assertNotEmpty($listeners);
        $grav['events']->removeListener('onTestArrayConfigPriority', [$plugin, 'onTestHandler']);
    }
}
