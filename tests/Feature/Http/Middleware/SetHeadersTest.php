<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Deprecator\Deprecator;
use CraftCms\Cms\Http\CacheControl;
use CraftCms\Cms\Http\Middleware\HandleTokenRequest;
use CraftCms\Cms\Http\Middleware\SetHeaders;
use CraftCms\Cms\Http\ResponseHeaders as ResponseHeaderAccumulator;
use CraftCms\Cms\RouteToken\RouteTokens;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\View\TemplateManager;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->generalConfig = Cms::config();
    $this->responseHeaders = app(ResponseHeaderAccumulator::class);
    $this->middleware = app(SetHeaders::class);

    Route::get('/test-response-headers', function () {
        if (($value = request()->query('value')) !== null) {
            ResponseHeaders::set('X-Test', $value);
        }

        return response('');
    })->middleware(SetHeaders::class);
});

it('passes through non-Response values', function () {
    $request = Request::create('foo');

    $result = $this->middleware->handle($request, fn (): string => 'bar');

    expect($result)->toBe('bar');
});

it('sets X-Robots-Tag header for CP requests', function () {
    $request = Request::create('/'.Cms::config()->routing->cpTrigger);
    $request->setMethod('GET');

    $response = $this->middleware->handle($request, fn (): Response => new Response);

    expect($response->headers->get('X-Robots-Tag'))->toBe('none');
});

it('sets Content-Security-Policy header for CP requests', function () {
    $request = Request::create('/'.Cms::config()->routing->cpTrigger);
    $request->setMethod('GET');

    $response = $this->middleware->handle($request, fn (): Response => new Response);

    expect($response->headers->get('Content-Security-Policy'))->toBe("frame-ancestors 'self'");
});

it('sets X-Frame-Options header for CP requests', function () {
    $request = Request::create('/'.Cms::config()->routing->cpTrigger);
    $request->setMethod('GET');

    $response = $this->middleware->handle($request, fn (): Response => new Response);

    expect($response->headers->get('X-Frame-Options'))->toBe('SAMEORIGIN');
});

it('sets X-Content-Type-Options header for CP requests', function () {
    $request = Request::create('/'.Cms::config()->routing->cpTrigger);
    $request->setMethod('GET');

    $response = $this->middleware->handle($request, fn (): Response => new Response);

    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
});

it('sets X-Robots-Tag header when disallowRobots is true', function () {
    $this->generalConfig->disallowRobots();

    $request = Request::create('foo');

    $response = $this->middleware->handle($request, fn (): Response => new Response);

    expect($response->headers->get('X-Robots-Tag'))->toBe('none');
});

it('sets X-Robots-Tag header for token requests', function (bool $inHeader) {
    Route::middleware(['web', 'craft'])->get('token-page', fn (): string => 'page');
    $token = app(RouteTokens::class)->createToken('token-page');

    $response = $inHeader
        ? $this->get('/', [HandleTokenRequest::TOKEN_HEADER => $token])
        : $this->get('/?'.Cms::config()->routing->tokenParam.'='.$token);

    expect($response->assertOk()->headers->get('X-Robots-Tag'))->toBe('none');
})->with([
    'token param' => false,
    'token header' => true,
]);

it('does not set X-Robots-Tag header for normal site requests', function () {
    $this->generalConfig->disallowRobots(false);

    $request = Request::create('foo');

    $response = $this->middleware->handle($request, fn (): Response => new Response);

    expect($response->headers->has('X-Robots-Tag'))->toBeFalse();
});

it('does not set security headers for site requests', function () {
    $this->generalConfig->disallowRobots(false);

    $request = Request::create('foo');

    $response = $this->middleware->handle($request, fn (): Response => new Response);

    expect($response->headers->has('Content-Security-Policy'))->toBeFalse();
    expect($response->headers->has('X-Frame-Options'))->toBeFalse();
    expect($response->headers->has('X-Content-Type-Options'))->toBeFalse();
});

