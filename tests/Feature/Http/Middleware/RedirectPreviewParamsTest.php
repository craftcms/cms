<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Middleware\RedirectPreviewParams;
use CraftCms\Cms\RouteToken\Model\RouteToken;
use CraftCms\Cms\RouteToken\RouteTokens;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    Cms::config()->disallowRobots(false);

    Route::middleware(['web', 'craft', 'craft.web'])->match(['GET', 'HEAD', 'POST'], 'preview-page', fn () => 'page');
});

it('redirects requests with a preview param but no valid token to the URL without it', function (string $query, string $location): void {
    $this->get("/preview-page?$query")
        ->assertStatus(301)
        ->assertHeader('Location', $location)
        ->assertHeaderMissing('X-Robots-Tag');
})->with([
    'x-craft-preview' => ['x-craft-preview=foo&bar=baz', '/preview-page?bar=baz'],
    'x-craft-live-preview' => ['x-craft-live-preview=foo', '/preview-page'],
    'other params kept byte for byte' => [
        'name=Hello%20World&x-craft-preview=foo&tags[]=a%2Bb&x-craft-live-preview[]=bar&signature=a.b%2Fc',
        '/preview-page?name=Hello%20World&tags[]=a%2Bb&signature=a.b%2Fc',
    ],
    'empty segments kept' => [
        'name=Hello%20World&&signature=a.b%2Fc&x-craft-preview=1&',
        '/preview-page?name=Hello%20World&&signature=a.b%2Fc&',
    ],
    // Names PHP reads as a preview param go, so the redirect can't point back to itself
    'leading space' => ['foo=bar&%20x-craft-preview=1', '/preview-page?foo=bar'],
    'null byte' => ['foo=bar&x-craft-live-preview%00suffix=1', '/preview-page?foo=bar'],
    'array key' => ['foo=bar&x-craft-preview[a]=1', '/preview-page?foo=bar'],
]);

it('lets shared caches store site redirects', function (): void {
    $response = $this->get('/some-page?x-craft-preview=foo')
        ->assertStatus(301)
        ->assertHeader('Location', '/some-page')
        ->assertHeaderMissing('Set-Cookie');

    expect($response->headers->getCacheControlDirective('public'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('no-cache'))->toBeFalse()
        ->and($response->headers->hasCacheControlDirective('private'))->toBeFalse();
});

it('redirects on plugin routes in the craft group', function (): void {
    Route::middleware(['web', 'craft'])->get('plugin-page', fn () => 'page');

    $this->get('/plugin-page?x-craft-preview=foo')->assertStatus(301)->assertHeader('Location', '/plugin-page');
});

it('leaves action and control panel requests alone', function (string $url): void {
    Route::middleware(['web', 'craft'])->get(Cms::config()->routing->cpTrigger.'/plugin-page', fn () => 'page');

    $this->get(str_replace('{cpTrigger}', Cms::config()->routing->cpTrigger, $url))->assertOk();
})->with([
    'action path' => '/actions/app/health-check?foo=bar&x-craft-preview=1',
    'action param' => '/?action=app/health-check&foo=bar&x-craft-preview=1',
    'control panel' => '/{cpTrigger}/plugin-page?x-craft-preview=1',
]);

it('rejects expired tokens rather than redirecting', function (): void {
    $token = app(RouteTokens::class)->createToken('preview-page');
    RouteToken::where('token', $token)->update(['expiryDate' => now()->subSecond()]);

    $this->get("/preview-page?x-craft-live-preview=foo&token=$token")->assertStatus(400);
});

it('redirects HEAD requests', function (): void {
    $this->call('HEAD', '/preview-page?x-craft-preview=foo')
        ->assertStatus(301)
        ->assertHeader('Location', '/preview-page');
});

it('leaves other methods alone, as a redirect would drop their body', function (): void {
    $this->withoutMiddleware(PreventRequestForgery::class)
        ->post('/preview-page?x-craft-preview=foo')
        ->assertOk();
});

it('leaves requests with a valid token alone', function (): void {
    $token = app(RouteTokens::class)->createToken('preview-page');

    $this->get("/?x-craft-preview=foo&token=$token")->assertOk()->assertSee('page');
});

it('sends the usual headers with site token redirects', function (): void {
    $siteToken = Crypt::encrypt(Sites::getPrimarySite()->id.':'.time());

    $response = $this->get('/preview-page?'.http_build_query([
        'x-craft-preview' => 'foo',
        Cms::config()->routing->siteToken => $siteToken,
    ]))->assertStatus(301);

    expect($response->headers->get('Location'))->toBe('/preview-page?'.http_build_query([Cms::config()->routing->siteToken => $siteToken]))
        ->and($response->headers->get('X-Robots-Tag'))->toBe('none')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('keeps over-nested params without an error', function (): void {
    // PHP only warns about over-nested names with `display_errors` off, as Laravel sets it outside tests
    $nested = 'a'.str_repeat('[b]', 70).'=1';
    $request = Request::create('/preview-page?x-craft-preview=foo');
    $request->server->set('REQUEST_URI', "/preview-page?$nested&x-craft-preview=foo");
    $displayErrors = ini_set('display_errors', '0');

    try {
        $response = app(RedirectPreviewParams::class)->handle($request, fn () => new Response('page'));
    } finally {
        ini_set('display_errors', (string) $displayErrors);
    }

    expect($response->getStatusCode())->toBe(301)
        ->and($response->headers->get('Location'))->toBe("/preview-page?$nested");
});

it('keeps the redirect on the same host', function (string $requestUri): void {
    $request = Request::create('/preview-page?x-craft-preview=foo', server: ['HTTP_HOST' => 'evil.example']);
    $request->server->set('REQUEST_URI', $requestUri);

    $response = app(RedirectPreviewParams::class)->handle($request, fn () => new Response('page'));

    expect($response->getStatusCode())->toBe(301)
        ->and($response->headers->get('Location'))->toBe('/evil.example/preview-page');
})->with([
    '//' => '//evil.example/preview-page?x-craft-preview=foo',
    '///' => '///evil.example/preview-page?x-craft-preview=foo',
    '/\\' => '/\\evil.example/preview-page?x-craft-preview=foo',
    '/\\/' => '/\\/evil.example/preview-page?x-craft-preview=foo',
]);
