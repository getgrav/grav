<?php

use Codeception\Util\Fixtures;
use Grav\Common\Data\Blueprint;
use Grav\Common\Grav;
use Grav\Common\Page\Pages;

/**
 * Class BlueprintFileProvenanceTest
 *
 * A blueprint file may use `data-*@`, `config-*@` and `flex-*@` directives only when it is a
 * `.yaml` file in a blueprint, plugin or theme folder. A file anywhere else still loads, without
 * them, and Pages::blueprints() reads a page type that is a path or stream URI as `default`.
 */
class BlueprintFileProvenanceTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav */
    protected $grav;

    /** @var string A folder on the `blueprints://` stream. */
    protected $blueprints;

    /** @var string A folder on the `page://` stream. */
    protected $media;

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();

        $dir = sys_get_temp_dir() . '/grav-bp-file-' . bin2hex(random_bytes(6));
        $this->blueprints = $dir . '/blueprints';
        $this->media = $dir . '/pages';
        mkdir($this->blueprints, 0775, true);
        mkdir($this->media, 0775, true);

        $this->grav['locator']->addPath('blueprints', '', $this->blueprints);
        $this->grav['locator']->addPath('page', '', $this->media);
    }

    protected function tearDown(): void
    {
        foreach ([$this->blueprints, $this->media] as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
        @rmdir(dirname($this->media));
        parent::tearDown();
    }

    public function testLoad_FileInBlueprintFolderKeepsItsProviders(): void
    {
        $blueprint = $this->load($this->write($this->blueprints . '/probe.yaml', $this->field('data-default@')));

        self::assertSame('PROVIDER RAN', $blueprint->get('form/fields/note/default'));
    }

    /**
     * @dataProvider providerDirective
     */
    public function testLoad_FileElsewhereHasNoProviders(string $directive): void
    {
        $blueprint = $this->load($this->write($this->media . '/probe.yaml', $this->field($directive)));

        self::assertSame('text', $blueprint->get('form/fields/note/type'), 'The file itself still loads');
        self::assertNull($blueprint->get('form/fields/note/default'));
        self::assertNull($blueprint->schema()->getProperty('note')['default'] ?? null);
    }

    public static function providerDirective(): array
    {
        return [['data-default@'], ['@data-default'], ['@data-default@'], ['data-default@2'], ['DATA-default@']];
    }

    public function testLoad_FileElsewhereHasNoConfigDirectives(): void
    {
        $yaml = "form:\n  fields:\n    note:\n      type: text\n      config-default@: system.absolute_urls\n";

        self::assertFalse($this->load($this->write($this->blueprints . '/probe.yaml', $yaml))->get('form/fields/note/default'));
        self::assertNull($this->load($this->write($this->media . '/probe.yaml', $yaml))->get('form/fields/note/default'));
    }

    public function testLoad_FileElsewhereHasNoResolvedDataTable(): void
    {
        $yaml = "form:\n  fields:\n    note:\n      type: text\n      data:\n        default: { action: data, params: ['strtoupper', 'provider ran'] }\n";
        $blueprint = $this->load($this->write($this->media . '/probe.yaml', $yaml));

        self::assertNull($blueprint->schema()->getProperty('note')['default'] ?? null);
    }

    public function testLoad_ImportedFileElsewhereHasNoProviders(): void
    {
        $this->write($this->media . '/import.yaml', $this->field('data-default@'));
        $yaml = "form:\n  fields:\n    import@: '{$this->media}/import.yaml:form/fields'\n";
        $blueprint = $this->load($this->write($this->blueprints . '/parent.yaml', $yaml));

        self::assertSame('text', $blueprint->get('form/fields/note/type'));
        self::assertNull($blueprint->get('form/fields/note/default'));
    }

    public function testLoad_NonYamlFileInBlueprintFolderHasNoProviders(): void
    {
        $blueprint = $this->load($this->write($this->blueprints . '/probe.txt', $this->field('data-default@')));

        self::assertNull($blueprint->get('form/fields/note/default'));
    }

    /**
     * @dataProvider providerType
     */
    public function testPagesBlueprints_TypeIsNotAFile(string $type): void
    {
        $this->write($this->media . '/blueprint.txt', $this->field('data-default@'));

        /** @var Pages $pages */
        $pages = $this->grav['pages'];
        $blueprint = $pages->blueprints(sprintf($type, $this->media));

        self::assertNull($blueprint->get('form/fields/note'));
        self::assertSame($pages->blueprints('default')->get('title'), $blueprint->get('title'));
    }

    public static function providerType(): array
    {
        return ['path' => ['%s/blueprint.txt'], 'stream' => ['page://blueprint.txt']];
    }

    private function field(string $directive): string
    {
        return "title: Probe\nform:\n  fields:\n    note:\n      type: text\n      '{$directive}': ['strtoupper::', 'provider ran']\n";
    }

    private function write(string $path, string $yaml): string
    {
        file_put_contents($path, $yaml);

        return $path;
    }

    private function load(string $filename): Blueprint
    {
        $blueprint = new Blueprint($filename);
        $blueprint->load()->init();

        return $blueprint;
    }
}