it('removes the powered-by header when disabled', function () {
    $this->generalConfig->sendPoweredByHeader(false);

    $response = $this->middleware->handle(Request::create('/'), fn (): Response => new Response(headers: ['X-Powered-By' => 'Foo']));

    expect($response->headers->has('X-Powered-By'))->toBeFalse();
});

it('adds the powered-by header when enabled', function () {
    $this->generalConfig->sendPoweredByHeader();

    $response = $this->middleware->handle(Request::create('/'), fn (): Response => new Response);

    expect($response->headers->get('X-Powered-By'))->toBe('Craft CMS');
});

it('appends the powered-by header to existing values', function () {
    $this->generalConfig->sendPoweredByHeader();

    $response = $this->middleware->handle(Request::create('/'), fn (): Response => new Response(headers: ['X-Powered-By' => 'Foo']));

    expect($response->headers->get('X-Powered-By'))->toBe('Foo,Craft CMS');
});

it('applies request-scoped headers', function () {
    $this->responseHeaders->set('X-Test', 'value');

    $response = $this->middleware->handle(Request::create('/'), fn (): Response => new Response);

    expect($response->headers->get('X-Test'))->toBe('value');
});

it('applies request-scoped response changes in the order they were set', function () {
    $this->responseHeaders->add('X-Test', 'header');
    $this->responseHeaders->modify(function (Response $response) {
        $response->setStatusCode(418);
        $response->headers->set('X-Test', $response->headers->get('X-Test').' then callback');
    });

    $response = $this->middleware->handle(Request::create('/'), fn (): Response => new Response);

    expect($response->getStatusCode())->toBe(418)
        ->and($response->headers->get('X-Test'))->toBe('header then callback');
});

it('preserves request-scoped header order and duplicate values', function () {
    $this->responseHeaders->set('X-Test', 'first', false);
    $this->responseHeaders->set('X-Test', 'second', false);

    $response = $this->middleware->handle(Request::create('/'), fn (): Response => new Response);

    expect($response->headers->all('X-Test'))->toBe(['first', 'second']);
});

it('replaces request-scoped header values by default', function () {
    $this->responseHeaders->set('X-Test', 'first');
    $this->responseHeaders->set('X-Test', 'second');

    $response = $this->middleware->handle(Request::create('/'), fn (): Response => new Response);

    expect($response->headers->all('X-Test'))->toBe(['second']);
});

it('applies request-scoped cache settings', function () {
    $this->responseHeaders->setCache(60);

    $response = $this->middleware->handle(Request::create('/'), fn (): Response => new Response);

    expect($response->headers->get('Cache-Control'))->toBe('max-age=60, public');
});

it('applies cache settings in the order they were set, so the last one wins', function (Closure $setHeaders, string $cacheControl) {
    $setHeaders($this->responseHeaders);

    $response = $this->middleware->handle(Request::create('/'), fn (): Response => new Response);

    expect($response->headers->get('Cache-Control'))->toBe($cacheControl);
})->with([
    'cache after no-cache' => [function (ResponseHeaderAccumulator $headers) {
        $headers->noCache();
        $headers->setCache(60);
    }, 'max-age=60, public'],
    'no-cache after cache' => [function (ResponseHeaderAccumulator $headers) {
        $headers->setCache(60);
        $headers->noCache();
    }, 'must-revalidate, no-cache, no-store, private'],
    'header after cache' => [function (ResponseHeaderAccumulator $headers) {
        $headers->cacheControl()->setSharedMaxAge(60);
        $headers->set('Cache-Control', 'private');
    }, 'private'],
    'preventCaching() after cache' => [function (ResponseHeaderAccumulator $headers) {
        $headers->cacheControl()->setPublic()->setSharedMaxAge(60)->setStaleWhileRevalidate(30);
        $headers->cacheControl()->preventCaching();
    }, 'no-store, private'],
]);

it('replaces the cache headers of any response with preventCaching()', function () {
    $response = response()->download(__FILE__);
    $response->setMaxAge(3600)->setSharedMaxAge(600);

    expect(ResponseHeaders::preventCaching($response))->toBe($response)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
});

