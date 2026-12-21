<?php

use Grav\Common\File\CompiledMarkdownFile;
use RocketTheme\Toolbox\File\YamlFile;

/**
 * With `system.pages.frontmatter.native_yaml` on, libyaml (YAML 1.1) reads plain `y`, `n`, `yes`, `no`,
 * `on` and `off` keys as booleans, so `y: 20` came back as `1: 20` and was saved that way. A frontmatter
 * with such a key is parsed by Symfony, the same as configuration files (#4475).
 *
 * Needs the yaml extension: without it the frontmatter is always parsed by Symfony. The key check itself
 * is covered by YamlFormatterTest.
 */
class CompiledMarkdownFileNativeYamlTest extends \PHPUnit\Framework\TestCase
{
    /** @var array */
    protected $globals;

    /** @var string[] */
    protected $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!function_exists('yaml_parse')) {
            self::markTestSkipped('The yaml extension is not loaded.');
        }

        $this->globals = YamlFile::globalSettings();
        YamlFile::globalSettings(['native' => true] + $this->globals);
        CompiledMarkdownFile::$nativeYaml = true;
    }

    protected function tearDown(): void
    {
        if ($this->globals !== null) {
            YamlFile::globalSettings($this->globals);
        }
        CompiledMarkdownFile::$nativeYaml = false;
        foreach ($this->files as $filename) {
            @unlink($filename);
        }
        parent::tearDown();
    }

    protected function createFile(string $contents): string
    {
        $filename = sys_get_temp_dir() . '/grav-md-native-' . bin2hex(random_bytes(6)) . '.md';
        file_put_contents($filename, $contents);
        $this->files[] = $filename;

        return $filename;
    }

    public function testBooleanLikeKeysStayText(): void
    {
        $file = CompiledMarkdownFile::instance($this->createFile("---\ntitle: Keys\npoint:\n  x: 10\n  y: 20\n  n: 30\n---\n\nBody\n"));
        try {
            self::assertSame(['x' => 10, 'y' => 20, 'n' => 30], $file->header()['point']);
        } finally {
            $file->free();
        }
    }

    public function testSavingKeepsTheKeys(): void
    {
        $filename = $this->createFile("---\ntitle: Keys\npublished: false\npoint:\n  x: 10\n  y: 20\n  n: 30\n---\n\nBody\n");

        $file = CompiledMarkdownFile::instance($filename);
        $header = $file->header();
        $header['published'] = true;
        $file->header($header);
        $file->save();
        $file->free();

        // A new filename reads the saved text without any cached copy.
        $copy = $this->createFile((string)file_get_contents($filename));
        $file = CompiledMarkdownFile::instance($copy);
        try {
            self::assertTrue($file->header()['published']);
            self::assertSame(['x' => 10, 'y' => 20, 'n' => 30], $file->header()['point']);
        } finally {
            $file->free();
        }
    }

    public function testBooleanLikeKeysStayTextDuringScan(): void
    {
        $filename = $this->createFile("---\ntitle: Keys\npoint:\n  y: 20\n  NO: 30\n---\n\nBody\n");

        self::assertTrue(CompiledMarkdownFile::beginScan());
        try {
            $file = CompiledMarkdownFile::instance($filename);
            self::assertSame(['y' => 20, 'NO' => 30], $file->header()['point']);
            $file->free();
        } finally {
            CompiledMarkdownFile::endScan();
        }
    }

    public function testOtherFrontmatterStillUsesLibyaml(): void
    {
        // libyaml reads the value `no` as false, Symfony as the text "no".
        $file = CompiledMarkdownFile::instance($this->createFile("---\ntitle: Control\noption: no\n---\n\nBody\n"));
        try {
            self::assertFalse($file->header()['option']);
        } finally {
            $file->free();
        }
    }
}
