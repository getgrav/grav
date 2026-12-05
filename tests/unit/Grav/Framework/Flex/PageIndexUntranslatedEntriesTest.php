<?php

use Codeception\Util\Fixtures;
use Grav\Common\Filesystem\Folder;
use Grav\Framework\Flex\FlexDirectory;

/**
 * withTranslated() keeps a page that has no file in the requested languages, with its
 * untranslated storage key, so listings such as Admin2's page list still show it.
 */
class PageIndexUntranslatedEntriesTest extends \PHPUnit\Framework\TestCase
{
    /** @var string */
    protected $folder;

    protected function setUp(): void
    {
        parent::setUp();

        // Languages of the test site are en (default), fr and vi.
        $grav = Fixtures::get('grav');
        $grav();

        $this->folder = 'tmp/flex-untranslated-entries-' . uniqid('', false);
        $files = ['handbook/default.md' => 'English', 'handbook/default.fr.md' => 'Français', 'french-only/default.fr.md' => 'Seulement'];
        foreach ($files as $file => $title) {
            $path = GRAV_ROOT . "/{$this->folder}/{$file}";
            @mkdir(dirname($path), 0777, true);
            file_put_contents($path, "---\ntitle: {$title}\n---\nbody");
        }
    }

    protected function tearDown(): void
    {
        Folder::delete(GRAV_ROOT . '/' . $this->folder);
        parent::tearDown();
    }

    /**
     * @dataProvider providerLanguages
     */
    public function testEveryPageStaysListed(string $language, bool $fallback, string $handbook, string $frenchOnly): void
    {
        $entries = $this->directory()->getIndex()->withTranslated($language, $fallback)->getIndexMap();

        self::assertSame($handbook, $entries['handbook']['storage_key'] ?? null);
        self::assertSame($frenchOnly, $entries['french-only']['storage_key'] ?? null);
    }

    public static function providerLanguages(): array
    {
        return [
            'translated' => ['fr', true, 'handbook|default.fr', 'french-only|default.fr'],
            'default language' => ['en', true, 'handbook|default.', 'french-only'],
            'no fallback' => ['vi', false, 'handbook', 'french-only'],
        ];
    }

    private function directory(): FlexDirectory
    {
        return new FlexDirectory('pages', 'blueprints://flex/pages.yaml', [
            'enabled' => true,
            'data' => ['storage' => ['options' => ['folder' => $this->folder, 'indexed' => false]]],
            'object' => ['cache' => ['index' => ['enabled' => false], 'object' => ['enabled' => false], 'render' => ['enabled' => false]]],
        ]);
    }
}
