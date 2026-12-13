<?php

use Grav\Common\Data\Validation;

/**
 * Text which is saved as a list. The spaces around the items are not a part of them, also before
 * the first and after the last one.
 */
class ValidationListFilterTest extends \PHPUnit\Framework\TestCase
{
    public function testCommaListItemsHaveNoSpacesAround(): void
    {
        $field = ['type' => 'commalist'];

        self::assertSame(['blue', 'light green', 'red'], Validation::filter(' blue, light green ,red ', $field));
        self::assertSame(['blue'], Validation::filter("blue\n", $field));
        self::assertSame([], Validation::filter(' , ', $field));
        self::assertSame([' kept '], Validation::filter([' kept '], $field));
    }

    public function testLinesHaveNoSpacesAround(): void
    {
        $field = ['type' => 'lines'];

        self::assertSame(['/one', '/two words'], Validation::filter("  /one \r\n\r\n  /two words \n ", $field));
    }
}
