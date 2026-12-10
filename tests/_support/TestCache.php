<?php

use Grav\Common\Cache;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The cache every test's Grav instance gets: in memory, and new for each instance.
 *
 * With the default `auto` driver the tests stored page media in cache/grav/ of the checkout, where it outlived the
 * run: a media collection saved while a test had `system.images.cls.auto_sizes` on came back in later runs whenever
 * its page key matched again, and images in ParsedownTest got a width and height. Flex directories with their own
 * cache turned on wrote there too.
 *
 * Every adapter is in memory while the driver is `auto` (or `array`), including the ones Flex asks for, and values
 * are stored serialized as a real driver does. A test that sets `system.cache.driver` to a real driver and
 * initialises the cache again gets that driver.
 */
class TestCache extends Cache
{
    public function getCacheAdapter(?string $namespace = null, ?int $defaultLifetime = null): AdapterInterface
    {
        if (in_array($this->driver_setting ?? 'auto', ['auto', 'array'], true)) {
            $this->driver_name = 'array';

            return new ArrayAdapter($defaultLifetime ?? 0, true);
        }

        return parent::getCacheAdapter($namespace, $defaultLifetime);
    }
}
