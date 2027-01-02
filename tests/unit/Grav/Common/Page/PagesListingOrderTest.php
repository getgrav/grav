<?php

use Grav\Common\Filesystem\Folder;
use Grav\Common\Page\Pages;

/**
 * File systems list a folder in different orders. The pages scan sorts it, because the order decides which
 * page has a route two pages claim, and the order of a taxonomy collection where the sort value is the same.
 */
class PagesListingOrderTest extends \PHPUnit\Framework\TestCase
{
    /** @var string */
    private $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/grav-listing-order-' . bin2hex(random_bytes(4));
        Folder::create($this->root);
    }

    protected function tearDown(): void
    {
        Folder::delete($this->root);
    }

    public function testFoldersAreListedByName(): void
    {
        self::assertSame(
            ['01.home', '2.about', '10.news', '2023', '2024', 'alpha', 'Beta', 'default.md', 'zeta', '_hero'],
            $this->listing(true)
        );
    }

    public function testTheOrderOfTheFileSystemIsKeptWhenSortingIsOff(): void
    {
        $listing = $this->listing(false);

        $expected = [];
        foreach (new FilesystemIterator($this->root) as $file) {
            $expected[] = $file->getFilename();
        }
        self::assertSame($expected, $listing);
    }

    private function listing(bool $sorted): array
    {
        foreach (['zeta', '10.news', '2024', '01.home', 'Beta', '2.about', '_hero', 'alpha', '2023'] as $name) {
            Folder::create("{$this->root}/{$name}");
        }
        touch("{$this->root}/default.md");

        $pages = (new ReflectionClass(Pages::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($pages, 'sorted_scan'))->setValue($pages, $sorted);
        $reused = false;
        $entries = (new ReflectionMethod($pages, 'listFolder'))->invokeArgs($pages, [$this->root, filemtime($this->root), &$reused]);

        return array_map('strval', array_keys($entries));
    }
}
