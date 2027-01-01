<?php

use Codeception\Util\Fixtures;
use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\Uri;
use Grav\Common\Utils;
use Grav\Framework\Uri\UriFactory;

/**
 * Class UriTest
 */
class UriTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav $grav */
    protected $grav;

    /** @var Uri $uri */
    protected $uri;

    /** @var Config $config */
    protected $config;

    protected $tests = [
        '/path' => [
            'scheme' => '',
            'user' => null,
            'password' => null,
            'host' => null,
            'port' => null,
            'path' => '/path',
            'query' => '',
            'fragment' => null,

            'route' => '/path',
            'paths' => ['path'],
            'params' => null,
            'url' => '/path',
            'environment' => 'unknown',
            'basename' => 'path',
            'base' => '',
            'currentPage' => 1,
            'rootUrl' => '',
            'extension' => null,
            'addNonce' => '/path/nonce:{{nonce}}',
        ],
        '//localhost/' => [
            'scheme' => '//',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => null,
            'path' => '/',
            'query' => '',
            'fragment' => null,

            'route' => '/',
            'paths' => [],
            'params' => null,
            'url' => '/',
            'environment' => 'localhost',
            'basename' => '',
            'base' => '//localhost',
            'currentPage' => 1,
            'rootUrl' => '//localhost',
            'extension' => null,
            'addNonce' => '//localhost/nonce:{{nonce}}',
        ],
        'http://localhost/' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/',
            'query' => '',
            'fragment' => null,

            'route' => '/',
            'paths' => [],
            'params' => null,
            'url' => '/',
            'environment' => 'localhost',
            'basename' => '',
            'base' => 'http://localhost',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost',
            'extension' => null,
            'addNonce' => 'http://localhost/nonce:{{nonce}}',
        ],
        'http://127.0.0.1/' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => '127.0.0.1',
            'port' => 80,
            'path' => '/',
            'query' => '',
            'fragment' => null,

            'route' => '/',
            'paths' => [],
            'params' => null,
            'url' => '/',
            'environment' => 'localhost',
            'basename' => '',
            'base' => 'http://127.0.0.1',
            'currentPage' => 1,
            'rootUrl' => 'http://127.0.0.1',
            'extension' => null,
            'addNonce' => 'http://127.0.0.1/nonce:{{nonce}}',
        ],
        'https://localhost/' => [
            'scheme' => 'https://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 443,
            'path' => '/',
            'query' => '',
            'fragment' => null,

            'route' => '/',
            'paths' => [],
            'params' => null,
            'url' => '/',
            'environment' => 'localhost',
            'basename' => '',
            'base' => 'https://localhost',
            'currentPage' => 1,
            'rootUrl' => 'https://localhost',
            'extension' => null,
            'addNonce' => 'https://localhost/nonce:{{nonce}}',
        ],
        'http://localhost:8080/grav/it/ueper' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 8080,
            'path' => '/grav/it/ueper',
            'query' => '',
            'fragment' => null,

            'route' => '/grav/it/ueper',
            'paths' => ['grav', 'it', 'ueper'],
            'params' => null,
            'url' => '/grav/it/ueper',
            'environment' => 'localhost',
            'basename' => 'ueper',
            'base' => 'http://localhost:8080',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost:8080',
            'extension' => null,
            'addNonce' => 'http://localhost:8080/grav/it/ueper/nonce:{{nonce}}',
        ],
        'http://localhost:8080/grav/it/ueper:xxx' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 8080,
            'path' => '/grav/it',
            'query' => '',
            'fragment' => null,

            'route' => '/grav/it',
            'paths' => ['grav', 'it'],
            'params' => '/ueper:xxx',
            'url' => '/grav/it',
            'environment' => 'localhost',
            'basename' => 'it',
            'base' => 'http://localhost:8080',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost:8080',
            'extension' => null,
            'addNonce' => 'http://localhost:8080/grav/it/ueper:xxx/nonce:{{nonce}}',
        ],
        'http://localhost:8080/grav/it/ueper:xxx/page:/test:yyy' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 8080,
            'path' => '/grav/it',
            'query' => '',
            'fragment' => null,

            'route' => '/grav/it',
            'paths' => ['grav', 'it'],
            'params' => '/ueper:xxx/page:/test:yyy',
            'url' => '/grav/it',
            'environment' => 'localhost',
            'basename' => 'it',
            'base' => 'http://localhost:8080',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost:8080',
            'extension' => null,
            'addNonce' => 'http://localhost:8080/grav/it/ueper:xxx/page:/test:yyy/nonce:{{nonce}}',
        ],
        'http://localhost:8080/grav/it/ueper?test=x' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 8080,
            'path' => '/grav/it/ueper',
            'query' => 'test=x',
            'fragment' => null,

            'route' => '/grav/it/ueper',
            'paths' => ['grav', 'it', 'ueper'],
            'params' => null,
            'url' => '/grav/it/ueper',
            'environment' => 'localhost',
            'basename' => 'ueper',
            'base' => 'http://localhost:8080',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost:8080',
            'extension' => null,
            'addNonce' => 'http://localhost:8080/grav/it/ueper/nonce:{{nonce}}?test=x',
        ],
        'http://localhost:80/grav/it/ueper?test=x' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/grav/it/ueper',
            'query' => 'test=x',
            'fragment' => null,

            'route' => '/grav/it/ueper',
            'paths' => ['grav', 'it', 'ueper'],
            'params' => null,
            'url' => '/grav/it/ueper',
            'environment' => 'localhost',
            'basename' => 'ueper',
            'base' => 'http://localhost:80',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost:80',
            'extension' => null,
            'addNonce' => 'http://localhost:80/grav/it/ueper/nonce:{{nonce}}?test=x',
        ],
        'http://localhost/grav/it/ueper?test=x' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/grav/it/ueper',
            'query' => 'test=x',
            'fragment' => null,

            'route' => '/grav/it/ueper',
            'paths' => ['grav', 'it', 'ueper'],
            'params' => null,
            'url' => '/grav/it/ueper',
            'environment' => 'localhost',
            'basename' => 'ueper',
            'base' => 'http://localhost',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost',
            'extension' => null,
            'addNonce' => 'http://localhost/grav/it/ueper/nonce:{{nonce}}?test=x',
        ],
        'http://grav/grav/it/ueper' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'grav',
            'port' => 80,
            'path' => '/grav/it/ueper',
            'query' => '',
            'fragment' => null,

            'route' => '/grav/it/ueper',
            'paths' => ['grav', 'it', 'ueper'],
            'params' => null,
            'url' => '/grav/it/ueper',
            'environment' => 'grav',
            'basename' => 'ueper',
            'base' => 'http://grav',
            'currentPage' => 1,
            'rootUrl' => 'http://grav',
            'extension' => null,
            'addNonce' => 'http://grav/grav/it/ueper/nonce:{{nonce}}',
        ],
        'https://username:password@api.getgrav.com:4040/v1/post/128/page:x/?all=1' => [
            'scheme' => 'https://',
            'user' => 'username',
            'password' => 'password',
            'host' => 'api.getgrav.com',
            'port' => 4040,
            'path' => '/v1/post/128/', // FIXME <-
            'query' => 'all=1',
            'fragment' => null,

            'route' => '/v1/post/128',
            'paths' => ['v1', 'post', '128'],
            'params' => '/page:x',
            'url' => '/v1/post/128',
            'environment' => 'api.getgrav.com',
            'basename' => '128',
            'base' => 'https://api.getgrav.com:4040',
            'currentPage' => 1,
            'rootUrl' => 'https://api.getgrav.com:4040',
            'extension' => null,
            'addNonce' => 'https://username:password@api.getgrav.com:4040/v1/post/128/page:x/nonce:{{nonce}}?all=1',
            'toOriginalString' => 'https://username:password@api.getgrav.com:4040/v1/post/128/page:x?all=1'
        ],
        'https://google.com:443/' => [
            'scheme' => 'https://',
            'user' => null,
            'password' => null,
            'host' => 'google.com',
            'port' => 443,
            'path' => '/',
            'query' => '',
            'fragment' => null,

            'route' => '/',
            'paths' => [],
            'params' => null,
            'url' => '/',
            'environment' => 'google.com',
            'basename' => '',
            'base' => 'https://google.com:443',
            'currentPage' => 1,
            'rootUrl' => 'https://google.com:443',
            'extension' => null,
            'addNonce' => 'https://google.com:443/nonce:{{nonce}}',
        ],
        // Path tests.
        'http://localhost:8080/a/b/c/d' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 8080,
            'path' => '/a/b/c/d',
            'query' => '',
            'fragment' => null,

            'route' => '/a/b/c/d',
            'paths' => ['a', 'b', 'c', 'd'],
            'params' => null,
            'url' => '/a/b/c/d',
            'environment' => 'localhost',
            'basename' => 'd',
            'base' => 'http://localhost:8080',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost:8080',
            'extension' => null,
            'addNonce' => 'http://localhost:8080/a/b/c/d/nonce:{{nonce}}',
        ],
        'http://localhost:8080/a/b/c/d/e/f/a/b/c/d/e/f/a/b/c/d/e/f' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 8080,
            'path' => '/a/b/c/d/e/f/a/b/c/d/e/f/a/b/c/d/e/f',
            'query' => '',
            'fragment' => null,

            'route' => '/a/b/c/d/e/f/a/b/c/d/e/f/a/b/c/d/e/f',
            'paths' => ['a', 'b', 'c', 'd', 'e', 'f', 'a', 'b', 'c', 'd', 'e', 'f', 'a', 'b', 'c', 'd', 'e', 'f'],
            'params' => null,
            'url' => '/a/b/c/d/e/f/a/b/c/d/e/f/a/b/c/d/e/f',
            'environment' => 'localhost',
            'basename' => 'f',
            'base' => 'http://localhost:8080',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost:8080',
            'extension' => null,
            'addNonce' => 'http://localhost:8080/a/b/c/d/e/f/a/b/c/d/e/f/a/b/c/d/e/f/nonce:{{nonce}}',
        ],
        'http://localhost/this is the path/my page' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/this%20is%20the%20path/my%20page',
            'query' => '',
            'fragment' => null,

            'route' => '/this%20is%20the%20path/my%20page',
            'paths' => ['this%20is%20the%20path', 'my%20page'],
            'params' => null,
            'url' => '/this%20is%20the%20path/my%20page',
            'environment' => 'localhost',
            'basename' => 'my%20page',
            'base' => 'http://localhost',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost',
            'extension' => null,
            'addNonce' => 'http://localhost/this%20is%20the%20path/my%20page/nonce:{{nonce}}',
            'toOriginalString' => 'http://localhost/this%20is%20the%20path/my%20page'
        ],
        'http://localhost/pölöpölö/päläpälä' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/p%C3%B6l%C3%B6p%C3%B6l%C3%B6/p%C3%A4l%C3%A4p%C3%A4l%C3%A4',
            'query' => '',
            'fragment' => null,

            'route' => '/p%C3%B6l%C3%B6p%C3%B6l%C3%B6/p%C3%A4l%C3%A4p%C3%A4l%C3%A4',
            'paths' => ['p%C3%B6l%C3%B6p%C3%B6l%C3%B6', 'p%C3%A4l%C3%A4p%C3%A4l%C3%A4'],
            'params' => null,
            'url' => '/p%C3%B6l%C3%B6p%C3%B6l%C3%B6/p%C3%A4l%C3%A4p%C3%A4l%C3%A4',
            'environment' => 'localhost',
            'basename' => 'p%C3%A4l%C3%A4p%C3%A4l%C3%A4',
            'base' => 'http://localhost',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost',
            'extension' => null,
            'addNonce' => 'http://localhost/p%C3%B6l%C3%B6p%C3%B6l%C3%B6/p%C3%A4l%C3%A4p%C3%A4l%C3%A4/nonce:{{nonce}}',
            'toOriginalString' => 'http://localhost/p%C3%B6l%C3%B6p%C3%B6l%C3%B6/p%C3%A4l%C3%A4p%C3%A4l%C3%A4'
        ],
        // Query params tests.
        'http://localhost:8080/grav/it/ueper?test=x&test2=y' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 8080,
            'path' => '/grav/it/ueper',
            'query' => 'test=x&test2=y',
            'fragment' => null,

            'route' => '/grav/it/ueper',
            'paths' => ['grav', 'it', 'ueper'],
            'params' => null,
            'url' => '/grav/it/ueper',
            'environment' => 'localhost',
            'basename' => 'ueper',
            'base' => 'http://localhost:8080',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost:8080',
            'extension' => null,
            'addNonce' => 'http://localhost:8080/grav/it/ueper/nonce:{{nonce}}?test=x&test2=y',
        ],
        'http://localhost:8080/grav/it/ueper?test=x&test2=y&test3=x&test4=y' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 8080,
            'path' => '/grav/it/ueper',
            'query' => 'test=x&test2=y&test3=x&test4=y',
            'fragment' => null,

            'route' => '/grav/it/ueper',
            'paths' => ['grav', 'it', 'ueper'],
            'params' => null,
            'url' => '/grav/it/ueper',
            'environment' => 'localhost',
            'basename' => 'ueper',
            'base' => 'http://localhost:8080',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost:8080',
            'extension' => null,
            'addNonce' => 'http://localhost:8080/grav/it/ueper/nonce:{{nonce}}?test=x&test2=y&test3=x&test4=y',
        ],
        'http://localhost:8080/grav/it/ueper?test=x&test2=y&test3=x&test4=y/test' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 8080,
            'path' => '/grav/it/ueper',
            'query' => 'test=x&test2=y&test3=x&test4=y%2Ftest',
            'fragment' => null,

            'route' => '/grav/it/ueper',
            'paths' => ['grav', 'it', 'ueper'],
            'params' => null,
            'url' => '/grav/it/ueper',
            'environment' => 'localhost',
            'basename' => 'ueper',
            'base' => 'http://localhost:8080',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost:8080',
            'extension' => null,
            'addNonce' => 'http://localhost:8080/grav/it/ueper/nonce:{{nonce}}?test=x&test2=y&test3=x&test4=y/test',
        ],
        // Port tests.
        'http://localhost/a-page' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/a-page',
            'query' => '',
            'fragment' => null,

            'route' => '/a-page',
            'paths' => ['a-page'],
            'params' => null,
            'url' => '/a-page',
            'environment' => 'localhost',
            'basename' => 'a-page',
            'base' => 'http://localhost',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost',
            'extension' => null,
            'addNonce' => 'http://localhost/a-page/nonce:{{nonce}}',
        ],
        'http://localhost:8080/a-page' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 8080,
            'path' => '/a-page',
            'query' => '',
            'fragment' => null,

            'route' => '/a-page',
            'paths' => ['a-page'],
            'params' => null,
            'url' => '/a-page',
            'environment' => 'localhost',
            'basename' => 'a-page',
            'base' => 'http://localhost:8080',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost:8080',
            'extension' => null,
            'addNonce' => 'http://localhost:8080/a-page/nonce:{{nonce}}',
        ],
        'http://localhost:443/a-page' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 443,
            'path' => '/a-page',
            'query' => '',
            'fragment' => null,

            'route' => '/a-page',
            'paths' => ['a-page'],
            'params' => null,
            'url' => '/a-page',
            'environment' => 'localhost',
            'basename' => 'a-page',
            'base' => 'http://localhost:443',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost:443',
            'extension' => null,
            'addNonce' => 'http://localhost:443/a-page/nonce:{{nonce}}',
        ],
        // Extension tests.
        'http://localhost/a-page.html' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/a-page',
            'query' => '',
            'fragment' => null,

            'route' => '/a-page',
            'paths' => ['a-page'],
            'params' => null,
            'url' => '/a-page',
            'environment' => 'localhost',
            'basename' => 'a-page.html',
            'base' => 'http://localhost',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost',
            'extension' => 'html',
            'addNonce' => 'http://localhost/a-page.html/nonce:{{nonce}}',
            'toOriginalString' => 'http://localhost/a-page.html',
        ],
        'http://localhost/a-page.json' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/a-page',
            'query' => '',
            'fragment' => null,

            'route' => '/a-page',
            'paths' => ['a-page'],
            'params' => null,
            'url' => '/a-page',
            'environment' => 'localhost',
            'basename' => 'a-page.json',
            'base' => 'http://localhost',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost',
            'extension' => 'json',
            'addNonce' => 'http://localhost/a-page.json/nonce:{{nonce}}',
            'toOriginalString' => 'http://localhost/a-page.json',
        ],
        'http://localhost/admin/ajax.json/task:getnewsfeed' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/admin/ajax',
            'query' => '',
            'fragment' => null,

            'route' => '/admin/ajax',
            'paths' => ['admin', 'ajax'],
            'params' => '/task:getnewsfeed',
            'url' => '/admin/ajax',
            'environment' => 'localhost',
            'basename' => 'ajax.json',
            'base' => 'http://localhost',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost',
            'extension' => 'json',
            'addNonce' => 'http://localhost/admin/ajax.json/task:getnewsfeed/nonce:{{nonce}}',
            'toOriginalString' => 'http://localhost/admin/ajax.json/task:getnewsfeed',
        ],
        'http://localhost/grav/admin/media.json/route:L1VzZXJzL3JodWsvd29ya3NwYWNlL2dyYXYtZGVtby1zYW1wbGVyL3VzZXIvYXNzZXRzL3FRMXB4Vk1ERTNJZzh5Ni5qcGc=/task:removeFileFromBlueprint/proute:/blueprint:Y29uZmlnL2RldGFpbHM=/type:config/field:deep.nested.custom_file/path:dXNlci9hc3NldHMvcVExcHhWTURFM0lnOHk2LmpwZw==' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/grav/admin/media',
            'query' => '',
            'fragment' => null,

            'route' => '/grav/admin/media',
            'paths' => ['grav','admin','media'],
            'params' => '/route:L1VzZXJzL3JodWsvd29ya3NwYWNlL2dyYXYtZGVtby1zYW1wbGVyL3VzZXIvYXNzZXRzL3FRMXB4Vk1ERTNJZzh5Ni5qcGc=/task:removeFileFromBlueprint/proute:/blueprint:Y29uZmlnL2RldGFpbHM=/type:config/field:deep.nested.custom_file/path:dXNlci9hc3NldHMvcVExcHhWTURFM0lnOHk2LmpwZw==',
            'url' => '/grav/admin/media',
            'environment' => 'localhost',
            'basename' => 'media.json',
            'base' => 'http://localhost',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost',
            'extension' => 'json',
            'addNonce' => 'http://localhost/grav/admin/media.json/route:L1VzZXJzL3JodWsvd29ya3NwYWNlL2dyYXYtZGVtby1zYW1wbGVyL3VzZXIvYXNzZXRzL3FRMXB4Vk1ERTNJZzh5Ni5qcGc=/task:removeFileFromBlueprint/proute:/blueprint:Y29uZmlnL2RldGFpbHM=/type:config/field:deep.nested.custom_file/path:dXNlci9hc3NldHMvcVExcHhWTURFM0lnOHk2LmpwZw==/nonce:{{nonce}}',
            'toOriginalString' => 'http://localhost/grav/admin/media.json/route:L1VzZXJzL3JodWsvd29ya3NwYWNlL2dyYXYtZGVtby1zYW1wbGVyL3VzZXIvYXNzZXRzL3FRMXB4Vk1ERTNJZzh5Ni5qcGc=/task:removeFileFromBlueprint/proute:/blueprint:Y29uZmlnL2RldGFpbHM=/type:config/field:deep.nested.custom_file/path:dXNlci9hc3NldHMvcVExcHhWTURFM0lnOHk2LmpwZw==',
        ],
        'http://localhost/a-page.foo' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/a-page.foo',
            'query' => '',
            'fragment' => null,

            'route' => '/a-page.foo',
            'paths' => ['a-page.foo'],
            'params' => null,
            'url' => '/a-page.foo',
            'environment' => 'localhost',
            'basename' => 'a-page.foo',
            'base' => 'http://localhost',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost',
            'extension' => 'foo',
            'addNonce' => 'http://localhost/a-page.foo/nonce:{{nonce}}',
            'toOriginalString' => 'http://localhost/a-page.foo'
        ],
        // Fragment tests.
        'http://localhost:8080/a/b/c#my-fragment' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 8080,
            'path' => '/a/b/c',
            'query' => '',
            'fragment' => 'my-fragment',

            'route' => '/a/b/c',
            'paths' => ['a', 'b', 'c'],
            'params' => null,
            'url' => '/a/b/c',
            'environment' => 'localhost',
            'basename' => 'c',
            'base' => 'http://localhost:8080',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost:8080',
            'extension' => null,
            'addNonce' => 'http://localhost:8080/a/b/c/nonce:{{nonce}}#my-fragment',
        ],
        // Attacks.
        '"><script>alert</script>://localhost' => [
            'scheme' => '',
            'user' => null,
            'password' => null,
            'host' => null,
            'port' => null,
            'path' => '/localhost',
            'query' => '',
            'fragment' => null,

            'route' => '/localhost',
            'paths' => ['localhost'],
            'params' => '/script%3E:',
            'url' => '/localhost',
            'environment' => 'unknown',
            'basename' => 'localhost',
            'base' => '',
            'currentPage' => 1,
            'rootUrl' => '',
            'extension' => null,
            //'addNonce' => '%22%3E%3Cscript%3Ealert%3C/localhost/script%3E:/nonce:{{nonce}}', // FIXME <-
            'toOriginalString' => '/localhost/script%3E:' // FIXME <-
        ],
        'http://"><script>alert</script>' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'unknown',
            'port' => 80,
            'path' => '/script%3E',
            'query' => '',
            'fragment' => null,

            'route' => '/script%3E',
            'paths' => ['script%3E'],
            'params' => null,
            'url' => '/script%3E',
            'environment' => 'unknown',
            'basename' => 'script%3E',
            'base' => 'http://unknown',
            'currentPage' => 1,
            'rootUrl' => 'http://unknown',
            'extension' => null,
            'addNonce' => 'http://unknown/script%3E/nonce:{{nonce}}',
            'toOriginalString' => 'http://unknown/script%3E'
        ],
        'http://localhost/"><script>alert</script>' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/%22%3E%3Cscript%3Ealert%3C/script%3E',
            'query' => '',
            'fragment' => null,

            'route' => '/%22%3E%3Cscript%3Ealert%3C/script%3E',
            'paths' => ['%22%3E%3Cscript%3Ealert%3C', 'script%3E'],
            'params' => null,
            'url' => '/%22%3E%3Cscript%3Ealert%3C/script%3E',
            'environment' => 'localhost',
            'basename' => 'script%3E',
            'base' => 'http://localhost',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost',
            'extension' => null,
            'addNonce' => 'http://localhost/%22%3E%3Cscript%3Ealert%3C/script%3E/nonce:{{nonce}}',
            'toOriginalString' => 'http://localhost/%22%3E%3Cscript%3Ealert%3C/script%3E'
        ],
        'http://localhost/something/p1:foo/p2:"><script>alert</script>' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/something/script%3E',
            'query' => '',
            'fragment' => null,

            'route' => '/something/script%3E',
            'paths' => ['something', 'script%3E'],
            'params' => '/p1:foo/p2:%22%3E%3Cscript%3Ealert%3C',
            'url' => '/something/script%3E',
            'environment' => 'localhost',
            'basename' => 'script%3E',
            'base' => 'http://localhost',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost',
            'extension' => null,
            //'addNonce' => 'http://localhost/something/script%3E/p1:foo/p2:%22%3E%3Cscript%3Ealert%3C/nonce:{{nonce}}', // FIXME <-
            'toOriginalString' => 'http://localhost/something/script%3E/p1:foo/p2:%22%3E%3Cscript%3Ealert%3C'
        ],
        'http://localhost/something?p="><script>alert</script>' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/something',
            'query' => 'p=%22%3E%3Cscript%3Ealert%3C%2Fscript%3E',
            'fragment' => null,

            'route' => '/something',
            'paths' => ['something'],
            'params' => null,
            'url' => '/something',
            'environment' => 'localhost',
            'basename' => 'something',
            'base' => 'http://localhost',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost',
            'extension' => null,
            'addNonce' => 'http://localhost/something/nonce:{{nonce}}?p=%22%3E%3Cscript%3Ealert%3C/script%3E',
            'toOriginalString' => 'http://localhost/something?p=%22%3E%3Cscript%3Ealert%3C/script%3E'
        ],
        'http://localhost/something#"><script>alert</script>' => [
            'scheme' => 'http://',
            'user' => null,
            'password' => null,
            'host' => 'localhost',
            'port' => 80,
            'path' => '/something',
            'query' => '',
            'fragment' => '%22%3E%3Cscript%3Ealert%3C/script%3E',

            'route' => '/something',
            'paths' => ['something'],
            'params' => null,
            'url' => '/something',
            'environment' => 'localhost',
            'basename' => 'something',
            'base' => 'http://localhost',
            'currentPage' => 1,
            'rootUrl' => 'http://localhost',
            'extension' => null,
            'addNonce' => 'http://localhost/something/nonce:{{nonce}}#%22%3E%3Cscript%3Ealert%3C/script%3E',
            'toOriginalString' => 'http://localhost/something#%22%3E%3Cscript%3Ealert%3C/script%3E'
        ],
        'https://www.getgrav.org/something/"><script>eval(atob("aGlzdG9yeS5wdXNoU3RhdGUoJycsJycsJy8nKTskKCdoZWFkLGJvZHknKS5odG1sKCcnKS5sb2FkKCcvJyk7JC5wb3N0KCcvYWRtaW4nLGZ1bmN0aW9uKGRhdGEpeyQucG9zdCgkKGRhdGEpLmZpbmQoJ1tpZD1hZG1pbi11c2VyLWRldGFpbHNdIGEnKS5hdHRyKCdocmVmJykseydhZG1pbi1ub25jZSc6JChkYXRhKS5maW5kKCdbZGF0YS1jbGVhci1jYWNoZV0nKS5hdHRyKCdkYXRhLWNsZWFyLWNhY2hlJykuc3BsaXQoJzonKS5wb3AoKS50cmltKCksJ2RhdGFbcGFzc3dvcmRdJzonSW0zdjFsaDR4eDByJywndGFzayc6J3NhdmUnfSl9KQ=="))</script><' => [
            'scheme' => 'https://',
            'user' => null,
            'password' => null,
            'host' => 'www.getgrav.org',
            'port' => 443,
            'path' => '/something/%22%3E%3Cscript%3Eeval%28atob%28%22aGlzdG9yeS5wdXNoU3RhdGUoJycsJycsJy8nKTskKCdoZWFkLGJvZHknKS5odG1sKCcnKS5sb2FkKCcvJyk7JC5wb3N0KCcvYWRtaW4nLGZ1bmN0aW9uKGRhdGEpeyQucG9zdCgkKGRhdGEpLmZpbmQoJ1tpZD1hZG1pbi11c2VyLWRldGFpbHNdIGEnKS5hdHRyKCdocmVmJykseydhZG1pbi1ub25jZSc6JChkYXRhKS5maW5kKCdbZGF0YS1jbGVhci1jYWNoZV0nKS5hdHRyKCdkYXRhLWNsZWFyLWNhY2hlJykuc3BsaXQoJzonKS5wb3AoKS50cmltKCksJ2RhdGFbcGFzc3dvcmRdJzonSW0zdjFsaDR4eDByJywndGFzayc6J3NhdmUnfSl9KQ==%22%29%29%3C/script%3E%3C',
            'query' => '',
            'fragment' => null,

            'route' => '/something/%22%3E%3Cscript%3Eeval%28atob%28%22aGlzdG9yeS5wdXNoU3RhdGUoJycsJycsJy8nKTskKCdoZWFkLGJvZHknKS5odG1sKCcnKS5sb2FkKCcvJyk7JC5wb3N0KCcvYWRtaW4nLGZ1bmN0aW9uKGRhdGEpeyQucG9zdCgkKGRhdGEpLmZpbmQoJ1tpZD1hZG1pbi11c2VyLWRldGFpbHNdIGEnKS5hdHRyKCdocmVmJykseydhZG1pbi1ub25jZSc6JChkYXRhKS5maW5kKCdbZGF0YS1jbGVhci1jYWNoZV0nKS5hdHRyKCdkYXRhLWNsZWFyLWNhY2hlJykuc3BsaXQoJzonKS5wb3AoKS50cmltKCksJ2RhdGFbcGFzc3dvcmRdJzonSW0zdjFsaDR4eDByJywndGFzayc6J3NhdmUnfSl9KQ==%22%29%29%3C/script%3E%3C',
            'paths' => ['something', '%22%3E%3Cscript%3Eeval%28atob%28%22aGlzdG9yeS5wdXNoU3RhdGUoJycsJycsJy8nKTskKCdoZWFkLGJvZHknKS5odG1sKCcnKS5sb2FkKCcvJyk7JC5wb3N0KCcvYWRtaW4nLGZ1bmN0aW9uKGRhdGEpeyQucG9zdCgkKGRhdGEpLmZpbmQoJ1tpZD1hZG1pbi11c2VyLWRldGFpbHNdIGEnKS5hdHRyKCdocmVmJykseydhZG1pbi1ub25jZSc6JChkYXRhKS5maW5kKCdbZGF0YS1jbGVhci1jYWNoZV0nKS5hdHRyKCdkYXRhLWNsZWFyLWNhY2hlJykuc3BsaXQoJzonKS5wb3AoKS50cmltKCksJ2RhdGFbcGFzc3dvcmRdJzonSW0zdjFsaDR4eDByJywndGFzayc6J3NhdmUnfSl9KQ==%22%29%29%3C', 'script%3E%3C'],
            'params' => null,
            'url' => '/something/%22%3E%3Cscript%3Eeval%28atob%28%22aGlzdG9yeS5wdXNoU3RhdGUoJycsJycsJy8nKTskKCdoZWFkLGJvZHknKS5odG1sKCcnKS5sb2FkKCcvJyk7JC5wb3N0KCcvYWRtaW4nLGZ1bmN0aW9uKGRhdGEpeyQucG9zdCgkKGRhdGEpLmZpbmQoJ1tpZD1hZG1pbi11c2VyLWRldGFpbHNdIGEnKS5hdHRyKCdocmVmJykseydhZG1pbi1ub25jZSc6JChkYXRhKS5maW5kKCdbZGF0YS1jbGVhci1jYWNoZV0nKS5hdHRyKCdkYXRhLWNsZWFyLWNhY2hlJykuc3BsaXQoJzonKS5wb3AoKS50cmltKCksJ2RhdGFbcGFzc3dvcmRdJzonSW0zdjFsaDR4eDByJywndGFzayc6J3NhdmUnfSl9KQ==%22%29%29%3C/script%3E%3C',
            'environment' => 'www.getgrav.org',
            'basename' => 'script%3E%3C',
            'base' => 'https://www.getgrav.org',
            'currentPage' => 1,
            'rootUrl' => 'https://www.getgrav.org',
            'extension' => null,
            'addNonce' => 'https://www.getgrav.org/something/%22%3E%3Cscript%3Eeval%28atob%28%22aGlzdG9yeS5wdXNoU3RhdGUoJycsJycsJy8nKTskKCdoZWFkLGJvZHknKS5odG1sKCcnKS5sb2FkKCcvJyk7JC5wb3N0KCcvYWRtaW4nLGZ1bmN0aW9uKGRhdGEpeyQucG9zdCgkKGRhdGEpLmZpbmQoJ1tpZD1hZG1pbi11c2VyLWRldGFpbHNdIGEnKS5hdHRyKCdocmVmJykseydhZG1pbi1ub25jZSc6JChkYXRhKS5maW5kKCdbZGF0YS1jbGVhci1jYWNoZV0nKS5hdHRyKCdkYXRhLWNsZWFyLWNhY2hlJykuc3BsaXQoJzonKS5wb3AoKS50cmltKCksJ2RhdGFbcGFzc3dvcmRdJzonSW0zdjFsaDR4eDByJywndGFzayc6J3NhdmUnfSl9KQ==%22%29%29%3C/script%3E%3C/nonce:{{nonce}}',
            'toOriginalString' => 'https://www.getgrav.org/something/%22%3E%3Cscript%3Eeval%28atob%28%22aGlzdG9yeS5wdXNoU3RhdGUoJycsJycsJy8nKTskKCdoZWFkLGJvZHknKS5odG1sKCcnKS5sb2FkKCcvJyk7JC5wb3N0KCcvYWRtaW4nLGZ1bmN0aW9uKGRhdGEpeyQucG9zdCgkKGRhdGEpLmZpbmQoJ1tpZD1hZG1pbi11c2VyLWRldGFpbHNdIGEnKS5hdHRyKCdocmVmJykseydhZG1pbi1ub25jZSc6JChkYXRhKS5maW5kKCdbZGF0YS1jbGVhci1jYWNoZV0nKS5hdHRyKCdkYXRhLWNsZWFyLWNhY2hlJykuc3BsaXQoJzonKS5wb3AoKS50cmltKCksJ2RhdGFbcGFzc3dvcmRdJzonSW0zdjFsaDR4eDByJywndGFzayc6J3NhdmUnfSl9KQ==%22%29%29%3C/script%3E%3C'
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();
        $this->uri = $this->grav['uri'];
        $this->config = $this->grav['config'];
    }

    protected function tearDown(): void
    {
    }

    protected function runTestSet(array $tests, $method, $params = []): void
    {
        foreach ($tests as $url => $candidates) {
            if (!array_key_exists($method, $candidates) && $method !== 'toOriginalString') {
                continue;
            }
            if ($method === 'addNonce') {
                $nonce = Utils::getNonce('test-action');
                $expected = str_replace('{{nonce}}', $nonce, $candidates[$method]);

                self::assertSame($expected, Uri::addNonce($url, 'test-action'));

                continue;
            }

            $this->uri->initializeWithURL($url)->init();
            if ($method === 'toOriginalString' && !isset($candidates[$method])) {
                $expected = $url;
            } else {
                $expected = $candidates[$method];
            }

            if ($params) {
                $result = call_user_func_array([$this->uri, $method], $params);
            } else {
                $result = $this->uri->{$method}();
            }

            self::assertSame($expected, $result, "Test \$url->{$method}() for {$url}");
            // Deal with $url->query($key)
            if ($method === 'query') {
                parse_str((string) $expected, $queryParams);
                foreach ($queryParams as $key => $value) {
                    self::assertSame($value, $this->uri->{$method}($key), "Test \$url->{$method}('{$key}') for {$url}");
                }
                self::assertNull($this->uri->{$method}('non-existing'), "Test \$url->{$method}('non-existing') for {$url}");
            }
        }
    }

    public function testValidatingHostname(): void
    {
        self::assertTrue($this->uri->validateHostname('localhost'));
        self::assertTrue($this->uri->validateHostname('google.com'));
        self::assertTrue($this->uri->validateHostname('google.it'));
        self::assertTrue($this->uri->validateHostname('goog.le'));
        self::assertTrue($this->uri->validateHostname('goog.wine'));
        self::assertTrue($this->uri->validateHostname('goog.localhost'));

        self::assertFalse($this->uri->validateHostname('localhost:80'));
        self::assertFalse($this->uri->validateHostname('http://localhost'));
        self::assertFalse($this->uri->validateHostname('localhost!'));
    }

    public function testToString(): void
    {
        $this->runTestSet($this->tests, 'toOriginalString');
    }

    public function testScheme(): void
    {
        $this->runTestSet($this->tests, 'scheme');
    }

    public function testUser(): void
    {
        $this->runTestSet($this->tests, 'user');
    }

    public function testPassword(): void
    {
        $this->runTestSet($this->tests, 'password');
    }

    public function testRequestBasicCredentialsStayOutOfTheUri(): void
    {
        $uri = new Uri([
            'HTTP_HOST' => 'localhost',
            'HTTPS' => 'on',
            'SERVER_PORT' => 443,
            'REQUEST_URI' => '/foo',
            'PHP_AUTH_USER' => 'visitor',
            'PHP_AUTH_PW' => 's3cret',
        ]);

        self::assertNull($uri->user());
        self::assertNull($uri->password());
        self::assertNull($uri->toArray()['user']);
        self::assertNull($uri->toArray()['pass']);
        self::assertSame('https://localhost/foo', (string)$uri);
    }

    public function testPortFromHttpHostIsPreferredOverServerPort(): void
    {
        // Behind Docker port mapping the public port is in HTTP_HOST while
        // SERVER_PORT is the internal one.
        $uri = new Uri([
            'HTTP_HOST' => 'example.com:8080',
            'SERVER_PORT' => 80,
            'REQUEST_URI' => '/foo',
        ]);

        self::assertSame('example.com', $uri->host());
        self::assertSame(8080, $uri->port());
        self::assertSame('http://example.com:8080/foo', (string)$uri);
    }

    public function testServerPortUsedWhenHttpHostHasNoPort(): void
    {
        $uri = new Uri([
            'HTTP_HOST' => 'example.com',
            'SERVER_PORT' => 8080,
            'REQUEST_URI' => '/foo',
        ]);

        self::assertSame('example.com', $uri->host());
        self::assertSame(8080, $uri->port());
    }

    public function testStandardPortInHttpHostIsDropped(): void
    {
        $uri = new Uri([
            'HTTP_HOST' => 'example.com:80',
            'SERVER_PORT' => 8080,
            'REQUEST_URI' => '/foo',
        ]);

        self::assertSame('example.com', $uri->host());
        self::assertNull($uri->port(true));
        self::assertSame('http://example.com/foo', (string)$uri);
    }

    /** @dataProvider hostHeadersWithNoUsablePort */
    public function testAnImpossiblePortInHttpHostIsIgnored(string $host): void
    {
        $env = ['HTTP_HOST' => $host, 'SERVER_PORT' => 8080, 'REQUEST_URI' => '/foo'];

        $uri = new Uri($env);
        self::assertSame('example.com', $uri->host());
        self::assertSame(8080, $uri->port());
        self::assertSame(8080, UriFactory::createFromEnvironment($env)->getPort());
    }

    public static function hostHeadersWithNoUsablePort(): array
    {
        return [['example.com:0'], ['example.com:65536'], ['example.com:99999999999999999999'], ['example.com:'], ['example.com:80a']];
    }

    public function testCloudfrontStillTakesThePortFromTheScheme(): void
    {
        $config = $this->grav['config'];
        $before = $config->get('system.http_x_forwarded.protocol');
        $config->set('system.http_x_forwarded.protocol', true);
        try {
            $uri = new Uri([
                'HTTP_HOST' => 'example.com:8080',
                'HTTP_CLOUDFRONT_FORWARDED_PROTO' => 'https',
                'SERVER_PORT' => 8080,
                'REQUEST_URI' => '/foo',
            ]);
            self::assertSame('https://example.com/foo', (string)$uri);
        } finally {
            $config->set('system.http_x_forwarded.protocol', $before);
        }
    }

    public function testTheFrameworkUriTakesThePortFromHttpHostToo(): void
    {
        $uri = UriFactory::createFromEnvironment(['HTTP_HOST' => 'example.com:8080', 'SERVER_PORT' => 80, 'REQUEST_URI' => '/foo']);

        self::assertSame('example.com', $uri->getHost());
        self::assertSame(8080, $uri->getPort());
    }

    public function testParseUrlKeepsIpv6Hosts(): void
    {
        $parts = Uri::parseUrl('http://[2001:db8::1]/docs');
        self::assertSame('[2001:db8::1]', $parts['host']);
        self::assertArrayNotHasKey('port', $parts);
        self::assertSame('/docs', $parts['path']);

        $parts = Uri::parseUrl('https://[::1]:8443/a%20b?q=[1]');
        self::assertSame('[::1]', $parts['host']);
        self::assertSame('8443', $parts['port']);
        self::assertSame('/a%20b', $parts['path']);
        self::assertSame('q=[1]', $parts['query']);
    }

    public function testHost(): void
    {
        $this->runTestSet($this->tests, 'host');
    }

    public function testPort(): void
    {
        $this->runTestSet($this->tests, 'port');
    }

    public function testPath(): void
    {
        $this->runTestSet($this->tests, 'path');
    }

    public function testQuery(): void
    {
        $this->runTestSet($this->tests, 'query');
    }

    public function testFragment(): void
    {
        $this->runTestSet($this->tests, 'fragment');

        $this->uri->fragment('something-new');
        self::assertSame('something-new', $this->uri->fragment());
    }

    public function testPaths(): void
    {
        $this->runTestSet($this->tests, 'paths');
    }

    public function testRoute(): void
    {
        $this->runTestSet($this->tests, 'route');
    }

    public function testParams(): void
    {
        $this->runTestSet($this->tests, 'params');

        $this->uri->initializeWithURL('http://localhost:8080/grav/it/ueper:xxx')->init();
        self::assertSame('/ueper:xxx', $this->uri->params('ueper'));
        $this->uri->initializeWithURL('http://localhost:8080/grav/it/ueper:xxx/test:yyy')->init();
        self::assertSame('/ueper:xxx', $this->uri->params('ueper'));
        self::assertSame('/test:yyy', $this->uri->params('test'));
        $this->uri->initializeWithURL('http://localhost:8080/grav/it/ueper:xxx++/test:yyy')->init();
        self::assertSame('/ueper:xxx++/test:yyy', $this->uri->params());
        self::assertSame('/ueper:xxx++', $this->uri->params('ueper'));
        self::assertSame('/test:yyy', $this->uri->params('test'));
        $this->uri->initializeWithURL('http://localhost:8080/grav/it/ueper:xxx++/test:yyy#something')->init();
        self::assertSame('/ueper:xxx++/test:yyy', $this->uri->params());
        self::assertSame('/ueper:xxx++', $this->uri->params('ueper'));
        self::assertSame('/test:yyy', $this->uri->params('test'));
        $this->uri->initializeWithURL('http://localhost:8080/grav/it/ueper:xxx++/test:yyy?foo=bar')->init();
        self::assertSame('/ueper:xxx++/test:yyy', $this->uri->params());
        self::assertSame('/ueper:xxx++', $this->uri->params('ueper'));
        self::assertSame('/test:yyy', $this->uri->params('test'));
        $this->uri->initializeWithURL('http://localhost:8080/grav/it/ueper?test=x')->init();
        self::assertNull($this->uri->params());
        self::assertNull($this->uri->params('ueper'));
        $this->uri->initializeWithURL('http://localhost:8080/grav/it/ueper?test=x&test2=y')->init();
        self::assertNull($this->uri->params());
        self::assertNull($this->uri->params('ueper'));
        $this->uri->initializeWithURL('http://localhost:8080/grav/it/ueper?test=x&test2=y&test3=x&test4=y')->init();
        self::assertNull($this->uri->params());
        self::assertNull($this->uri->params('ueper'));
        $this->uri->initializeWithURL('http://localhost:8080/grav/it/ueper?test=x&test2=y&test3=x&test4=y/test')->init();
        self::assertNull($this->uri->params());
        self::assertNull($this->uri->params('ueper'));
        $this->uri->initializeWithURL('http://localhost:8080/a/b/c/d')->init();
        self::assertNull($this->uri->params());
        self::assertNull($this->uri->params('ueper'));
        $this->uri->initializeWithURL('http://localhost:8080/a/b/c/d/e/f/a/b/c/d/e/f/a/b/c/d/e/f')->init();
        self::assertNull($this->uri->params());
        self::assertNull($this->uri->params('ueper'));
    }

    public function testParam(): void
    {
        $this->uri->initializeWithURL('http://localhost:8080/grav/it/ueper:xxx')->init();
        self::assertSame('xxx', $this->uri->param('ueper'));
        $this->uri->initializeWithURL('http://localhost:8080/grav/it/ueper:xxx/test:yyy')->init();
        self::assertSame('xxx', $this->uri->param('ueper'));
        self::assertSame('yyy', $this->uri->param('test'));
        $this->uri->initializeWithURL('http://localhost:8080/grav/it/ueper:xxx++/test:yy%20y/foo:bar_baz-bank')->init();
        self::assertSame('xxx++', $this->uri->param('ueper'));
        self::assertSame('yy y', $this->uri->param('test'));
        self::assertSame('bar_baz-bank', $this->uri->param('foo'));
    }

    public function testUrl(): void
    {
        $this->runTestSet($this->tests, 'url');
    }

    public function testExtension(): void
    {
        $this->runTestSet($this->tests, 'extension');

        $this->uri->initializeWithURL('http://localhost/a-page')->init();
        self::assertSame('x', $this->uri->extension('x'));
    }

    public function testEnvironment(): void
    {
        $this->runTestSet($this->tests, 'environment');
    }

    public function testBasename(): void
    {
        $this->runTestSet($this->tests, 'basename');
    }

    public function testBase(): void
    {
        $this->runTestSet($this->tests, 'base');
    }

    public function testRootUrl(): void
    {
        $this->runTestSet($this->tests, 'rootUrl', [true]);

        $this->uri->initializeWithUrlAndRootPath('https://localhost/grav/page-foo', '/grav')->init();
        self::assertSame('/grav', $this->uri->rootUrl());
        self::assertSame('https://localhost/grav', $this->uri->rootUrl(true));
    }

    public function testBaseHasThePortBeforeInit(): void
    {
        // Cache::init() keys rendered content by this origin and may run before init().
        $this->uri->initializeWithUrl('http://localhost:8080/grav/page-foo');
        self::assertSame('http://localhost:8080', $this->uri->base());
        $root = $this->uri->rootUrl(true);
        self::assertStringStartsWith('http://localhost:8080', $root);

        $this->uri->init();
        self::assertSame('http://localhost:8080', $this->uri->base());
        self::assertSame($root, $this->uri->rootUrl(true));

        // A second init() does not add the port again.
        $this->uri->init();
        self::assertSame('http://localhost:8080', $this->uri->base());
    }

    public function testBaseHasNoPortBehindReverseProxy(): void
    {
        $this->config->set('system.reverse_proxy_setup', true);
        try {
            $this->uri->initializeWithUrl('http://localhost:8080/grav/page-foo');
            self::assertSame('http://localhost', $this->uri->base());

            $this->uri->init();
            self::assertSame('http://localhost', $this->uri->base());
        } finally {
            $this->config->set('system.reverse_proxy_setup', false);
        }
    }

    public function testCurrentPage(): void
    {
        $this->runTestSet($this->tests, 'currentPage');

        $this->uri->initializeWithURL('http://localhost:8080/a-page/page:2')->init();
        self::assertSame(2, $this->uri->currentPage());
    }

    public function testReferrer(): void
    {
        $this->uri->initializeWithURL('http://localhost/foo/page:test')->init();
        self::assertSame('/foo', $this->uri->referrer());
        $this->uri->initializeWithURL('http://localhost/foo/bar/page:test')->init();
        self::assertSame('/foo/bar', $this->uri->referrer());
    }

    public function testReferrerOnlyAcceptsOurOwnOrigin(): void
    {
        $previous = $_SERVER['HTTP_REFERER'] ?? null;
        $this->uri->initializeWithURL('http://localhost/foo/page:test')->init();

        try {
            // Our own origin is accepted, with or without a path.
            $_SERVER['HTTP_REFERER'] = 'http://localhost/some/page';
            self::assertSame('/some/page', $this->uri->referrer('/default'));
            $_SERVER['HTTP_REFERER'] = 'http://localhost';
            self::assertSame('', $this->uri->referrer('/default'));

            // A host that merely starts with our own is not ours.
            foreach (['http://localhost.attacker.tld/phish', 'http://localhost-attacker.tld/phish'] as $referrer) {
                $_SERVER['HTTP_REFERER'] = $referrer;
                self::assertSame('/default', $this->uri->referrer('/default'), $referrer);
            }

            // Unrelated origins are rejected, as are non-string referrers.
            $_SERVER['HTTP_REFERER'] = 'http://attacker.tld/phish';
            self::assertSame('/default', $this->uri->referrer('/default'));
            unset($_SERVER['HTTP_REFERER']);
            self::assertSame('/default', $this->uri->referrer('/default'));

            // A `//host` path must not come back as a protocol relative URL.
            $_SERVER['HTTP_REFERER'] = 'http://localhost//attacker.tld/phish';
            self::assertSame('/attacker.tld/phish', $this->uri->referrer('/default'));
        } finally {
            if ($previous === null) {
                unset($_SERVER['HTTP_REFERER']);
            } else {
                $_SERVER['HTTP_REFERER'] = $previous;
            }
        }
    }

    public function testIp(): void
    {
        $this->uri->initializeWithURL('http://localhost/foo/page:test')->init();
        self::assertSame('UNKNOWN', Uri::ip());

        // Request variables are read from $_SERVER, not only getenv(): CGI/FastCGI
        // hosts and PHP's built-in server never export them to the environment.
        $previous = $this->config->get('system.http_x_forwarded');
        $previousServer = array_intersect_key($_SERVER, ['REMOTE_ADDR' => 1, 'HTTP_X_FORWARDED_FOR' => 1]);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.9, 203.0.113.7';
        try {
            $this->config->set('system.http_x_forwarded', ['ip' => false]);
            self::assertSame('203.0.113.7', Uri::ip(), 'forwarded headers stay ignored until opted in');

            $this->config->set('system.http_x_forwarded', ['ip' => true]);
            self::assertSame('198.51.100.9', Uri::ip(), 'opted-in forwarded header wins over REMOTE_ADDR');

            unset($_SERVER['HTTP_X_FORWARDED_FOR']);
            $_SERVER['REMOTE_ADDR'] = 'not-an-ip';
            self::assertSame('UNKNOWN', Uri::ip(), 'an invalid address is not reported');

            // An empty $_SERVER entry must not shadow a working getenv() value:
            // behaviour has to stay identical on hosts where getenv() answers.
            $_SERVER['REMOTE_ADDR'] = '';
            putenv('REMOTE_ADDR=203.0.113.11');
            try {
                self::assertSame('203.0.113.11', Uri::ip(), 'an empty $_SERVER entry falls back to getenv()');
            } finally {
                putenv('REMOTE_ADDR');
            }
        } finally {
            unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);
            $_SERVER += $previousServer;
            $this->config->set('system.http_x_forwarded', $previous);
        }
    }

    public function testIsExternal(): void
    {
        $this->uri->initializeWithURL('http://localhost/')->init();
        self::assertFalse(Uri::isExternal('/test'));
        self::assertFalse(Uri::isExternal('/foo/bar'));
        self::assertTrue(Uri::isExternal('http://localhost/test'));
        self::assertTrue(Uri::isExternal('http://google.it/test'));
    }

    public function testBuildUrl(): void
    {
        $parsed_url = [
            'scheme' => 'http',
            'host'   => 'localhost',
            'port'   => 8080,
        ];

        self::assertSame('http://localhost:8080', Uri::buildUrl($parsed_url));

        $parsed_url = [
            'scheme'   => 'http',
            'host'     => 'localhost',
            'port'     => 8080,
            'user'     => 'foo',
            'pass'     => 'bar',
            'path'     => '/test',
            'query'    => 'x=2',
            'fragment' => 'xxx',
        ];

        self::assertSame('http://foo:bar@localhost:8080/test?x=2#xxx', Uri::buildUrl($parsed_url));

        /** @var Uri $uri */
        $uri = Grav::instance()['uri'];

        $uri->initializeWithUrlAndRootPath('https://testing.dev/subdir/path1/path2/file.html', '/subdir')->init();
        self::assertSame('https://testing.dev/subdir/path1/path2/file.html', Uri::buildUrl($uri->toArray(true)));

        $uri->initializeWithUrlAndRootPath('https://testing.dev/subdir/path1/path2/file.foo', '/subdir')->init();
        self::assertSame('https://testing.dev/subdir/path1/path2/file.foo', Uri::buildUrl($uri->toArray(true)));

        $uri->initializeWithUrlAndRootPath('https://testing.dev/subdir/path1/path2/file.html', '/subdir/path1')->init();
        self::assertSame('https://testing.dev/subdir/path1/path2/file.html', Uri::buildUrl($uri->toArray(true)));

        $uri->initializeWithUrlAndRootPath('https://testing.dev/subdir/path1/path2/file.html/foo:blah/bang:boom', '/subdir')->init();
        self::assertSame('https://testing.dev/subdir/path1/path2/file.html/foo:blah/bang:boom', Uri::buildUrl($uri->toArray(true)));

        $uri->initializeWithUrlAndRootPath('https://testing.dev/subdir/path1/path2/file.html/foo:blah/bang:boom?fig=something', '/subdir')->init();
        self::assertSame('https://testing.dev/subdir/path1/path2/file.html/foo:blah/bang:boom?fig=something', Uri::buildUrl($uri->toArray(true)));
    }

    public function testConvertUrl(): void
    {
    }

    public function testAddNonce(): void
    {
        $this->runTestSet($this->tests, 'addNonce');
    }

    public function testCustomBase(): void
    {
        $current_base = $this->config->get('system.custom_base_url');
        $this->config->set('system.custom_base_url', '/test');
        $this->uri->initializeWithURL('https://mydomain.example.com:8090/test/korteles/kodai%20something?test=true#some-fragment')->init();

        $this->assertSame([
          "scheme" => "https",
          "host" => "mydomain.example.com",
          "port" => 8090,
          "user" => null,
          "pass" => null,
          "path" => "/korteles/kodai%20something",
          "params" => [],
          "query" => "test=true",
          "fragment" => "some-fragment",
        ], $this->uri->toArray());

        $this->config->set('system.custom_base_url', $current_base);
    }

    public function testCustomBasePrefixCollision(): void
    {
        $current_base = $this->config->get('system.custom_base_url');
        $this->config->set('system.custom_base_url', '/test');
        $this->uri->initializeWithURL('https://mydomain.example.com:8090/testing/foo')->init();

        $this->assertSame('/testing/foo', $this->uri->toArray()['path']);

        $this->config->set('system.custom_base_url', $current_base);
    }

    /**
     * @dataProvider customBaseBoundaryProvider
     */
    public function testCustomBaseBoundary(string $custom_base, string $root_path, string $url, string $path, string $query, string $route): void
    {
        $current_base = $this->config->get('system.custom_base_url');
        $this->config->set('system.custom_base_url', $custom_base);
        $this->uri->initializeWithUrlAndRootPath($url, $root_path)->init();

        $this->assertSame($path, $this->uri->path());
        $this->assertSame($query, $this->uri->query());
        $this->assertSame($route, $this->uri->route());

        $this->config->set('system.custom_base_url', $current_base);
    }

    public static function customBaseBoundaryProvider(): array
    {
        return [
            // the home page with a query string stays the home page
            'custom base home with query' => ['/act', '', 'https://example.com/act?page=2', '', 'page=2', '/'],
            'custom base home, slash and query' => ['/act', '', 'https://example.com/act/?page=2', '/', 'page=2', '/'],
            'full custom base home with query' => ['https://public.example.org/act', '', 'https://example.com/act?page=2', '', 'page=2', '/'],
            'subfolder home with query' => ['', '/sub', 'https://example.com/sub?x=1', '', 'x=1', '/'],
            'subfolder and custom base home with query' => ['/act', '/grav', 'https://example.com/grav?x=1', '', 'x=1', '/'],
            // pages under the base lose the base
            'custom base page' => ['/act', '', 'https://example.com/act/foo?x=1', '/foo', 'x=1', '/foo'],
            'subfolder page' => ['', '/sub', 'https://example.com/sub/foo', '/foo', '', '/foo'],
            // a page that only starts with the same letters keeps its name
            'custom base prefix collision' => ['/act', '', 'https://example.com/action-bar', '/action-bar', '', '/action-bar'],
            'custom base prefix collision with query' => ['/act', '', 'https://example.com/action-bar?x=1', '/action-bar', 'x=1', '/action-bar'],
            'custom base with trailing slash' => ['/act/', '', 'https://example.com/action-bar', '/action-bar', '', '/action-bar'],
            'full custom base prefix collision' => ['https://public.example.org/act', '', 'https://example.com/action-bar', '/action-bar', '', '/action-bar'],
            // a proxy that already removed the base
            'custom base already stripped' => ['/act', '', 'https://example.com/foo', '/foo', '', '/foo'],
        ];
    }

    public function testPostFilterLogsNoDeprecation(): void
    {
        $post = $_POST;
        $_POST = ['a' => '<b>hi</b> & "x"', 'n' => '12abc'];
        $deprecations = [];
        set_error_handler(static function (int $no, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED);

        try {
            $uri = new Uri();
            $sanitized = $uri->post('a', GRAV_SANITIZE_STRING);
            $legacy = $uri->post('a', 513); // FILTER_SANITIZE_STRING, still passed by older plugins
            $number = $uri->post('n', FILTER_SANITIZE_NUMBER_INT);
        } finally {
            restore_error_handler();
            $_POST = $post;
        }

        self::assertSame('hi &amp; &quot;x&quot;', $sanitized);
        self::assertSame($sanitized, $legacy);
        self::assertSame('12', $number);
        self::assertSame([], $deprecations);
    }
}
