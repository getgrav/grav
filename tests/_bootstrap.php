<?php
namespace Grav;

use Codeception\Util\Fixtures;
use Faker\Factory;
use Grav\Common\Grav;

ini_set('error_log', __DIR__ . '/error.log');

$grav = function () {
    Grav::resetInstance();
    $grav = Grav::instance();
    $grav['config']->init();

    // An in-memory cache, new for each Grav instance. With the default `auto` driver the tests stored page media in
    // cache/grav/ of the checkout, where it outlived the run: a media collection saved while a test had
    // `system.images.cls.auto_sizes` on came back in later runs whenever its page key matched again, and images in
    // ParsedownTest got a width and height. Values are stored serialized, as a real driver does. Tests that need a
    // real driver set `system.cache.driver` and initialise the cache again.
    (\Closure::bind(function () {
        $this->adapter = new \Symfony\Component\Cache\Adapter\ArrayAdapter(0, true);
        $this->driver = $this->getCacheDriver($this->adapter);
        $this->simpleCache = null;
        $this->shared_driver = $this->getCacheDriver(new \Symfony\Component\Cache\Adapter\ArrayAdapter(0, true));
        $this->driver_name = 'array';
    }, $grav['cache'], \Grav\Common\Cache::class))();

    // This must be set first before the other init
    $grav['config']->set('system.languages.supported', ['en', 'fr', 'vi']);
    $grav['config']->set('system.languages.default_lang', 'en');

    foreach (array_keys($grav['setup']->getStreams()) as $stream) {
        @stream_wrapper_unregister($stream);
    }

    $grav['streams'];

    $grav['uri']->init();
    $grav['debugger']->init();
    $grav['assets']->init();

    $grav['config']->set('system.cache.enabled', false);
    $grav['locator']->addPath('tests', '', 'tests', false);

    return $grav;
};

Fixtures::add('grav', $grav);
