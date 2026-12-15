<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Middleware\HandleActionRequest;
use CraftCms\Cms\Http\Middleware\HandleTokenRequest;
use CraftCms\Cms\RouteToken\Model\RouteToken;
use CraftCms\Cms\RouteToken\RouteTokens;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function Pest\Laravel\get;

beforeEach(function () {
    $this->middleware = app(HandleTokenRequest::class);
});

it('does nothing if there is no token or token header', function () {
    expect($this->middleware->handle(Request::create('foo'), fn () => 'bar'))->toBe('bar');
});

it('throws if an invalid token is passed', function () {
    $this->expectExceptionMessage('Invalid token');

    $this->middleware->handle(Request::create('foo', parameters: [
        Cms::config()->routing->tokenParam => 'invalid token',
    ]), fn () => 'bar');
});

it('throws if an array token is passed', function () {
    $this->expectExceptionMessage('Invalid token');

    $this->middleware->handle(Request::create('foo', parameters: [
        Cms::config()->routing->tokenParam => ['foobar'],
    ]), fn () => 'bar');
});

it('ignores a token field in the request body', function () {
    $token = app(RouteTokens::class)->createToken('token/route');

    foreach (['header.payload.signature', $token] as $value) {
        $result = $this->middleware->handle(Request::create('foo', 'POST', [
            Cms::config()->routing->tokenParam => $value,
        ]), fn (Request $request) => $request->path());

        expect($result)->toBe('foo');
    }

    expect(Context::getHidden(HandleTokenRequest::TOKEN_KEY))->toBeNull();
});

it('adds the token to the context', function () {
    $token = app(RouteTokens::class)->createToken('token/route');

    $this->middleware->handle(Request::create('foo', parameters: [
        Cms::config()->routing->tokenParam => $token,
    ]), fn () => 'bar');

    expect(Context::getHidden(HandleTokenRequest::TOKEN_KEY))
        ->not()
        ->toBeNull();

    expect(Request::create('foo')->getHadToken())->toBeTrue();
});

it('throws if the token is unknown or expired', function (Closure $token, bool $inHeader) {
    $token = $token();
    $request = $inHeader
        ? Request::create('foo', server: ['HTTP_'.str_replace('-', '_', strtoupper(HandleTokenRequest::TOKEN_HEADER)) => $token])
        : Request::create('foo', parameters: [Cms::config()->routing->tokenParam => $token]);

    try {
        $this->middleware->handle($request, fn () => 'bar');
        $this->fail('Expected an exception');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(400)
            ->and($e->getMessage())->toBe('Invalid token');
    }

    expect(Context::getHidden(HandleTokenRequest::TOKEN_KEY))->toBeNull();
})->with([
    'unknown' => fn () => Str::random(32),
    'expired' => function () {
        $token = app(RouteTokens::class)->createToken('token/route');
        RouteToken::where('token', $token)->update(['expiryDate' => now()->subSecond()]);

        return $token;
    },
])->with(['query param' => false, 'header' => true]);

it('returns the response of the token route', function () {
    $token = app(RouteTokens::class)->createToken('token/route');

    $result = $this->middleware->handle(Request::create('foo', parameters: [
        Cms::config()->routing->tokenParam => $token,
    ]), function (?Request $request = null) {
        if (! is_null($request)) {
            return $request->path();
        }

        return 'bar';
    });

    expect($result)->toBe('token/route');
});

it('rebinds the request after resolving a token route', function () {
    $token = app(RouteTokens::class)->createToken('token/route');

    $rebound = $this->middleware->handle(Request::create('foo', parameters: [
        Cms::config()->routing->tokenParam => $token,
    ]), fn (Request $request) => request() === $request);

    expect($rebound)->toBeTrue();
});

it('does not let a hidden action parameter override a resolved token route', function () {
    $token = app(RouteTokens::class)->createToken('token/route');

    $path = $this->middleware->handle(Request::create('foo?'.Cms::config()->routing->tokenParam."=$token", 'POST', [
        'action' => 'users/save-user',
    ]), fn (Request $request) => app(HandleActionRequest::class)->handle(
        $request,
        fn (Request $request) => $request->path(),
    ));

    expect($path)->toBe('token/route');
});

it('resolves the site from the tokenized URL rather than the token route', function () {
    Route::get('current-site', fn () => Sites::getCurrentSite()->handle)->middleware(['craft', 'craft.web']);
    $site = Site::factory()->create(['baseUrl' => 'https://localhost/fr']);
    Sites::refreshSites();
    $token = app(RouteTokens::class)->createToken('current-site');

    get('https://localhost/fr?'.Cms::config()->routing->tokenParam.'='.$token)
        ->assertOk()
        ->assertContent($site->handle);
});

it('prevents caching token responses on routes outside Craft’s middleware', function () {
    Route::get('host-route', fn () => response('host')->setPublic()->setMaxAge(3600));
    $token = app(RouteTokens::class)->createToken('host-route');

    $response = get('/?'.Cms::config()->routing->tokenParam.'='.$token)->assertOk();

    expect($response->headers->get('Cache-Control'))->toBe('must-revalidate, no-cache, no-store, private');
});
