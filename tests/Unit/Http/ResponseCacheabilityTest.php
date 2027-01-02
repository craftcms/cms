<?php

declare(strict_types=1);

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Http\ResponseCacheability;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

it('has no tags or expiry date until it starts collecting', function (): void {
    startCacheCollection();
    app(CacheDependencyCollector::class)->addTags('a');
    app(CacheDependencyCollector::class)->addExpiryDate(now()->addHour());

    expect(app(ResponseCacheability::class)->getTags())->toBe([])
        ->and(app(ResponseCacheability::class)->getExpiryDate())->toBeNull();

    stopCacheCollection();
});

it('reports the tags and earliest expiry date collected until it stops', function (): void {
    $this->freezeSecond();
    $cacheability = app(ResponseCacheability::class);
    $cacheability->start();

    app(CacheDependencyCollector::class)->addTags(['a', '', 'b']);
    app(CacheDependencyCollector::class)->addTags('a');
    app(CacheDependencyCollector::class)->addExpiryDate(now()->addMinutes(20));
    app(CacheDependencyCollector::class)->addExpiryDate(now()->addMinutes(10));

    expect($cacheability->getTags())->toBe(['a', 'b'])
        ->and($cacheability->getExpiryDate()?->getTimestamp())->toBe(now()->addMinutes(10)->getTimestamp());

    $cacheability->stop();

    expect($cacheability->getTags())->toBe([])
        ->and($cacheability->getExpiryDate())->toBeNull();
});

it('includes tags from collections still open inside the response', function (): void {
    $cacheability = app(ResponseCacheability::class);
    $cacheability->start();
    app(CacheDependencyCollector::class)->addTags('page');

    startCacheCollection();
    app(CacheDependencyCollector::class)->addTags('inner');

    expect($cacheability->getTags())->toEqualCanonicalizing(['page', 'inner']);

    stopCacheCollection();

    expect($cacheability->getTags())->toEqualCanonicalizing(['page', 'inner']);

    $cacheability->stop();
});

it('keeps the response separate from a collection opened while dependency tracking is suspended', function (): void {
    $dependencyCollector = app(CacheDependencyCollector::class);
    $response = app(ResponseCacheability::class);
    $response->start();
    $dependencyCollector->addTags('page');

    app(CacheDependencyCollector::class)->withoutCollecting(function () use ($dependencyCollector, $response): void {
        startCacheCollection();
        $dependencyCollector->addTags('lookup');
        $dependencyCollector->expireNow();
        expect($response->getTags())->toBe(['page'])
            ->and($response->getExpiryDate())->toBeNull();
        stopCacheCollection();
    });

    expect($response->getTags())->toBe(['page']);
    $response->stop();
});

it('leaves the enclosing collection open when the response stops', function (): void {
    $dependencyCollector = app(CacheDependencyCollector::class);
    $response = app(ResponseCacheability::class);
    startCacheCollection();
    $dependencyCollector->addTags('outer');
    $response->start();
    $dependencyCollector->addTags('page');
    $response->stop();

    expect($dependencyCollector->isCollecting())->toBeTrue();
    [$dependency] = stopCacheCollection();
    expect($dependency->tags)->toBe(['outer', 'page']);
});

it('closes collections left open inside it when it stops', function (): void {
    app(ResponseCacheability::class)->start();
    startCacheCollection();

    app(ResponseCacheability::class)->stop();

    expect(app(CacheDependencyCollector::class)->isCollecting())->toBeFalse();
});

it('decides whether a shared cache may store a response', function (string $method, Closure $configure, bool $cacheable): void {
    $this->freezeSecond();
    app()->instance('request', Request::create('/page', $method));
    $cacheability = app(ResponseCacheability::class);
    $cacheability->start();

    $response = new Response('page');
    $response->setPublic()->setMaxAge(3600);
    $configure($response);

    try {
        expect($cacheability->isCacheable($response))->toBe($cacheable);
    } finally {
        $cacheability->stop();
    }
})->with([
    'public GET' => ['GET', fn () => null, true],
    'public HEAD' => ['HEAD', fn () => null, true],
    'POST' => ['POST', fn () => null, false],
    'QUERY' => ['QUERY', fn () => null, false],
    'expires later' => ['GET', fn () => app(CacheDependencyCollector::class)->addExpiryDate(now()->addMinute()), true],
    'already expired' => ['GET', fn () => app(CacheDependencyCollector::class)->addExpiryDate(now()), false],
    'no-cache' => ['GET', fn (Response $response) => $response->headers->set('Cache-Control', 'no-cache'), false],
    'private' => ['GET', fn (Response $response) => $response->setPrivate(), false],
    'no-store' => ['GET', fn (Response $response) => $response->headers->addCacheControlDirective('no-store'), false],
    'sets a cookie' => ['GET', fn (Response $response) => $response->headers->setCookie(Cookie::create('consent', 'yes')), false],
    'error' => ['GET', fn (Response $response) => $response->setStatusCode(500), false],
]);
