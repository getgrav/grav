<?php

/**
 * @package    Grav\Common
 *
 * @copyright  Copyright (c) 2015 - 2026 Trilby Media, LLC. All rights reserved.
 * @license    MIT License; see LICENSE file for details.
 */

namespace Grav\Common;

use ArrayAccess;
use Clockwork\Authentication\AuthenticatorInterface;
use Clockwork\Authentication\SimpleAuthenticator;
use Clockwork\Clockwork;
use Clockwork\DataSource\MonologDataSource;
use Clockwork\DataSource\PsrMessageDataSource;
use Clockwork\DataSource\XdebugDataSource;
use Clockwork\Helpers\ServerTiming;
use Clockwork\Request\UserData;
use Clockwork\Storage\FileStorage;
use DebugBar\DataCollector\ConfigCollector;
use DebugBar\DataCollector\DataCollectorInterface;
use DebugBar\DataCollector\ExceptionsCollector;
use DebugBar\DataCollector\MemoryCollector;
use DebugBar\DataCollector\MessagesCollector;
use DebugBar\DataCollector\PhpInfoCollector;
use DebugBar\DataCollector\RequestDataCollector;
use DebugBar\DataCollector\TimeDataCollector;
use DebugBar\DebugBar;
use DebugBar\DebugBarException;
use DebugBar\JavascriptRenderer;
use Grav\Common\Config\Config;
use Grav\Common\Helpers\JsonBody;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Processors\ProcessorInterface;
use Grav\Common\Twig\TwigClockworkDataSource;
use Grav\Framework\Psr7\Response;
use JsonException;
use LengthException;
use Monolog\Logger;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionObject;
use SplFileInfo;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Throwable;
use Twig\Environment;
use Twig\Template;
use Twig\TemplateWrapper;
use function array_slice;
use function call_user_func;
use function count;
use function define;
use function defined;
use function extension_loaded;
use function get_class;
use function gettype;
use function in_array;
use function is_array;
use function is_bool;
use function is_object;
use function is_scalar;
use function is_string;

/**
 * Class Debugger
 * @package Grav\Common
 */
class Debugger
{
    /** @var static */
    protected static $instance;
    /** @var Grav|null */
    protected $grav;
    /** @var Config|null */
    protected $config;
    /** @var JavascriptRenderer|null */
    protected $renderer;
    /** @var DebugBar|null */
    protected $debugbar;
    /** @var Clockwork|null */
    protected $clockwork;
    /** @var bool */
    protected $enabled = false;
    /** @var bool */
    protected $initialized = false;
    /** @var bool True once init() has read the config and decided whether the debugger is enabled. */
    protected $decided = false;
    /** @var bool Guards the once-per-request pages index summary message. */
    protected $pages_index_info_added = false;
    /** @var array */
    protected $timers = [];
    /** @var array */
    protected $deprecations = [];
    /** @var callable|null */
    protected $errorHandler;
    /** @var float */
    protected $requestTime;
    /** @var float */
    protected $currentTime;
    /** @var int */
    protected $profiling = 0;
    /** @var bool */
    protected $censored = false;

    /**
     * Debugger constructor.
     */
    public function __construct()
    {
        static::$instance = $this;

        $this->currentTime = microtime(true);

        if (!defined('GRAV_REQUEST_TIME')) {
            define('GRAV_REQUEST_TIME', $this->currentTime);
        }

        $this->requestTime = $_SERVER['REQUEST_TIME_FLOAT'] ?? GRAV_REQUEST_TIME;

        // Set deprecation collector.
        $this->setErrorHandler();
    }

    /**
     * @return Clockwork|null
     */
    public function getClockwork(): ?Clockwork
    {
        return $this->enabled ? $this->clockwork : null;
    }

