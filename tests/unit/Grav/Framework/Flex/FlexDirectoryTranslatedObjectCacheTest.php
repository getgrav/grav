<?php

use Codeception\Util\Fixtures;
use Grav\Common\Filesystem\Folder;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

/**
 * A page loaded in a language has a translated storage key (`folder|template.lang`). The object cache
 * check looked that key up in the storage_key index, which only knows the folder, so every translated
 * page was dropped as stale and read from disk again on each request (getgrav/grav#4442).
 */
class FlexDirectoryTranslatedObjectCacheTest extends \PHPUnit\Framework\TestCase
{
    /** @var string */
    protected $folder;

    /** @var Psr16Cache */
    protected $objectCache;

    protected function setUp(): void
    {
        parent::setUp();

        // Languages of the test site are en (default), fr and vi.
        $grav = Fixtures::get('grav');
        $grav();

        $this->folder = 'tmp/flex-translated-object-cache-' . uniqid('', false);
        mkdir(GRAV_ROOT . "/{$this->folder}/handbook", 0777, true);
        foreach (['default.md' => 'English', 'default.fr.md' => 'Français'] as $file => $title) {
            file_put_contents(GRAV_ROOT . "/{$this->folder}/handbook/{$file}", "---\ntitle: {$title}\n---\nbody");
        }

        // One cache for every directory below: each directory is a new request.
        $this->objectCache = new Psr16Cache(new ArrayAdapter(0, true));
    }

    protected function tearDown(): void
    {
        Folder::delete(GRAV_ROOT . '/' . $this->folder);
        parent::tearDown();
    }

    /**
     * @dataProvider providerLanguages
     */
    public function testTranslatedObjectIsServedFromTheCache(?string $language, string $storageKey, string $title): void
    {
        $entries = $this->entries($this->directory(), $language);
        self::assertSame($storageKey, $entries['handbook']['storage_key']);

        // First request reads the file and stores the object.
        $this->directory()->loadObjects($entries);

        // Second request finds it in the cache.
        $cached = $this->directory()->cachedObjects([$storageKey]);
        self::assertArrayHasKey($storageKey, $cached, 'the cached object is not dropped as stale');
        self::assertNotNull($cached[$storageKey]);
        // The cache holds the object, or the row the storage read.
        $value = $cached[$storageKey];
        $header = $value instanceof FlexObjectInterface ? (array)$value->getProperty('header') : ($value['header'] ?? []);
        self::assertSame($title, $header['title'] ?? null, 'the cached object is the file for the language');
    }

    /**
     * @dataProvider providerLanguages
     */
    public function testTranslatedObjectIsDroppedWhenAFileChanges(?string $language, string $storageKey): void
    {
        $entries = $this->entries($this->directory(), $language);
        $this->directory()->loadObjects($entries);

        foreach (['default.md', 'default.fr.md'] as $file) {
            $path = GRAV_ROOT . "/{$this->folder}/handbook/{$file}";
            touch($path, filemtime($path) + 10);
            clearstatcache();

            $cached = $this->directory()->cachedObjects([$storageKey]);
            self::assertNull($cached[$storageKey] ?? null, "the cached object is stale after {$file} changed");

            // Store the object again for the next file.
            $this->directory()->loadObjects($this->entries($this->directory(), $language));
        }
    }

    public static function providerLanguages(): array
    {
        return [
            'no language' => [null, 'handbook', 'English'],
            'translation' => ['fr', 'handbook|default.fr', 'Français'],
            'default language' => ['en', 'handbook|default.', 'English'],
            'fallback' => ['vi', 'handbook|default.', 'English'],
        ];
    }

    private function entries(FlexDirectory $directory, ?string $language): array
    {
        $index = $directory->getIndex();
        if ($language !== null) {
            $index = $index->withTranslated($language, true);
        }

        return $index->getIndexMap();
    }

    private function directory(): FlexDirectory
    {
        $directory = new class('pages', 'blueprints://flex/pages.yaml', [
            'enabled' => true,
            'data' => ['storage' => ['options' => ['folder' => $this->folder, 'indexed' => false]]],
            'object' => ['cache' => ['index' => ['enabled' => false], 'object' => ['enabled' => true], 'render' => ['enabled' => false]]],
        ]) extends FlexDirectory {
            public function useObjectCache($cache): void
            {
                $this->cache['object'] = $cache;
            }

            public function cachedObjects(array $fetch): array
            {
                return $this->loadCachedObjects($fetch);
            }
        };
        $directory->useObjectCache($this->objectCache);

        return $directory;
    }
}
