<?php

declare(strict_types=1);

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Factories\EntryFactory;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Http\Middleware\PreventResponseCachingByDefault;
use CraftCms\Cms\Http\Middleware\SetHeaders;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\RouteToken\RouteTokens;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\View\TemplateManager;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;

// Freeze time on minute boundaries because Craft rounds element expiry dates down to the minute.

it('prevents caching control panel responses on Craft’s routes', function () {
    $uri = '/'.Cms::config()->routing->cpTrigger.'/test-page';

    Route::middleware(['web', 'craft'])->get($uri, function () {
        ResponseHeaders::setCache(3600);

        return 'page';
    });

    expect($this->get($uri)->assertOk()->headers->get('Cache-Control'))->toBe('no-store, private');
});

it('lets the browser cache control panel responses that only it may store', function (string $cacheControl, string $expected) {
    $uri = '/'.Cms::config()->routing->cpTrigger.'/test-page';

    Route::middleware(['web', 'craft'])->get($uri, fn () => response('page', headers: ['Cache-Control' => $cacheControl]));

    expect($this->get($uri)->assertOk()->headers->get('Cache-Control'))->toBe($expected);
})->with([
    'private' => ['private, max-age=3600', 'max-age=3600, private'],
    'public' => ['public, max-age=3600', 'no-store, private'],
    'private for a named field' => ['private="Set-Cookie", max-age=3600', 'no-store, private'],
    'private without a lifetime' => ['private', 'no-store, private'],
]);

it('keeps the cache headers of site and action responses on Craft’s routes', function (string $uri) {
    $uri = str_replace('{actionTrigger}', Cms::config()->routing->actionTrigger, $uri);

    Route::middleware(['web', 'craft'])->withLazySession()->get($uri, function () {
        ResponseHeaders::setCache(3600);

        return 'page';
    });

    $this->get($uri)->assertOk()->assertHeaderMissing('Set-Cookie')->assertHeader('Cache-Control', 'max-age=3600, public');
})->with([
    'site' => '/test-page',
    'action' => '/{actionTrigger}/test/page',
]);

it('prevents caching responses on routes that use PreventResponseCachingByDefault unless they set their own cache headers', function (Closure $respond, string $expected) {
    Route::middleware(['web', 'craft', PreventResponseCachingByDefault::class])->withLazySession()->get('default-page', $respond);

    $this->get('/default-page')->assertOk()->assertHeader('Cache-Control', $expected);
})->with([
    'none set' => [fn () => 'page', 'no-store, private'],
    'own headers' => [fn () => response('page')->setPrivate()->setMaxAge(60), 'max-age=60, private'],
]);

it('prevents shared caching of actions that set a session cookie', function () {
    $uri = '/'.Cms::config()->routing->actionTrigger.'/test/session';
    Route::middleware(['web', 'craft'])->get($uri, fn () => response('page')->setPublic()->setMaxAge(3600));

    $this->get($uri)->assertOk()->assertCookie(config('session.cookie'))
        ->assertHeader('Cache-Control', 'no-store, private');
});

it('checks action cookies after Laravel attaches queued cookies', function () {
    $uri = '/'.Cms::config()->routing->actionTrigger.'/test/queued-cookie';
    Route::middleware(['web', 'craft'])->withLazySession()->get($uri, function () {
        Cookie::queue('visitor', '123');

        return response('page')->setPublic()->setMaxAge(3600);
    });

    $this->get($uri)->assertOk()->assertCookie('visitor', '123')->assertCookieMissing(config('session.cookie'))
        ->assertHeader('Cache-Control', 'no-store, private');
});

it('prevents caching responses that contain the CSRF token', function (string $template) {
    TemplateMode::set(TemplateMode::Site);

    Route::middleware(['web', 'craft', 'craft.web'])->get('csrf-page', fn () => app(TemplateManager::class)->renderString($template));

    expect($this->get('/csrf-page')->assertOk()->headers->get('Cache-Control'))->toBe('no-store, private');
})->with([
    'csrfInput() before expires' => '{{ csrfInput() }}{% expires in 1 hour %}',
    'csrf_token() before expires' => '<meta name="csrf-token" content="{{ csrf_token() }}">{% expires in 1 hour %}',
    'token in a header' => '{% header "X-CSRF-Token: " ~ csrf_token() %}{% expires in 1 hour %}',
]);