    /**
     * Initialize the debugger
     *
     * @return $this
     * @throws DebugBarException
     */
    public function init()
    {
        if ($this->initialized) {
            return $this;
        }

        $this->grav = Grav::instance();
        $this->config = $this->grav['config'];

        // Enable/disable debugger based on configuration.
        $this->enabled = (bool)$this->config->get('system.debugger.enabled');
        $this->censored = (bool)$this->config->get('system.debugger.censored', false);

        // The enabled decision is now made; when disabled, timers collected during
        // early bootstrap are no longer needed and new ones can be skipped.
        $this->decided = true;
        if (!$this->enabled) {
            $this->timers = [];
        }

        if ($this->enabled) {
            $this->initialized = true;

            $clockwork = $debugbar = null;

            $provider = $this->config->get('system.debugger.provider', 'debugbar');

            // DebugBar renders by injecting an HTML toolbar into the page, which
            // is meaningless for API/AJAX requests that return JSON (every Admin2
            // call, for one). Clockwork is the only provider those clients can
            // read — via response headers and the /__clockwork endpoint — so force
            // it whenever the request prefers JSON, whatever the configured
            // provider. Full HTML page requests still honour the config, so a site
            // that prefers the DebugBar toolbar on its frontend keeps it. Disabled
            // stays disabled either way (we never reach here unless enabled).
            if ($provider !== 'clockwork' && $this->prefersJson()) {
                $provider = 'clockwork';
            }

            switch ($provider) {
                case 'clockwork':
                    $this->clockwork = $clockwork = new Clockwork();
                    break;
                default:
                    $this->debugbar = $debugbar = new DebugBar();
            }

            if ($this->censored) {
                $censored = ['CENSORED' => true];
                $system_config = $censored;
                $plugins_config = $censored;
            } else {
                // DebugBar prints its collectors into the page of whoever asked for it, and a
                // Clockwork profile is kept on disk, so neither gets the configuration paths
                // Grav keeps from page Twig (the debugger token, the Redis password, proxy
                // URLs, plugin settings), whatever `censored` is set to.
                $denied = Security::effectiveConfigDeniedPaths($this->config);
                $system_config = $this->censorDeniedPaths((array)$this->config->get('system'), 'system', $denied);
                $plugins_config = (array)$this->config->get('plugins');
                ksort($plugins_config);
                $plugins_config = $this->censorDeniedPaths($plugins_config, 'plugins', $denied);
            }

            if ($clockwork) {
                $log = $this->grav['log'];
                $clockwork->setStorage(new FileStorage('cache://clockwork'));
                $clockwork->authenticator($this->debuggerAuthenticator());
                if (extension_loaded('xdebug')) {
                    $clockwork->addDataSource(new XdebugDataSource());
                }
                if ($log instanceof Logger) {
                    $clockwork->addDataSource(new MonologDataSource($log));
                }

                $timeline = $clockwork->timeline();
                if ($this->requestTime !== GRAV_REQUEST_TIME) {
                    $event = $timeline->event('Server');
                    $event->finalize($this->requestTime, GRAV_REQUEST_TIME);
                }
                if ($this->currentTime !== GRAV_REQUEST_TIME) {
                    $event = $timeline->event('Loading');
                    $event->finalize(GRAV_REQUEST_TIME, $this->currentTime);
                }
                $event = $timeline->event('Site Setup');
                $event->finalize($this->currentTime, microtime(true));
            }

            if ($debugbar) {
                $debugbar->addCollector(new PhpInfoCollector());
                $debugbar->addCollector(new MessagesCollector());
                if (!$this->censored) {
                    $debugbar->addCollector(new RequestDataCollector());
                }
                $debugbar->addCollector(new TimeDataCollector($this->requestTime));
                $debugbar->addCollector(new MemoryCollector());
                $debugbar->addCollector(new ExceptionsCollector());
                $debugbar->addCollector(new ConfigCollector($censored ?? $system_config, 'Config'));
                $debugbar->addCollector(new ConfigCollector($censored ?? $plugins_config, 'Plugins'));
                $debugbar->addCollector(new ConfigCollector($this->config->get('streams.schemes'), 'Streams'));

                if ($this->requestTime !== GRAV_REQUEST_TIME) {
                    $debugbar['time']->addMeasure('Server', $debugbar['time']->getRequestStartTime(), GRAV_REQUEST_TIME);
                }
                if ($this->currentTime !== GRAV_REQUEST_TIME) {
                    $debugbar['time']->addMeasure('Loading', GRAV_REQUEST_TIME, $this->currentTime);
                }
                $debugbar['time']->addMeasure('Site Setup', $this->currentTime, microtime(true));
            }

            $this->addMessage('Grav v' . GRAV_VERSION . ' - PHP ' . PHP_VERSION);
            $this->config->debug();

            if ($clockwork) {
                $clockwork->info('System Configuration', $censored ?? $system_config);
                $clockwork->info('Plugins Configuration', $censored ?? $plugins_config);
                $clockwork->info('Streams', $this->config->get('streams.schemes'));
            }
        }

        return $this;
    }

    /**
     * Replace the values at the given configuration paths with a marker, so the rest
     * of the tree can still be shown in the debugger.
     *
     * @param array $config
     * @param string $path Dot-notation path of `$config` in the configuration.
     * @param array $denied Dot-notation paths to censor.
     * @return array
     */
    protected function censorDeniedPaths(array $config, string $path, array $denied): array
    {
        if (in_array($path, $denied, true)) {
            return ['CENSORED' => true];
        }

        foreach ($config as $key => $value) {
            $current = $path . '.' . $key;
            if (in_array($current, $denied, true)) {
                $config[$key] = 'CENSORED';
            } elseif (is_array($value)) {
                $config[$key] = $this->censorDeniedPaths($value, $current, $denied);
            }
        }

        return $config;
    }

    /**
     * Whether the current request expects a JSON/AJAX response rather than an
     * HTML page. Used to force the Clockwork provider, since DebugBar's injected
     * HTML toolbar can't render into a JSON response (see init()).
     *
     * Reads $_SERVER directly because the PSR-7 request is not yet built when the
     * debugger initialises.
     *
     * @return bool
     */
    protected function prefersJson(): bool
    {
        if (strcasecmp($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '', 'XMLHttpRequest') === 0) {
            return true;
        }

        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';

        return $accept !== ''
            && str_contains($accept, 'application/json')
            && !str_contains($accept, 'text/html');
    }

    public function finalize(): void
    {
        if ($this->clockwork && $this->enabled) {
            $this->stopProfiling('Profiler Analysis');
            $this->addMeasures();

            $deprecations = $this->getDeprecations();
            $count = count($deprecations);
            if (!$count) {
                return;
            }

            /** @var UserData $userData */
            $userData = $this->clockwork->userData('Deprecated');
            $userData->counters([
                'Deprecated' => count($deprecations)
            ]);
            /*
            foreach ($deprecations as &$deprecation) {
                $d = $deprecation;
                unset($d['message']);
                $this->clockwork->log('deprecated', $deprecation['message'], $d);
            }
            unset($deprecation);
             */

            $userData->table('Your site is using following deprecated features', $deprecations);
        }
    }

