<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Routing\ActionRoute;
use CraftCms\Cms\Http\Routing\ActionRouteResolver;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    Cms::config()->routing->cpTrigger = 'admin';
    Cms::config()->routing->actionTrigger = 'actions';
});

it('resolves site action routes from the request path', function (): void {
    $request = Request::create('/actions/users/login');

    $actionRoute = app(ActionRouteResolver::class)->resolve($request);

    expect($actionRoute)->toBeInstanceOf(ActionRoute::class)
        ->and($actionRoute->segments)->toBe(['users', 'login'])
        ->and($actionRoute->uri)->toBe('/actions/users/login')
        ->and($actionRoute->isCp)->toBeFalse()
        ->and($request->attributes->get(ActionRoute::class))->toBe($actionRoute);
});

it('resolves control panel action routes from the request path', function (): void {
    $request = Request::create('/admin/actions/users/login');

    $actionRoute = app(ActionRouteResolver::class)->resolve($request);

    expect($actionRoute)->toBeInstanceOf(ActionRoute::class)
        ->and($actionRoute->segments)->toBe(['users', 'login'])
        ->and($actionRoute->uri)->toBe('/admin/actions/users/login')
        ->and($actionRoute->isCp)->toBeTrue();
});

it('resolves root control panel action routes from the request path', function (): void {
    Cms::config()->routing->cpTrigger = null;
    $request = Request::create('/actions/users/login');

    $actionRoute = app(ActionRouteResolver::class)->resolve($request);

    expect($actionRoute)->toBeInstanceOf(ActionRoute::class)
        ->and($actionRoute->segments)->toBe(['users', 'login'])
        ->and($actionRoute->uri)->toBe('/actions/users/login')
        ->and($actionRoute->isCp)->toBeTrue();
});

it('resolves action routes from the action param', function (): void {
    $request = Request::create('/admin/utilities/query', 'POST', [
        'action' => 'query/execute',
    ]);

    $actionRoute = app(ActionRouteResolver::class)->resolve($request);

    expect($actionRoute)->toBeInstanceOf(ActionRoute::class)
        ->and($actionRoute->segments)->toBe(['query', 'execute'])
        ->and($actionRoute->uri)->toBe('/admin/actions/query/execute')
        ->and($actionRoute->isCp)->toBeTrue();
});

it('returns null when there is no action route', function (): void {
    expect(app(ActionRouteResolver::class)->resolve(Request::create('/news')))->toBeNull();
});

it('ignores an action param in the body of GET and HEAD requests', function (string $method): void {
    $request = Request::create('/news', $method, server: ['CONTENT_TYPE' => 'application/json'], content: '{"action":"users/login"}');

    expect($request->input('action'))->toBe('users/login')
        ->and(app(ActionRouteResolver::class)->resolve($request))->toBeNull();
})->with(['GET', 'HEAD']);

it('returns null when the action param has no segments', function (): void {
    expect(app(ActionRouteResolver::class)->resolve(Request::create('/news?action=/')))->toBeNull();
});

it('aborts when the action param is not a string', function (): void {
    $request = Request::create('/news', 'GET', [
        'action' => ['users/login'],
    ]);

    expect(fn () => app(ActionRouteResolver::class)->resolve($request))
        ->toThrow(HttpException::class, 'Invalid action param');
});

it('builds action uris from explicit segments', function (): void {
    expect(ActionRoute::uriForSegments(['users', 'login'], false))->toBe('/actions/users/login')
        ->and(ActionRoute::uriForSegments(['users', 'login'], true))->toBe('/admin/actions/users/login');
});

it('builds root control panel action uris from explicit segments', function (?string $cpTrigger): void {
    Cms::config()->routing->cpTrigger = $cpTrigger;

    expect(ActionRoute::uriForSegments(['users', 'login'], true))->toBe('/actions/users/login');
})->with([
    'null' => [null],
    'slash' => ['/'],
]);
