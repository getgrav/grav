<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Common\Page\Collection;

/**
 * `page.collection.random(3)` is asked for at most three pages. A blog without posts, or a filter that leaves
 * nothing, has none to give, and array_rand() throws a ValueError on an empty array.
 */
class CollectionRandomTest extends \PHPUnit\Framework\TestCase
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

    public function testEmptyCollectionStaysEmpty(): void
    {
        self::assertSame([], $this->collection([])->random()->toArray());
        self::assertSame([], $this->collection([])->random(3)->toArray());
    }

    public function testNoPagesAskedFor(): void
    {
        self::assertSame([], $this->collection(['/a', '/b'])->random(0)->toArray());
    }

    public function testNeverMorePagesThanThereAre(): void
    {
        self::assertCount(1, $this->collection(['/a', '/b', '/c'])->random());
        self::assertCount(2, $this->collection(['/a', '/b', '/c'])->random(2));
        self::assertSame(['/a', '/b'], array_keys($this->collection(['/a', '/b'])->random(3)->toArray()));
    }
}