it('prevents caching responses that have already expired, whatever cache headers they set', function () {
    // Craft's transformer expires the collection when it generates a temporary URL.
    Route::middleware(['web', 'craft'])->get('expired-page', function () {
        app(CacheDependencyCollector::class)->expireNow();
        ResponseHeaders::setCache(3600);

        return 'page';
    });

    expect($this->get('/expired-page')->assertOk()->headers->get('Cache-Control'))->toBe('no-store, private');
});

it('requires a lifetime for action downloads that Symfony makes public by default', function (bool $explicit) {
    $uri = '/'.Cms::config()->routing->actionTrigger.'/test/download';
    Route::middleware(['web', 'craft'])->withLazySession()->get($uri, function () use ($explicit) {
        $response = response()->download(__FILE__);

        return $explicit ? $response->setMaxAge(300) : $response;
    });

    $this->get($uri)->assertOk()->assertHeader('Cache-Control', $explicit ? 'max-age=300, public' : 'no-store, private');
})->with([false, true]);

it('keeps cache headers for responses without the CSRF token', function () {
    TemplateMode::set(TemplateMode::Site);

    PreventRequestForgery::useOriginOnly();

    Route::middleware(['web', 'craft', 'craft.web'])->get('cached-page', fn () => app(TemplateManager::class)->renderString('{{ csrfInput() }}{% expires in 1 hour %}'));

    try {
        $response = $this->get('/cached-page')->assertOk();
    } finally {
        PreventRequestForgery::useOriginOnly(false);
    }

    expect($response->headers->get('Cache-Control'))->toBe('max-age=3600, public');
});