    public function logRequest(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (!$this->enabled || !$this->clockwork) {
            return $response;
        }

        $clockwork = $this->clockwork;

        $this->finalize();

        $clockwork->timeline()->finalize($request->getAttribute('request_time'));

        // Credentials are never worth recording. Grav's session cookie value *is*
        // the PHP session id, so a stored copy is a replayable login for anyone who
        // can read the profile back, and the same goes for an API token. Replace
        // them with a marker -- which still shows whether one was sent -- whatever
        // `censored` is set to.
        $censored = 'CENSORED';
        $request = $request
            ->withCookieParams([$censored => ''])
            ->withHeader('cookie', $censored);

        foreach (['authorization', 'x-api-token'] as $header) {
            if ($request->hasHeader($header)) {
                $request = $request->withHeader($header, $censored);
            }
        }

        if ($this->censored) {
            $request = $request
                ->withUploadedFiles([])
                ->withParsedBody([$censored => '']);
        }

        $clockwork->addDataSource(new PsrMessageDataSource($request, $response));

        $clockwork->resolveRequest();
        $clockwork->storeRequest();

        $clockworkRequest = $clockwork->getRequest();

        $response = $response
            ->withHeader('X-Clockwork-Id', $clockworkRequest->id)
            ->withHeader('X-Clockwork-Version', $clockwork::VERSION);

        $response = $response->withHeader('X-Clockwork-Path', Utils::url('/__clockwork/'));

        return $response->withHeader('Server-Timing', ServerTiming::fromRequest($clockworkRequest)->value());
    }


