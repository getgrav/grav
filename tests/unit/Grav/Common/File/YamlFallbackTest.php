<?php

use Codeception\Util\Fixtures;
use Grav\Common\Data\Blueprint;
use Grav\Common\File\CompiledYamlFile;
use Grav\Common\File\YamlFallback;
use Grav\Common\Grav;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use RocketTheme\Toolbox\File\YamlFile;

/**
 * Once configuration has loaded, Grav reads YAML with the strict parser. A plugin or theme file
 * that only the compatibility parser accepts used to load because it was first read while
 * configuration was loading; since 2.2.43 it failed, and a theme with such a blueprints.yaml
 * dropped out of the admin. It now loads with the compatibility parser, is logged once and is
 * listed for the admin (#4460).
 */
class YamlFallbackTest extends \PHPUnit\Framework\TestCase
{
    private const BLUEPRINT = "name: Fluid\nform:\n  fields:\n    layout_fluid:\n      type: toggle\n      help: Turn it on with `body_classes: layout-fluid`.\n";

    /** @var Grav */
    private $grav;

    /** @var TestHandler */
    private $logHandler;

    /** @var string */
    private $dir;

    /** @var array */
    private $yamlSettings;

    /** @var string|null */
    private $savedList;

    /** @var string[] */
    private $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $grav = Fixtures::get('grav');
        $this->grav = $grav();

        $this->logHandler = new TestHandler();
        $this->grav['log']->pushHandler($this->logHandler);

        $this->dir = sys_get_temp_dir() . '/grav-yaml-fallback-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/themes/fluid', 0777, true);

        $list = CACHE_DIR . YamlFallback::CACHE_FILE;
        $this->savedList = is_file($list) ? (string)file_get_contents($list) : null;
        @unlink($list);

        // Strict YAML, as after configuration has loaded with the default system.strict_mode.yaml_compat: false.
        $this->yamlSettings = YamlFile::globalSettings();
        YamlFile::globalSettings(['compat' => false, 'native' => true]);
    }

    protected function tearDown(): void
    {
        YamlFile::globalSettings($this->yamlSettings);
        $this->grav['log']->popHandler();

        foreach ($this->files as $file) {
            @unlink(CACHE_DIR . 'compiled/files/' . md5($file) . '.yaml.php');
            @unlink($file);
        }
        @rmdir($this->dir . '/themes/fluid');
        @rmdir($this->dir . '/themes');
        @rmdir($this->dir);

        $list = CACHE_DIR . YamlFallback::CACHE_FILE;
        if ($this->savedList !== null) {
            file_put_contents($list, $this->savedList);
        } else {
            @unlink($list);
        }

        parent::tearDown();
    }

    public function testThemeBlueprintWithColonInPlainScalarLoadsAndIsListed(): void
    {
        $file = $this->write('themes/fluid/blueprints.yaml', self::BLUEPRINT);

        $blueprint = (new Blueprint($file))->load();

        self::assertSame('Turn it on with `body_classes: layout-fluid`.', $blueprint->get('form/fields/layout_fluid/help'));
        $listed = YamlFallback::files();
        self::assertCount(1, $listed);
        self::assertSame($file, $listed[0]['file']);
        self::assertSame(6, $listed[0]['line']);
        self::assertStringContainsString('colon', $listed[0]['error']);
        self::assertCount(1, $this->warnings());
        self::assertStringContainsString($file . ' line 6', $this->warnings()[0]);
    }

    public function testFileIsLoggedOnceAndNotAgainWhileItIsUnchanged(): void
    {
        $file = $this->write('themes/fluid/fluid.yaml', "enabled: true\nnote: see: here\n");

        self::assertSame(['enabled' => true, 'note' => 'see: here'], $this->read($file));
        self::assertSame(['enabled' => true, 'note' => 'see: here'], $this->read($file));
        // A later request that parses the file again, after its compiled copy is gone.
        $this->resetRecorded();
        @unlink(CACHE_DIR . 'compiled/files/' . md5($file) . '.yaml.php');
        self::assertSame(['enabled' => true, 'note' => 'see: here'], $this->read($file));

        self::assertCount(1, $this->warnings());
        self::assertCount(1, YamlFallback::files());
    }

    public function testFileThatParsesStrictlyIsNotListed(): void
    {
        $file = $this->write('themes/fluid/fluid.yaml', "enabled: true\nnote: 'see: here'\n");

        self::assertSame(['enabled' => true, 'note' => 'see: here'], $this->read($file));
        self::assertSame([], YamlFallback::files());
        self::assertSame([], $this->warnings());
    }

    public function testFixedFileDropsOffTheList(): void
    {
        $file = $this->write('themes/fluid/fluid.yaml', "note: see: here\n");
        $this->read($file);
        self::assertCount(1, YamlFallback::files());

        file_put_contents($file, "note: 'see: here, fixed'\n");
        self::assertSame([], YamlFallback::files());
    }

    public function testFileBothParsersRejectStillFails(): void
    {
        $file = $this->write('themes/fluid/fluid.yaml', "items: [one, two\n");

        try {
            $this->read($file);
            self::fail('Expected the file to fail to load.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Failed to read', $e->getMessage());
        }
        self::assertSame([], YamlFallback::files());
        self::assertSame([], $this->warnings());
    }

    public function testCompatModeIsLeftAsItWas(): void
    {
        YamlFile::globalSettings(['compat' => true, 'native' => true]);
        $file = $this->write('themes/fluid/fluid.yaml', "note: see: here\n");

        self::assertSame(['note' => 'see: here'], $this->read($file));
        self::assertSame([], YamlFallback::files());
    }

    public function testUncompiledYamlFileReadsFallBackToo(): void
    {
        $file = $this->write('themes/fluid/fr.yaml', "PLUGIN_FLUID:\n  HELP: Use `a: b`.\n");

        $yaml = YamlFile::instance($file);
        self::assertSame(['PLUGIN_FLUID' => ['HELP' => 'Use `a: b`.']], YamlFallback::content($yaml));
        $yaml->free();
        self::assertCount(1, YamlFallback::files());
    }

    private function write(string $name, string $content): string
    {
        $file = $this->dir . '/' . $name;
        file_put_contents($file, $content);
        $this->files[] = $file;

        return $file;
    }

    private function read(string $file): array
    {
        $yaml = CompiledYamlFile::instance($file);
        try {
            return (array)$yaml->content();
        } finally {
            $yaml->free();
        }
    }

    /**
     * @return string[]
     */
    private function warnings(): array
    {
        $messages = [];
        foreach ($this->logHandler->getRecords() as $record) {
            $message = is_array($record) ? $record['message'] : $record->message;
            $level = is_array($record) ? $record['level'] : $record->level;
            $isWarning = $level instanceof Level ? $level === Level::Warning : $level === 300;
            if ($isWarning && str_starts_with($message, 'YAML: ')) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    private function resetRecorded(): void
    {
        $property = new \ReflectionProperty(YamlFallback::class, 'recorded');
        $property->setValue(null, []);
    }
}