it('applies default cache directives only when nothing else sets a cache policy', function (Closure $setHeaders, Closure $response, string $cacheControl) {
    $this->responseHeaders->cacheControl(default: true)->setPublic()->setSharedMaxAge(600);
    $setHeaders($this->responseHeaders);

    $response = $this->middleware->handle(Request::create('/'), $response);

    expect($response->headers->get('Cache-Control'))->toBe($cacheControl);
})->with([
    'nothing else' => [fn (): null => null, fn (): Response => new Response, 'public, s-maxage=600'],
    'only validators and Vary set' => [
        fn (ResponseHeaderAccumulator $headers): CacheControl => $headers->cacheControl()->setEtag('abc')->setLastModified(now())->setVary('Accept'),
        fn (): Response => new Response,
        'public, s-maxage=600',
    ],
    'directives set' => [fn (ResponseHeaderAccumulator $headers): CacheControl => $headers->cacheControl()->setMaxAge(60), fn (): Response => new Response, 'max-age=60, private'],
    'no-cache set to match the implicit header' => [
        fn (ResponseHeaderAccumulator $headers): CacheControl => $headers->cacheControl()->setNoCache()->setPrivate(),
        fn (): Response => new Response,
        'no-cache, private',
    ],
    'only validators passed to setCache()' => [
        fn (ResponseHeaderAccumulator $headers): CacheControl => $headers->cacheControl()->setCache(['etag' => 'abc', 'max_age' => null]),
        fn (): Response => new Response,
        'public, s-maxage=600',
    ],
    'Cache-Control header set' => [fn (ResponseHeaderAccumulator $headers) => $headers->set('Cache_Control', 'no-cache, private'), fn (): Response => new Response, 'no-cache, private'],
    'Expires header set' => [fn (ResponseHeaderAccumulator $headers) => $headers->set('Expires', 'Thu, 01 Jan 1970 00:00:00 GMT'), fn (): Response => new Response, 'private, must-revalidate'],
    'redirect' => [fn (): null => null, fn (): RedirectResponse => new RedirectResponse('/login'), 'no-cache, private'],
    'Expires header set by the controller' => [fn (): null => null, fn (): Response => new Response(headers: ['Expires' => 'Thu, 01 Jan 1970 00:00:00 GMT']), 'private, must-revalidate'],
    'header set by the controller' => [fn (): null => null, fn (): Response => new Response(headers: ['Cache-Control' => 'max-age=30']), 'max-age=30, private'],
    'controller header matching Symfony’s default' => [fn (): null => null, fn (): Response => new Response(headers: ['Cache-Control' => 'no-cache, private']), 'no-cache, private'],
    'modify() header matching Symfony’s default' => [
        fn (ResponseHeaderAccumulator $headers) => $headers->modify(fn (Response $response) => $response->headers->set('Cache-Control', 'no-cache, private')),
        fn (): Response => new Response,
        'no-cache, private',
    ],
    'no-cache headers set by inner middleware' => [
        fn (): null => null,
        function () {
            $response = new Response;
            $response->setCache(['private' => true, 'no_store' => true]);

            return $response;
        },
        'no-store, private',
    ],
]);

it('applies default cache directives to action requests', function (Request $request) {
    $this->responseHeaders->cacheControl(default: true)->setPublic()->setSharedMaxAge(600);

    $response = $this->middleware->handle($request, fn (): Response => new Response);

    expect($response->headers->get('Cache-Control'))->toBe('public, s-maxage=600');
})->with([
    'action path' => fn (): Request => Request::create('/actions/users/session-info'),
    'action param' => fn (): Request => Request::create('/news?action=users/session-info'),
]);

it('skips default cache directives for authorized requests', function (Request $request) {
    $this->responseHeaders->cacheControl(default: true)->setPublic()->setSharedMaxAge(600);

    $response = $this->middleware->handle($request, fn (): Response => new Response);

    expect($response->headers->get('Cache-Control'))->toBe('no-cache, private');
})->with([
    'Authorization header' => fn (): Request => Request::create('/news', server: ['HTTP_AUTHORIZATION' => 'Bearer abc']),
    'basic auth' => fn (): Request => Request::create('/news', server: ['PHP_AUTH_USER' => 'user', 'PHP_AUTH_PW' => 'secret']),
]);