it('prevents caching token, site token and saved session responses on every route', function (string $kind) {
    Route::middleware('web')->withLazySession()->get('host-page', function () use ($kind) {
        if ($kind === 'saved session') {
            session()->flash('notice', 'Saved');
        }

        return response('page', headers: ['CDN-Cache-Control' => 'public, max-age=600'])->setPublic()->setMaxAge(3600);
    });

    $response = match ($kind) {
        'token' => $this->get('/?'.Cms::config()->routing->tokenParam.'='.app(RouteTokens::class)->createToken('host-page')),
        'site token' => $this->get('/host-page', ['X-Craft-Site-Token' => Crypt::encrypt(Sites::getPrimarySite()->id.':'.time())]),
        'saved session' => $this->get('/host-page'),
    };

    expect($response->assertOk()->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and($response->headers->get('CDN-Cache-Control'))->toBe('public, max-age=600')
        ->and(app(ResponseCacheability::class)->isCacheable($response->baseResponse))->toBeFalse();
})->with(['token', 'site token', 'saved session']);

it('prevents caching control panel responses on Craft’s routes without SetHeaders', function () {
    Route::middleware(['web', 'craft'])
        ->withoutMiddleware(SetHeaders::class)
        ->get(Cms::config()->routing->cpTrigger.'/test-page', fn () => response('page')->setPublic()->setMaxAge(3600));

    expect($this->get('/'.Cms::config()->routing->cpTrigger.'/test-page')->assertOk()->headers->get('Cache-Control'))->toBe('no-store, private');
});

it('treats routes that use the craft group through another group as Craft’s', function () {
    Route::middlewareGroup('site-pages', ['web', 'craft']);
    Route::middleware('site-pages')->get('test-page', function () {
        ResponseHeaders::setCache(3600);
        app(CacheDependencyCollector::class)->expireNow();

        return 'page';
    });

    expect($this->get('/test-page')->assertOk()->headers->get('Cache-Control'))
        ->toBe('no-store, private');
});

it('leaves the cache headers of routes outside Craft’s middleware alone', function (string $template, string $query) {
    $this->travelTo(now()->startOfMinute());
    TemplateMode::set(TemplateMode::Site);
    $entry = EntryFactory::new()->create(['expiryDate' => now()->addMinutes(10)]);

    Route::middleware('web')->get('host-page', function () use ($entry, $template) {
        Entry::find()->id($entry->id)->one();

        return response(app(TemplateManager::class)->renderString($template))->setPublic()->setMaxAge(3600);
    });

    expect($this->get('/host-page'.$query)->assertOk()->headers->get('Cache-Control'))->toBe('max-age=3600, public');
})->with([
    'element expiry' => ['page', ''],
    'CSRF token' => ['{{ csrf_token() }}', ''],
]);

it('caps a page’s lifetimes at the earliest element expiry', function () {
    $this->travelTo(now()->startOfMinute());
    $entry = EntryFactory::new()->create(['expiryDate' => now()->addMinutes(10)]);

    Route::middleware(['web', 'craft'])->get('/page', function () use ($entry) {
        Entry::find()->id($entry->id)->one();

        return response('ok')->setPublic()->setMaxAge(3600)->setSharedMaxAge(86400)->setExpires(now()->addHour());
    });

    $response = $this->get('/page');

    expect($response->headers->getCacheControlDirective('max-age'))->toBe('600')
        ->and($response->headers->getCacheControlDirective('s-maxage'))->toBe('600')
        ->and($response->getExpires()->getTimestamp())->toBe(now()->addMinutes(10)->getTimestamp());
});

it('keeps a private response private when capping its lifetimes', function () {
    $this->travelTo(now()->startOfMinute());
    $entry = EntryFactory::new()->create(['expiryDate' => now()->addMinutes(10)]);

    Route::middleware(['web', 'craft'])->get('/page', function () use ($entry) {
        Entry::find()->id($entry->id)->one();

        $response = response('ok')->setPrivate()->setMaxAge(3600);
        $response->headers->addCacheControlDirective('s-maxage', '86400');

        return $response;
    });

    $response = $this->get('/page');

    expect($response->headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('public'))->toBeFalse()
        ->and($response->headers->getCacheControlDirective('max-age'))->toBe('600')
        ->and($response->headers->getCacheControlDirective('s-maxage'))->toBe('600');
});

it('caps lifetimes at expiry dates added through CacheDependencyCollector', function () {
    $this->travelTo(now()->startOfMinute());

    Route::middleware(['web', 'craft'])->get('/page', function () {
        app(CacheDependencyCollector::class)->addExpiryDate(now()->addMinutes(5));

        return response('ok')->setPublic()->setMaxAge(3600);
    });

    expect($this->get('/page')->headers->getCacheControlDirective('max-age'))->toBe('300');
});

it('caps existing lifetimes at the earliest dependency expiry regardless of status', function (Closure $respond, array $headers, int $status, string $maxAge) {
    $this->travelTo(now()->startOfMinute());
    $entry = EntryFactory::new()->create(['expiryDate' => now()->addMinutes(10)]);

    Route::middleware(['web', 'craft'])->get('/page', function (Request $request) use ($entry, $respond) {
        Entry::find()->id($entry->id)->one();

        return $respond($request);
    });

    $response = $this->get('/page', $headers);

    expect($response->getStatusCode())->toBe($status)
        ->and($response->headers->getCacheControlDirective('max-age'))->toBe($maxAge);
})->with([
    '304' => [function (Request $request) {
        $response = response('ok')->setPublic()->setMaxAge(3600)->setEtag('abc');
        $response->isNotModified($request);

        return $response;
    }, ['If-None-Match' => '"abc"'], 304, '600'],
    'redirect' => [fn () => redirect('/elsewhere', 301)->setPublic()->setMaxAge(3600), [], 301, '600'],
    'not found' => [fn () => response('missing', 404)->setPublic()->setMaxAge(3600), [], 404, '600'],
    'gone' => [fn () => response('gone', 410)->setPublic()->setMaxAge(3600), [], 410, '600'],
    'shorter lifetime' => [fn () => response('ok')->setPublic()->setMaxAge(60), [], 200, '60'],
]);

it('sends no-cache headers instead of capping responses that no cache may store', function () {
    $this->travelTo(now()->startOfMinute());
    $entry = EntryFactory::new()->create(['expiryDate' => now()->addMinutes(10)]);

    Route::middleware(['web', 'craft'])->get('/page', function () use ($entry) {
        Entry::find()->id($entry->id)->one();

        return response(csrf_token())->setPublic()->setMaxAge(3600);
    });

    $response = $this->get('/page');

    expect($response->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and($response->headers->getCacheControlDirective('max-age'))->toBeNull();
});
