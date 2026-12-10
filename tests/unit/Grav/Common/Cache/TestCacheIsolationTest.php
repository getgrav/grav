<?php

use Codeception\Util\Fixtures;

/**
 * Each Grav instance a test gets has its own empty cache. Cached page media used to outlive the run in cache/grav/
 * of the checkout and come back in later runs, with the image settings of whichever test stored it.
 */
class TestCacheIsolationTest extends \PHPUnit\Framework\TestCase
{
    public function testCachedValuesDoNotOutliveTheGravInstance(): void
    {
        $grav = Fixtures::get('grav');

        $first = $grav();
        self::assertSame('array', $first['cache']->getDriverName(), 'tests never write the cache to the checkout');
        $first['cache']->getSimpleCache()->set('isolation-probe', 'stored');
        $first['cache']->save('isolation-probe', 'stored');
        self::assertSame('stored', $first['cache']->getSimpleCache()->get('isolation-probe'));

        $second = $grav();
        self::assertNull($second['cache']->getSimpleCache()->get('isolation-probe'));
        self::assertFalse($second['cache']->fetch('isolation-probe'));
    }
}