it('sets and removes directives that Symfony only supports as cache options', function () {
    $this->responseHeaders->cacheControl()
        ->setPublic()
        ->setNoCache()
        ->setNoStore()
        ->setNoTransform()
        ->setMustRevalidate()
        ->setProxyRevalidate()
        ->setProxyRevalidate(false);

    $response = $this->middleware->handle(Request::create('/'), fn (): Response => new Response);

    expect($response->headers->get('Cache-Control'))->toBe('must-revalidate, no-cache, no-store, no-transform, public');
});

it('logs deprecations for the deprecated methods', function (Closure $call, string $key) {
    $call($this->responseHeaders);

    expect(collect(app(Deprecator::class)->getRequestLogs())->pluck('key')->all())->toBe([$key]);
})->with([
    'add()' => [fn (ResponseHeaderAccumulator $headers) => $headers->add('X-Test', 'value'), ResponseHeaderAccumulator::class.'::add'],
    'noCache()' => [fn (ResponseHeaderAccumulator $headers) => $headers->noCache(), ResponseHeaderAccumulator::class.'::noCache'],
    'setCache()' => [fn (ResponseHeaderAccumulator $headers) => $headers->setCache(60), ResponseHeaderAccumulator::class.'::setCache'],
    'setNoCacheHeaders()' => [fn () => ResponseHeaderAccumulator::setNoCacheHeaders(new Response), ResponseHeaderAccumulator::class.'::setNoCacheHeaders'],
]);

it('applies request-scoped no-cache settings', function () {
    $this->responseHeaders->noCache();

    $response = $this->middleware->handle(Request::create('/'), fn (): Response => new Response);

    expect($response->headers->hasCacheControlDirective('no-cache'))->toBeTrue();
});

it('applies request-scoped headers and cache settings to JSON responses', function () {
    Route::get('/test-json-response-headers', function () {
        ResponseHeaders::set('Access-Control-Allow-Origin', '*');
        ResponseHeaders::cacheControl()->setPublic()->setMaxAge(60);

        return new JsonResponse(['ok' => true]);
    })->middleware(SetHeaders::class);

    $response = $this->get('/test-json-response-headers')
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*');

    expect($response->baseResponse->getMaxAge())->toBe(60);
});

it('isolates facade state across long-lived request scopes', function () {
    $this->get('/test-response-headers?value=first')->assertHeader('X-Test', 'first');

    app()->forgetScopedInstances();

    $this->get('/test-response-headers?value=second')->assertHeader('X-Test', 'second');
});

it('tells robots not to index site token requests', function () {
    Route::middleware(['web', 'craft', 'craft.web'])->get('site-token-page', fn (): string => 'page');

    $response = $this->get('/site-token-page?'.http_build_query([
        Cms::config()->routing->siteToken => Crypt::encrypt(Sites::getPrimarySite()->id.':'.time()),
    ]))->assertOk();

    expect($response->headers->get('X-Robots-Tag'))->toBe('none');
});

it('keeps headers set before a redirect', function (string $source) {
    TemplateMode::set(TemplateMode::Site);

    Route::middleware(['web', 'craft', 'craft.web'])->get('redirecting-page', function () use ($source) {
        if ($source === 'twig') {
            return app(TemplateManager::class)->renderString('{% header "X-Test: yes" %}{% redirect "/foo" %}');
        }

        ResponseHeaders::set('X-Test', 'yes');

        throw new HttpResponseException(redirect('/foo'));
    });

    $this->get('/redirecting-page')
        ->assertRedirect('/foo')
        ->assertHeader('X-Test', 'yes');
})->with([
    'Twig {% redirect %}' => 'twig',
    'HttpResponseException' => 'php',
]);
