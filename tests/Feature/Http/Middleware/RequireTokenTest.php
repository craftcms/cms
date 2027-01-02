<?php

declare(strict_types=1);

use CraftCms\Cms\Http\Middleware\HandleTokenRequest;
use CraftCms\Cms\Http\Middleware\RequireToken;
use CraftCms\Cms\Http\Routing\ActionRoute;
use CraftCms\Cms\RouteToken\RouteTokens;
use CraftCms\Cms\Support\Json;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpKernel\Exception\HttpException;

$downloadRoute = fn (): string => ActionRoute::uriForSegments(['assets', 'download-file'], false);

$handle = function (string $route, array $params, Request $request): mixed {
    $token = app(RouteTokens::class)->createToken([$route, $params]);
    app(RouteTokens::class)->getTokenRoute($token);
    Context::addHidden(HandleTokenRequest::TOKEN_KEY, $token);

    return app(RequireToken::class)->handle($request, fn (Request $request) => $request->all());
};

it('throws if no token is found', function () {
    $this->expectExceptionMessage('Valid token required');

    app(RequireToken::class)->handle(Request::create('foo'), fn (): string => 'bar');
});

it('gives the action the params of a token created for it, rather than the request’s', function () use ($downloadRoute, $handle) {
    $request = Request::create($downloadRoute(), 'POST', ['assetId' => 2, 'userId' => 1, 'extra' => 'x']);

    expect($handle($downloadRoute(), ['assetId' => 5, 'userId' => 3], $request))
        ->toBe(['assetId' => 5, 'userId' => 3]);
});

it('ignores params in a JSON body', function () use ($downloadRoute, $handle) {
    $request = Request::create($downloadRoute(), 'GET', server: ['CONTENT_TYPE' => 'application/json'], content: Json::encode(['assetId' => 2]));

    expect($handle($downloadRoute(), ['assetId' => 5, 'userId' => 3], $request))
        ->toBe(['assetId' => 5, 'userId' => 3]);
});

it('rejects a token created for another route', function (Closure $route, Closure $request) use ($handle) {
    try {
        $handle($route(), [], $request());
        $this->fail('Expected an exception');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(400);
    }
})->with([
    'preview token' => [
        fn (): string => ActionRoute::uriForSegments(['preview', 'preview'], false),
        fn (): Request => Request::create(ActionRoute::uriForSegments(['users', 'impersonate-with-token'], false).'?userId=1&prevUserId=1'),
    ],
    'another action’s token' => [
        fn (): string => ActionRoute::uriForSegments(['users', 'impersonate-with-token'], false),
        fn (): Request => Request::create(ActionRoute::uriForSegments(['assets', 'download-file'], false)),
    ],
    'action param' => [
        fn (): string => ActionRoute::uriForSegments(['preview', 'preview'], false),
        fn (): Request => Request::create('/?action=assets/download-file&assetId=1&userId=1'),
    ],
]);
