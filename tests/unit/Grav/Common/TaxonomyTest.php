<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Common\Taxonomy;

/**
 * Class TaxonomyTest
 */
class TaxonomyTest extends \Codeception\Test\Unit
{
    /** @var Grav */
    protected $grav;

    protected function _before(): void
    {
        $grav = Fixtures::get('grav');
        $this->grav = $grav();
    }

    public function testTaxonomySetterStoresArrays(): void
    {
        $taxonomy = new Taxonomy($this->grav);

        $this->assertSame(['tag' => ['a' => ['page' => []]]], $taxonomy->taxonomy(['tag' => ['a' => ['page' => []]]]));
    }

    public function testTaxonomySetterIgnoresNonArrays(): void
    {
        $taxonomy = new Taxonomy($this->grav);
        $map = ['tag' => ['a' => ['page' => []]]];
        $taxonomy->taxonomy($map);

        $this->assertSame($map, $taxonomy->taxonomy(new \ArrayObject(['config' => ['x' => ['secret' => []]]])));
        $this->assertSame($map, $taxonomy->taxonomy($this->grav));
        $this->assertSame($map, $taxonomy->taxonomy('string'));
        $this->assertCount(0, $taxonomy->findTaxonomy(['config' => ['x']]));
    }
    public function testEachPageKeepsItsOwnSlugInTheMap(): void
    {
        $this->grav['config']->set('site.taxonomies', ['category', 'tag']);
        $taxonomy = new Taxonomy($this->grav);

        $page = function (string $path, string $slug, array $terms): \Grav\Common\Page\Page {
            $page = new \Grav\Common\Page\Page();
            $page->path($path);
            $page->slug($slug);
            $page->taxonomy($terms);

            return $page;
        };

        $taxonomy->addTaxonomy($page('/p/one', 'one', ['category' => ['news'], 'tag' => ['a', 'b']]));
        $taxonomy->addTaxonomy($page('/p/two', 'two', ['category' => ['news'], 'tag' => ['b']]));
        $taxonomy->addTaxonomy($page('/p/three', 'one', ['tag' => ['a']]));

        $this->assertSame([
            'category' => ['news' => ['/p/one' => ['slug' => 'one'], '/p/two' => ['slug' => 'two']]],
            'tag' => [
                'a' => ['/p/one' => ['slug' => 'one'], '/p/three' => ['slug' => 'one']],
                'b' => ['/p/one' => ['slug' => 'one'], '/p/two' => ['slug' => 'two']],
            ],
        ], $taxonomy->taxonomy());
    }
}
