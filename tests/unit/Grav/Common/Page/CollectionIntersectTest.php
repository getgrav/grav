<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Common\Page\Collection;

/**
 * The intersection of two collections has the pages which are in both of them. Pages in different folders
 * can have the same slug, e.g. `blog/intro` and `docs/intro`, and are different pages.
 */
class CollectionIntersectTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav */
    protected $grav;

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();
    }

    protected function collection(array $paths): Collection
    {
        $collection = new Collection([], [], $this->grav['pages']);
        foreach ($paths as $path) {
            $collection->add($path, basename($path));
        }

        return $collection;
    }

    public function testPagesWithTheSameSlugInOtherFoldersAreLeftOut(): void
    {
        $blog = $this->collection(['/blog/intro', '/blog/news', '/shared/about']);
        $docs = $this->collection(['/docs/intro', '/shared/about', '/docs/install']);

        self::assertSame(['/shared/about'], array_keys($blog->intersect($docs)->toArray()));
    }

    public function testOrderOfTheFirstCollectionIsKept(): void
    {
        $first = $this->collection(['/c', '/a', '/b']);
        $second = $this->collection(['/a', '/b', '/c', '/d']);

        self::assertSame(['/c', '/a', '/b'], array_keys($first->intersect($second)->toArray()));
    }

    public function testCollectionsWithoutCommonPages(): void
    {
        self::assertSame([], $this->collection(['/a/x'])->intersect($this->collection(['/b/x']))->toArray());
        self::assertSame([], $this->collection([])->intersect($this->collection(['/a']))->toArray());
    }

    public function testTwigArrayIntersectLeavesTheFirstCollectionAsItWas(): void
    {
        $first = $this->collection(['/a', '/b']);
        $result = (new \Grav\Common\Twig\Extension\GravExtension())->arrayIntersectFunc($first, $this->collection(['/b']));

        self::assertSame(['/b'], array_keys($result));
        self::assertSame(['/a', '/b'], array_keys($first->toArray()));
    }
}
