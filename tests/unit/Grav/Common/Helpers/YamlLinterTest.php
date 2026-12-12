<?php

use Codeception\Util\Fixtures;
use Grav\Common\Helpers\YamlLinter;

/**
 * yamllinter checks the YAML files plugins and themes ship with, which Grav reads with the
 * strict parser: a theme whose blueprints.yaml fails to parse is left out of the admin (#4460).
 */
class YamlLinterTest extends \PHPUnit\Framework\TestCase
{
    private const COLON_LINE = 'help: Turn it on for a page with `body_classes: layout-fluid`.';

    /** @var string */
    private $root;

    protected function setUp(): void
    {
        parent::setUp();

        $grav = Fixtures::get('grav');
        $grav();

        $this->root = sys_get_temp_dir() . '/grav-yamllinter-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);

        parent::tearDown();
    }

    public function testReportsThemeBlueprintWithColonInPlainScalar(): void
    {
        $this->write('themes/fluid/blueprints.yaml', "name: Fluid\nform:\n  fields:\n    layout_fluid:\n      type: toggle\n      " . self::COLON_LINE . "\n");
        $this->write('themes/fluid/fluid.yaml', "enabled: true\n");

        $errors = YamlLinter::lintPackages($this->root . '/themes');

        $file = $this->root . '/themes/fluid/blueprints.yaml';
        self::assertSame([$file], array_keys($errors));
        self::assertStringContainsString('at line 6', $errors[$file]);
        // Still an error, but Grav loads it with the lenient parser (YamlFallback).
        self::assertStringContainsString('Grav loads it with the lenient YAML parser', $errors[$file]);
    }

    public function testOnlyMentionsTheLenientParserWhenItReadsTheFile(): void
    {
        $this->write('themes/broken/blueprints.yaml', "name: Broken\nitems: [one, two\n");

        $errors = YamlLinter::lintPackages($this->root . '/themes');

        $file = $this->root . '/themes/broken/blueprints.yaml';
        self::assertSame([$file], array_keys($errors));
        self::assertStringNotContainsString('lenient', $errors[$file]);
    }

    public function testChecksPackageFilesAndSkipsBundledDependencies(): void
    {
        $this->write('plugins/demo/blueprints.yaml', "name: Demo\n");
        $this->write('plugins/demo/demo.yaml', "enabled: true\n" . self::COLON_LINE . "\n");
        $this->write('plugins/demo/languages.yaml', "en:\n  PLUGIN_DEMO:\n    OK: Fine\n");
        $this->write('plugins/demo/languages/fr.yaml', "PLUGIN_DEMO:\n  " . self::COLON_LINE . "\n");
        $this->write('plugins/demo/blueprints/pages/demo.yaml', "form:\n  " . self::COLON_LINE . "\n");
        $this->write('plugins/demo/vendor/acme/fixtures/broken.yaml', self::COLON_LINE . "\n");
        $this->write('plugins/demo/node_modules/pkg/broken.yaml', self::COLON_LINE . "\n");
        $this->write('plugins/.hidden/blueprints.yaml', self::COLON_LINE . "\n");

        $errors = array_keys(YamlLinter::lintPackages($this->root . '/plugins'));
        sort($errors);

        self::assertSame([
            $this->root . '/plugins/demo/blueprints/pages/demo.yaml',
            $this->root . '/plugins/demo/demo.yaml',
            $this->root . '/plugins/demo/languages/fr.yaml',
        ], $errors);
    }

    public function testCompatParserAcceptsWhatTheRuntimeRejects(): void
    {
        $this->write('themes/fluid/blueprints.yaml', "name: Fluid\n" . self::COLON_LINE . "\n");

        self::assertNotEmpty(YamlLinter::lintPackages($this->root . '/themes'));
        self::assertSame([], YamlLinter::lintPackages($this->root . '/themes', null, true));
    }

    public function testMissingFolderHasNoErrors(): void
    {
        self::assertSame([], YamlLinter::lintPackages($this->root . '/nope'));
    }

    private function write(string $path, string $content): void
    {
        $file = $this->root . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        file_put_contents($file, $content);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir) || !str_starts_with($dir, sys_get_temp_dir() . '/grav-yamllinter-')) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
