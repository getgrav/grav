<?php

use Codeception\Util\Fixtures;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Each Grav instance a test gets has its own empty cache, turned off unless the test turns it on. Cached page media
 * used to outlive the run in cache/grav/ of the checkout and come back in later runs, with the image settings of
 * whichever test stored it.
 */
class TestCacheIsolationTest extends \PHPUnit\Framework\TestCase
{
    public function testTheCacheStartsTurnedOffAndInMemory(): void
    {
        $grav = (Fixtures::get('grav'))();
        $cache = $grav['cache'];

        self::assertFalse($cache->getEnabled());
        self::assertSame('array', $cache->getDriverName(), 'tests never write the cache to the checkout');
        self::assertInstanceOf(ArrayAdapter::class, $cache->getCacheAdapter('flex-objects-probe', 60), 'Flex caches stay in memory too');
    }

    public function testCachedValuesDoNotOutliveTheGravInstance(): void
    {
        $grav = Fixtures::get('grav');

        $first = $grav();
        $first['cache']->setEnabled(true);
        $first['cache']->getSimpleCache()->set('isolation-probe', 'stored');
        $first['cache']->save('isolation-probe', 'stored');
        self::assertSame('stored', $first['cache']->getSimpleCache()->get('isolation-probe'));
        self::assertSame('stored', $first['cache']->fetch('isolation-probe'));

        $second = $grav();
        $second['cache']->setEnabled(true);
        self::assertNull($second['cache']->getSimpleCache()->get('isolation-probe'));
        self::assertFalse($second['cache']->fetch('isolation-probe'));
    }
}