    public function debuggerRequest(RequestInterface $request): Response
    {
        $clockwork = $this->clockwork;

        $headers = [
            'Content-Type' => 'application/json',
            'Grav-Internal-SkipShutdown' => 1
        ];

        $path = $request->getUri()->getPath();

        // Clockwork's own auth handshake: a client POSTs the password here and
        // sends the token it gets back as `X-Clockwork-Auth` on later reads.
        if ($request->getMethod() === 'POST' && str_contains($path, '/__clockwork/auth')) {
            $token = $clockwork->authenticator()->attempt($this->debuggerCredentials($request));

            return new Response($token ? 200 : 403, $headers, json_encode(['token' => $token], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        }

        // This endpoint answers during bootstrap, before plugins, session and
        // accounts exist, so there is no Grav user to authorize against. Every
        // read therefore requires the configured system.debugger.token.
        if (!$this->isDebuggerRequestAuthorized($request)) {
            $configured = (string)$this->config->get('system.debugger.token', '') !== '';
            $response = [
                'message' => $configured
                    ? 'Debugger metadata requires authentication: send the configured `system.debugger.token` as `X-Clockwork-Auth`.'
                    : 'Debugger metadata requires authentication: set `system.debugger.token` and send it as `X-Clockwork-Auth`. Profiler data is unreadable, including from the local machine, until a token is configured.',
                'requires' => $clockwork->authenticator()->requires()
            ];

            return new Response(403, $headers, json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        }

        $clockworkDataUri = '#/__clockwork(?:/(?<id>[0-9-]+))?(?:/(?<direction>(?:previous|next)))?(?:/(?<count>\d+))?#';
        if (preg_match($clockworkDataUri, $path, $matches) === false) {
            $response = ['message' => 'Bad Input'];

            return new Response(400, $headers, json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        }

        $id = $matches['id'] ?? null;
        $direction = $matches['direction'] ?? 'latest';
        $count = $matches['count'] ?? null;

        $storage = $clockwork->getStorage();

        // Nothing profiled yet — a fresh install, or the first request after
        // `bin/grav clear` — means `cache://clockwork/index` does not exist, and
        // Clockwork's FileStorage fopen()s it unguarded. That warning becomes an
        // ErrorException under the error handler, so a request that should just
        // report "no data yet" came back as a 500 instead of the 404 below.
        try {
            if ($direction === 'previous') {
                $data = $storage->previous($id, $count);
            } elseif ($direction === 'next') {
                $data = $storage->next($id, $count);
            } elseif ($direction === 'latest' || $id === 'latest') {
                $data = $storage->latest();
            } else {
                $data = $storage->find($id);
            }
        } catch (Throwable) {
            $data = null;
        }

        // `latest()` returns false rather than null on empty storage, which
        // extendRequest() would reject on its `?Request` parameter.
        if ($data && preg_match('#(?<id>[0-9-]+|latest)/extended#', $path)) {
            $clockwork->extendRequest($data);
        }

        if (!$data) {
            $response = ['message' => 'Not Found'];

            return new Response(404, $headers, json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        }

        $data = is_array($data) ? array_map(static fn($item) => $item->toArray(), $data) : $data->toArray();

        return new Response(200, $headers, json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    /**
     * Authenticator guarding the `/__clockwork/` metadata endpoint.
     *
     * Clockwork's default is a NullAuthenticator, which waves every caller
     * through. When no `system.debugger.token` is configured we hand back an
     * authenticator holding an unguessable one-shot secret, and reads fail closed.
     *
     * @return AuthenticatorInterface
     */
    protected function debuggerAuthenticator(): AuthenticatorInterface
    {
        $token = (string)$this->config->get('system.debugger.token', '');

        return new SimpleAuthenticator($token !== '' ? $token : bin2hex(random_bytes(32)));
    }

    /**
     * Whether the caller may read stored profiler metadata.
     *
     * @param RequestInterface $request
     * @return bool
     */
    protected function isDebuggerRequestAuthorized(RequestInterface $request): bool
    {
        $token = (string)$this->config->get('system.debugger.token', '');
        $presented = $request->getHeaderLine('X-Clockwork-Auth');

        // The TCP peer may be a same-host HTTP reverse proxy, so REMOTE_ADDR being
        // loopback does not prove that the client is local. Fail closed unless the
        // operator configured a token and the caller supplied a valid credential.
        if ($token === '' || $presented === '') {
            return false;
        }

        // Accept the raw token (scripts, same-origin admin clients) as well as the
        // hashed one Clockwork's extension gets back from /__clockwork/auth.
        if (hash_equals($token, $presented)) {
            return true;
        }

        // The authenticator checks with password_verify($token, $presented), which
        // runs whatever algorithm, cost and memory the presented hash names. This
        // runs before any login, so only hand it a hash with the parameters its own
        // attempt() issues: the caller must not choose the amount of work.
        return !password_needs_rehash($presented, PASSWORD_DEFAULT)
            && $this->clockwork->authenticator()->check($presented) === true;
    }

    /**
     * Credentials posted to `/__clockwork/auth`.
     *
     * @param RequestInterface $request
     * @return array
     */
    protected function debuggerCredentials(RequestInterface $request): array
    {
        // The Clockwork browser extension posts the password as multipart/form-data,
        // which only ever shows up in the parsed body ($_POST), never as a raw JSON
        // or query-string body. Read that first, then fall back to the raw body for
        // scripts posting JSON or application/x-www-form-urlencoded.
        $data = $request instanceof ServerRequestInterface ? $request->getParsedBody() : null;
        if (!is_array($data) || $data === []) {
            $body = (string)$request->getBody();
            try {
                $data = JsonBody::decode($body);
            } catch (JsonException|LengthException) {
                $data = null;
            }
            if (!is_array($data)) {
                $data = [];
                if (!str_contains($body, "\0")) {
                    parse_str($body, $data);
                }
            }
        }
        if ($data === [] && !empty($_POST)) {
            $data = $_POST;
        }

        return [
            'username' => (string)($data['username'] ?? ''),
            'password' => (string)($data['password'] ?? '')
        ];
    }

    /**
     * Whether the request came from the machine Grav itself runs on.
     *
     * Reads REMOTE_ADDR only, on purpose: the `system.http_x_forwarded` headers
     * are supplied by the client and would let anyone claim to be local.
     *
     * @param RequestInterface $request
     * @return bool
     */
    protected function isLoopbackRequest(RequestInterface $request): bool
    {
        $remote = $request instanceof ServerRequestInterface
            ? ($request->getServerParams()['REMOTE_ADDR'] ?? '')
            : ($_SERVER['REMOTE_ADDR'] ?? '');

        return in_array($remote, ['127.0.0.1', '::1'], true);
    }

    /**
     * @return void
     */
    /**
     * Emit a one-line summary of how the pages index was served this request.
     *
     * Only reports when the pages service was actually built (so it never
     * forces a build just to inspect it), and only once per request.
     *
     * @return void
     */
    protected function addPagesIndexInfo(): void
    {
        if (!$this->enabled || $this->pages_index_info_added) {
            return;
        }

        // Never trigger a pages build just to report on it.
        if (!$this->grav->initialized('pages')) {
            return;
        }

        $this->pages_index_info_added = true;

        $stats = $this->grav['pages']->getIndexStats();
        $mode = $stats['mode'] ?? 'blob';

        if ($mode === 'flex') {
            $this->addMessage('Pages index: flex', 'info');

            return;
        }

        $total = (int)($stats['total'] ?? 0);
        $hydrated = (int)($stats['hydrated'] ?? 0);

        if ($mode === 'lazy') {
            $percent = $total > 0 ? round($hydrated / $total * 100) : 0;
            $message = sprintf(
                'Pages index: lazy [%s] - hydrated %d / %d pages (%d%%)',
                $stats['engine'] ?? '?',
                $hydrated,
                $total,
                $percent
            );
            if ($total > 0 && $hydrated >= $total) {
                $message .= ' - this request touches every page, so lazy loading saves no memory here';
            }
        } else {
            $message = sprintf('Pages index: standard cache blob - %d pages', $total);
        }

        $this->addMessage($message, 'info');
    }

    protected function addMeasures(): void
    {
        $this->addPagesIndexInfo();

        if (!$this->enabled) {
            return;
        }

        $nowTime = microtime(true);
        $clkTimeLine = $this->clockwork ? $this->clockwork->timeline() : null;
        $debTimeLine = $this->debugbar ? $this->debugbar['time'] : null;
        foreach ($this->timers as $name => $data) {
            $description = $data[0];
            $startTime = $data[1] ?? null;
            $endTime = $data[2] ?? $nowTime;
            if ($clkTimeLine) {
                $event = $clkTimeLine->event($description);
                $event->finalize($startTime, $endTime);
            } elseif ($debTimeLine) {
                if ($endTime - $startTime < 0.001) {
                    continue;
                }

                $debTimeLine->addMeasure($description ?? $name, $startTime, $endTime);
            }
        }
        $this->timers = [];
    }

    /**
     * Set/get the enabled state of the debugger
     *
     * @param bool|null $state If null, the method returns the enabled value. If set, the method sets the enabled state
     * @return bool
     */
    public function enabled($state = null)
    {
        if ($state !== null) {
            $this->enabled = (bool)$state;
        }

        return $this->enabled;
    }

    /**
     * Whether Flex should wrap each rendered object and collection in an HTML comment
     * naming it, so the source of a block can be found in the page markup.
     *
     * Off unless the debugger is on and `system.debugger.flex_render_hints` is enabled,
     * and never for a non-HTML response (JSON, RSS, Atom, XML, Markdown), where a
     * comment marker corrupts the output.
     *
     * @return bool
     */
    public function flexRenderHints(): bool
    {
        if (!$this->enabled || !$this->config || !$this->config->get('system.debugger.flex_render_hints', false)) {
            return false;
        }

        $page = $this->grav->offsetExists('page') ? $this->grav['page'] : null;
        $format = $page instanceof PageInterface ? $page->templateFormat() : Utils::getPageFormat();

        return $format === 'html';
    }

    /**
     * Add the debugger assets to the Grav Assets
     *
     * @return $this
     */
    public function addAssets()
    {
        if ($this->enabled) {
            // Only add assets if Page is HTML
            $page = $this->grav['page'];
            if ($page->templateFormat() !== 'html') {
                return $this;
            }

            /** @var Assets $assets */
            $assets = $this->grav['assets'];

            // Clockwork specific assets
            if ($this->clockwork) {
                if ($this->config->get('plugins.clockwork-web.enabled')) {
                    $route = Utils::url($this->grav['config']->get('plugins.clockwork-web.route'));
                } else {
                    $route = 'https://github.com/getgrav/grav-plugin-clockwork-web';
                }
                $assets->addCss('/system/assets/debugger/clockwork.css');
                $assets->addJs('/system/assets/debugger/clockwork.js', [
                    'id' => 'clockwork-script',
                    'data-route' => $route,
                    'pipeline' => false
                ]);
            }


            // Debugbar specific assets
            if ($this->debugbar) {
                // Add jquery library
                $assets->add('jquery', 101);

                $this->renderer = $this->debugbar->getJavascriptRenderer();
                $this->renderer->setIncludeVendors(false);

                [$css_files, $js_files] = $this->renderer->getAssets(null, JavascriptRenderer::RELATIVE_URL);

                foreach ((array)$css_files as $css) {
                    $assets->addCss($css);
                }

                $assets->addCss('/system/assets/debugger/phpdebugbar.css', ['loading' => 'inline']);

                foreach ((array)$js_files as $js) {
                    $assets->addJs($js);
                }
            }
        }

        return $this;
    }

    /**
     * @param int $limit
     * @return array
     */
    public function getCaller($limit = 2)
    {
        $trace = debug_backtrace(false, $limit);

        return array_pop($trace);
    }

    /**
     * Adds a data collector
     *
     * @param DataCollectorInterface $collector
     * @return $this
     * @throws DebugBarException
     */
    public function addCollector($collector)
    {
        if ($this->debugbar && !$this->debugbar->hasCollector($collector->getName())) {
            $this->debugbar->addCollector($collector);
        }

        return $this;
    }

    /**
     * Returns a data collector
     *
     * @param string $name
     * @return DataCollectorInterface|null
     * @throws DebugBarException
     */
    public function getCollector($name)
    {
        if ($this->debugbar && $this->debugbar->hasCollector($name)) {
            return $this->debugbar->getCollector($name);
        }

        return null;
    }

    /**
     * Displays the debug bar
     *
     * @return $this
     */
    public function render()
    {
        if ($this->enabled && $this->debugbar) {
            // The bar is HTML injected into the response body, and the renderer that
            // produces it only exists once addAssets() has run -- so there is nothing
            // to inject on a response that never got that far. Test for that before
            // asking for `page`: a request that returns early from InitializeProcessor
            // (the trailing slash redirect, for one) never resolved a page, and
            // resolving one here would build the pages index and run the
            // onPageFallBackUrl hooks this late, against plugin services that
            // onPluginsInitialized never got to register -- Login's `user` among them.
            if (!$this->renderer || !$this->grav->initialized('page')) {
                return $this;
            }

            // Only render the bar if the page is HTML.
            $page = $this->grav['page'];
            if (!$page instanceof PageInterface || $page->templateFormat() !== 'html') {
                return $this;
            }

            $this->addMeasures();
            $this->addDeprecations();

            echo $this->renderer->render();
        }

        return $this;
    }

    /**
     * Sends the data through the HTTP headers
     *
     * @return $this
     */
    public function sendDataInHeaders()
    {
        if ($this->enabled && $this->debugbar) {
            $this->addMeasures();
            $this->addDeprecations();
            $this->debugbar->sendDataInHeaders();
        }

        return $this;
    }

    /**
     * Returns collected debugger data.
     *
     * @return array|null
     */
    public function getData()
    {
        if (!$this->enabled || !$this->debugbar) {
            return null;
        }

        $this->addMeasures();
        $this->addDeprecations();
        $this->timers = [];

        return $this->debugbar->getData();
    }

    /**
     * Hierarchical Profiler support.
     *
     * @param callable $callable
     * @param string|null $message
     * @return mixed
     */
    public function profile(callable $callable, ?string $message = null)
    {
        $this->startProfiling();
        $response = $callable();
        $this->stopProfiling($message);

        return $response;
    }

    public function addTwigProfiler(Environment $twig): void
    {
        $clockwork = $this->getClockwork();
        if ($clockwork) {
            $source = new TwigClockworkDataSource($twig);
            $source->listenToEvents();
            $clockwork->addDataSource($source);
        }
    }

    /**
     * Start profiling code.
     *
     * @return void
     */
    public function startProfiling(): void
    {
        if ($this->enabled && extension_loaded('tideways_xhprof')) {
            $this->profiling++;
            if ($this->profiling === 1) {
                // @phpstan-ignore-next-line
                \tideways_xhprof_enable(TIDEWAYS_XHPROF_FLAGS_NO_BUILTINS);
            }
        }
    }

    /**
     * Stop profiling code. Returns profiling array or null if profiling couldn't be done.
     *
     * @param string|null $message
     * @return array|null
     */
    public function stopProfiling(?string $message = null): ?array
    {
        $timings = null;
        if ($this->enabled && extension_loaded('tideways_xhprof')) {
            $profiling = $this->profiling - 1;
            if ($profiling === 0) {
                // @phpstan-ignore-next-line
                $timings = \tideways_xhprof_disable();
                $timings = $this->buildProfilerTimings($timings);

                if ($this->clockwork) {
                    /** @var UserData $userData */
                    $userData = $this->clockwork->userData('Profiler');
                    $userData->counters([
                        'Calls' => count($timings)
                    ]);
                    $userData->table('Profiler', $timings);
                } else {
                    $this->addMessage($message ?? 'Profiler Analysis', 'debug', $timings);
                }
            }
            $this->profiling = max(0, $profiling);
        }

        return $timings;
    }

    /**
     * @param array $timings
     * @return array
     */
    protected function buildProfilerTimings(array $timings): array
    {
        // Filter method calls which take almost no time.
        $timings = array_filter($timings, fn($value) => $value['wt'] > 50);

        uasort($timings, fn(array $a, array $b) => $b['wt'] <=> $a['wt']);

        $table = [];
        foreach ($timings as $key => $timing) {
            $parts = explode('==>', (string) $key);
            $method = $this->parseProfilerCall(array_pop($parts));
            $context = $this->parseProfilerCall(array_pop($parts));

            // Skip redundant method calls.
            if ($context === 'Grav\Framework\RequestHandler\RequestHandler::handle()') {
                continue;
            }

            // Do not profile library calls.
            if (!str_starts_with((string) $context, 'Grav\\')) {
                continue;
            }

            $table[] = [
                'Context' => $context,
                'Method' => $method,
                'Calls' => $timing['ct'],
                'Time (ms)' => $timing['wt'] / 1000,
            ];
        }

        return $table;
    }

    /**
     * @param string|null $call
     * @return mixed|string|null
     */
    protected function parseProfilerCall(?string $call)
    {
        if (null === $call) {
            return '';
        }
        if (strpos($call, '@')) {
            [$call,] = explode('@', $call);
        }
        if (strpos($call, '::')) {
            [$class, $call] = explode('::', $call);
        }

        if (!isset($class)) {
            return $call;
        }

        // It is also possible to display twig files, but they are being logged in views.
        /*
        if (strpos($class, '__TwigTemplate_') === 0 && class_exists($class)) {
            $env = new Environment();
            / ** @var Template $template * /
            $template = new $class($env);

            return $template->getTemplateName();
        }
        */

        return "{$class}::{$call}()";
    }

    /**
     * Start a timer with an associated name and description
     *
     * @param string      $name
     * @param string|null $description
     * @return $this
     */
    public function startTimer($name, $description = null)
    {
        // Timers must collect before init() has read the config; after that,
        // a disabled debugger skips the bookkeeping (every processor calls this).
        if ($this->decided && !$this->enabled) {
            return $this;
        }

        $this->timers[$name] = [$description, microtime(true)];

        return $this;
    }

    /**
     * Stop the named timer
     *
     * @param string $name
     * @return $this
     */
    public function stopTimer($name)
    {
        if ($this->decided && !$this->enabled) {
            return $this;
        }

        if (isset($this->timers[$name])) {
            $endTime = microtime(true);
            $this->timers[$name][] = $endTime;
        }

        return $this;
    }

    /**
     * Dump variables into the Messages tab of the Debug Bar
     *
     * @param string $label
     * @param mixed|bool $isString
     * @return $this
     */
    public function addMessage(mixed $message, $label = 'info', $isString = true)
    {
        if ($this->enabled) {
            if ($this->censored) {
                if (!is_scalar($message)) {
                    $message = 'CENSORED';
                }
                if (!is_scalar($isString)) {
                    $isString = ['CENSORED'];
                }
            }

            if ($this->debugbar) {
                if (is_array($isString)) {
                    $message = $isString;
                    $isString = false;
                } elseif (is_string($isString)) {
                    $message = $isString;
                    $isString = true;
                }
                $this->debugbar['messages']->addMessage($message, $label, $isString);
            }

            if ($this->clockwork) {
                $context = $isString;
                if (!is_scalar($message)) {
                    $context = $message;
                    $message = gettype($context);
                }
                if (is_bool($context)) {
                    $context = [];
                } elseif (!is_array($context)) {
                    $type = gettype($context);
                    $context = [$type => $context];
                }

                $this->clockwork->log($label, $message, $context);
            }
        }

        return $this;
    }

    /**
     * @param string $name
     * @param object $event
     * @param EventDispatcherInterface $dispatcher
     * @param float|null $time
     * @return $this
     */
    public function addEvent(string $name, $event, EventDispatcherInterface $dispatcher, ?float $time = null)
    {
        if ($this->enabled && $this->clockwork) {
            $time ??= microtime(true);
            $duration = (microtime(true) - $time) * 1000;

            $data = null;
            if ($event && str_starts_with($name, 'onUserLog')) {
                // Login and logout events carry the submitted password and the account
                // with its password hash: a stored profile only records whose it was.
                $user = $event instanceof ArrayAccess ? ($event['user'] ?? null) : null;
                $data = ['username' => is_object($user) ? ($user->username ?? null) : null];
            } elseif ($event && method_exists($event, '__debugInfo')) {
                $data = $event;
            }

            $listeners = [];
            foreach ($dispatcher->getListeners($name) as $listener) {
                $listeners[] = $this->resolveCallable($listener);
            }

            $this->clockwork->addEvent($name, $data, $time, ['listeners' => $listeners, 'duration' => $duration]);
        }

        return $this;
    }

    /**
     * Dump exception into the Messages tab of the Debug Bar
     *
     * @param Throwable $e
     * @return Debugger
     */
    public function addException(Throwable $e)
    {
        if ($this->initialized && $this->enabled) {
            if ($this->debugbar) {
                $this->debugbar['exceptions']->addThrowable($e);
            }

            if ($this->clockwork) {
                /** @var UserData $exceptions */
                $exceptions = $this->clockwork->userData('Exceptions');
                $exceptions->data(['message' => $e->getMessage()]);

                $this->clockwork->alert($e->getMessage(), ['exception' => $e]);
            }
        }

        return $this;
    }

    /**
     * @return void
     */
    public function setErrorHandler()
    {
        $this->errorHandler = set_error_handler(
            $this->deprecatedErrorHandler(...)
        );
    }

    /**
     * @param int $errno
     * @param string $errstr
     * @param string $errfile
     * @param int $errline
     * @return bool
     */
    public function deprecatedErrorHandler($errno, $errstr, $errfile, $errline)
    {
        if ($errno !== E_USER_DEPRECATED && $errno !== E_DEPRECATED) {
            if ($this->errorHandler) {
                return call_user_func($this->errorHandler, $errno, $errstr, $errfile, $errline);
            }

            return true;
        }

        if (!$this->enabled) {
            return true;
        }

        // Figure out error scope from the error.
        $scope = 'unknown';
        if (stripos($errstr, 'grav') !== false) {
            $scope = 'grav';
        } elseif (str_contains($errfile, '/twig/')) {
            $scope = 'twig';
            // TODO: remove when upgrading to Twig 2+
            if (str_contains($errstr, '#[\ReturnTypeWillChange]') || str_contains($errstr, 'Passing null to parameter')) {
                return true;
            }
        } elseif (stripos($errfile, '/yaml/') !== false) {
            $scope = 'yaml';
        } elseif (str_contains($errfile, '/vendor/')) {
            $scope = 'vendor';
        }

        // Clean up backtrace to make it more useful.
        $backtrace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT);

        // Skip current call.
        array_shift($backtrace);

        // Find yaml file where the error happened.
        if ($scope === 'yaml') {
            foreach ($backtrace as $current) {
                if (isset($current['args'])) {
                    foreach ($current['args'] as $arg) {
                        if ($arg instanceof SplFileInfo) {
                            $arg = $arg->getPathname();
                        }
                        if (is_string($arg) && preg_match('/.+\.(yaml|md)$/i', $arg)) {
                            $errfile = $arg;
                            $errline = 0;

                            break 2;
                        }
                    }
                }
            }
        }

        // Filter arguments.
        $cut = 0;
        $previous = null;
        $templateLocation = null;
        foreach ($backtrace as $i => &$current) {
            if (isset($current['args'])) {
                $args = [];
                foreach ($current['args'] as $arg) {
                    if (is_string($arg)) {
                        $arg = "'" . $arg . "'";
                        if (mb_strlen($arg) > 100) {
                            $arg = 'string';
                        }
                    } elseif (is_bool($arg)) {
                        $arg = $arg ? 'true' : 'false';
                    } elseif (is_scalar($arg)) {
                        $arg = $arg;
                    } elseif (is_object($arg)) {
                        $arg = $arg::class . ' $object';
                    } elseif (is_array($arg)) {
                        $arg = '$array';
                    } else {
                        $arg = '$object';
                    }

                    $args[] = $arg;
                }
                $current['args'] = $args;
            }

            $object = $current['object'] ?? null;
            unset($current['object']);

            $reflection = null;
            if ($object instanceof TemplateWrapper) {
                $reflection = new ReflectionObject($object);
                $property = $reflection->getProperty('template');
                $object = $property->getValue($object);
            }

            if ($object instanceof Template) {
                $file = $current['file'] ?? null;
                // Twig can invoke generated templates through vendor frames
                // that are removed below. Keep their source location so notices
                // from different templates are not grouped at the PHP helper.
                if ($templateLocation === null && $object->getSourceContext()->getPath()) {
                    $templateLine = 1;
                    foreach ($object->getDebugInfo() as $codeLine => $sourceLine) {
                        if ($codeLine <= ($previous['line'] ?? $current['line'] ?? 0)) {
                            $templateLine = $sourceLine;
                            break;
                        }
                    }
                    $templateLocation = ['file' => $object->getSourceContext()->getPath(), 'line' => $templateLine];
                }

                if (preg_match('`(Template.php|TemplateWrapper.php)$`', (string) $file)) {
                    $current = null;
                    continue;
                }

                $debugInfo = $object->getDebugInfo();

                $line = 1;
                if (!$reflection) {
                    foreach ($debugInfo as $codeLine => $templateLine) {
                        if ($codeLine <= $current['line']) {
                            $line = $templateLine;
                            break;
                        }
                    }
                }

                $src = $object->getSourceContext();
                //$code = preg_split('/\r\n|\r|\n/', $src->getCode());
                //$current['twig']['twig'] = trim($code[$line - 1]);
                $current['twig']['file'] = $src->getPath();
                $current['twig']['line'] = $line;

                $prevFile = $previous['file'] ?? null;
                if ($prevFile && $file === $prevFile) {
                    $prevLine = $previous['line'];

                    $line = 1;
                    foreach ($debugInfo as $codeLine => $templateLine) {
                        if ($codeLine <= $prevLine) {
                            $line = $templateLine;
                            break;
                        }
                    }

                    //$previous['twig']['twig'] = trim($code[$line - 1]);
                    $previous['twig']['file'] = $src->getPath();
                    $previous['twig']['line'] = $line;
                }

                $cut = $i;
            } elseif ($object instanceof ProcessorInterface) {
                $cut = $cut ?: $i;
                break;
            }

            $previous = &$backtrace[$i];
        }
        unset($current);

        if ($cut) {
            $backtrace = array_slice($backtrace, 0, $cut + 1);
        }
        $backtrace = array_values(array_filter($backtrace));

        // Skip vendor libraries and the method where error was triggered.
        foreach ($backtrace as $i => $current) {
            if (!isset($current['file'])) {
                continue;
            }
            if (str_contains($current['file'], '/vendor/')) {
                $cut = $i + 1;
                continue;
            }
            if (isset($current['function']) && ($current['function'] === 'user_error' || $current['function'] === 'trigger_error')) {
                $cut = $i + 1;
                continue;
            }

            break;
        }

        if ($cut) {
            $backtrace = array_slice($backtrace, $cut);
        }
        $backtrace = array_values(array_filter($backtrace));

        $current = reset($backtrace);

        // If the issue happened inside twig file, change the file and line to match that file.
        $location = $current['twig'] ?? $templateLocation;
        $file = $location['file'] ?? '';
        if ($file) {
            $errfile = $file;
            $errline = $location['line'] ?? 0;
        }

        $deprecation = [
            'scope' => $scope,
            'message' => $errstr,
            'file' => $errfile,
            'line' => $errline,
            'trace' => $backtrace,
            'count' => 1
        ];

        // Keep one trace per source location. A page-tree rebuild can emit the
        // same notice thousands of times; retaining and rendering every trace
        // can make the debug response much larger than the page itself. Resolve
        // YAML and Twig locations above before grouping, so different source
        // documents are still reported separately.
        $key = serialize([$scope, $errstr, $errfile, $errline]);
        if (isset($this->deprecations[$key])) {
            ++$this->deprecations[$key]['count'];
        } else {
            $this->deprecations[$key] = $deprecation;
        }

        // Do not pass forward.
        return true;
    }

    /**
     * @return array
     */
    protected function getDeprecations(): array
    {
        if (!$this->deprecations) {
            return [];
        }

        $list = [];
        /** @var array $deprecated */
        foreach ($this->deprecations as $deprecated) {
            $list[] = $this->getDepracatedMessage($deprecated)[0];
        }

        return $list;
    }

    /**
     * @return void
     * @throws DebugBarException
     */
    protected function addDeprecations()
    {
        if (!$this->deprecations) {
            return;
        }

        $collector = new MessagesCollector('deprecated');
        $this->addCollector($collector);
        $collector->addMessage('Your site is using following deprecated features:');

        /** @var array $deprecated */
        foreach ($this->deprecations as $deprecated) {
            [$message, $scope] = $this->getDepracatedMessage($deprecated);

            $collector->addMessage($message, $scope);
        }
    }

    /**
     * @param array $deprecated
     * @return array
     */
    protected function getDepracatedMessage($deprecated)
    {
        $scope = $deprecated['scope'];

        $trace = [];
        if (isset($deprecated['trace'])) {
            foreach ($deprecated['trace'] as $current) {
                $class = $current['class'] ?? '';
                $type = $current['type'] ?? '';
                $function = $this->getFunction($current);
                if (isset($current['file'])) {
                    $current['file'] = str_replace(GRAV_ROOT . '/', '', $current['file']);
                }

                unset($current['class'], $current['type'], $current['function'], $current['args']);

                if (isset($current['twig'])) {
                    $trace[] = $current['twig'];
                } else {
                    $trace[] = ['call' => $class . $type . $function] + $current;
                }
            }
        }

        $array = [
            'message' => $deprecated['message'],
            'file' => $deprecated['file'],
            'line' => $deprecated['line'],
            'count' => $deprecated['count'] > 1 ? $deprecated['count'] : null,
            'trace' => $trace
        ];

        return [
            array_filter($array),
            $scope
        ];
    }

    /**
     * @param array $trace
     * @return string
     */
    protected function getFunction($trace)
    {
        if (!isset($trace['function'])) {
            return '';
        }

        return $trace['function'] . '(' . implode(', ', $trace['args'] ?? []) . ')';
    }

    /**
     * @param callable $callable
     * @return string
     */
    protected function resolveCallable(callable $callable)
    {
        if (is_array($callable)) {
            return $callable[0]::class . '->' . $callable[1] . '()';
        }

        return 'unknown';
    }
}
