<?php

declare(strict_types=1);

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Http\Middleware\HandleTokenRequest;
use CraftCms\Cms\Http\Middleware\ResolveSite;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\View\CacheCollectors\DependencyCollector;
use CraftCms\Cms\View\Contracts\CacheCollectorInterface;
use CraftCms\Cms\View\Data\TemplateCacheContext;
use CraftCms\Cms\View\TemplateCacheCollectors;
use CraftCms\Cms\View\TemplateCaches;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;

class TestTemplateCacheCollector implements CacheCollectorInterface
{
    public static array $calls = [];

    public static function key(): string
    {
        return 'test-collector';
    }

    public function begin(TemplateCacheContext $context): void
    {
        static::$calls[] = ['begin', $context->cacheKey];
    }

    public function end(TemplateCacheContext $context): array
    {
        static::$calls[] = ['end', $context->cacheKey];

        return ['applied' => true];
    }

    public function apply(mixed $payload, TemplateCacheContext $context): void
    {
        static::$calls[] = ['apply', $context->cacheKey, $payload];
    }
}

beforeEach(function () {
    Sites::setCurrentSite(new Site([
        'id' => 1,
        'language' => 'en-US',
        'baseUrl' => 'https://example.test/',
        'primary' => true,
        'hasUrls' => true,
    ]));
    TestTemplateCacheCollector::$calls = [];
});

it('runs registered collectors', function () {
    $registry = app(TemplateCacheCollectors::class);
    $registry->register(TestTemplateCacheCollector::class);

    $service = app(TemplateCaches::class);

    $service->startTemplateCache(global: true);
    $service->endTemplateCache('collector-cache', true, null, null, 'cached body');
    $service->getTemplateCache('collector-cache', true);

    expect(collect(TestTemplateCacheCollector::$calls)->pluck(0))->toContain('end', 'apply')
        ->and(collect(TestTemplateCacheCollector::$calls)->contains(
            fn (array $call) => $call[0] === 'apply' &&
                ($call[2] ?? null) === ['applied' => true],
        ))->toBeTrue();
});

it('closes a template block even if a legacy collection was left open', function () {
    $templates = app(TemplateCaches::class);
    $collector = app(CacheDependencyCollector::class);
    $templates->startTemplateCache(global: true);
    $collector->addTags('block');
    app(ElementCaches::class)->startCollectingCacheInfo();
    $collector->addTags('child');
    $templates->endTemplateCache('nested', true, null, null, 'cached body');
    expect($collector->isCollecting())->toBeFalse();

    $dependencies = $collector->start();
    expect($templates->getTemplateCache('nested', true))->toBe('cached body');
    $collector->stop($dependencies);
    expect($dependencies->getTags())->toEqualCanonicalizing(['block', 'child', 'template']);
});

it('cannot abort a template block across an explicit collection', function () {
    $templates = app(TemplateCaches::class);
    $collector = app(CacheDependencyCollector::class);
    $templates->startTemplateCache(global: true);
    $dependencies = $collector->start();
    app(ElementCaches::class)->startCollectingCacheInfo();
    expect(fn () => $templates->abortTemplateCache(global: true))->toThrow(RuntimeException::class);

    $collector->addTags('inner');
    $collector->stop($dependencies);
    $templates->abortTemplateCache(global: true);
    expect($dependencies->getTags())->toBe(['inner'])
        ->and($collector->isCollecting())->toBeFalse();
});

it('applies cached dependency info on cache hits', function (int $expiry) {
    $this->freezeSecond();
    Cache::put('template::dependency-cache::1', [
        'result' => 'cached body',
        'tags' => ['cached-tag'],
        'expiryTimestamp' => now()->getTimestamp() + $expiry,
        'collectorPayloads' => [],
    ]);

    $dependencyCollector = app(DependencyCollector::class);
    $dependencyCollector->begin(new TemplateCacheContext(
        cacheKey: 'outer-cache',
        global: true,
        resources: false,
    ));

    $body = app(TemplateCaches::class)->getTemplateCache('dependency-cache', true);
    $this->travel(10)->seconds();
    [$dependency, $duration] = $dependencyCollector->stop();

    expect($body)->toBe('cached body')
        ->and($dependency?->tags)->toContain('cached-tag')
        ->and($duration)->toBe(max(0, $expiry - 10));
})->with([30, -10]);

it('treats fragments with incompatible dependencies as misses', function (mixed $payload) {
    Cache::put('template::old-format-cache::1', $payload);

    expect(app(TemplateCaches::class)->getTemplateCache('old-format-cache', true))->toBeNull();
})->with([
    'object' => [new stdClass],
    'earlier beta' => [['body' => 'cached body', 'cacheInfo' => ['tags' => ['cached-tag'], 'expiryDate' => null], 'collectors' => []]],
    'ISO expiry' => [['result' => 'cached body', 'tags' => ['cached-tag'], 'expiryDate' => '2026-01-01T12:00:00+00:00', 'collectorPayloads' => []]],
    'invalid timestamp' => [['result' => 'cached body', 'tags' => ['cached-tag'], 'expiryTimestamp' => 'invalid', 'collectorPayloads' => []]],
    'invalid tag' => [['result' => 'cached body', 'tags' => ['cached-tag', null], 'expiryTimestamp' => null, 'collectorPayloads' => []]],
]);

it('keeps global control panel fragments out of site templates', function () {
    $service = app(TemplateCaches::class);
    request()->attributes->set('isCpRequest', true);
    $service->startTemplateCache(global: true);
    $service->endTemplateCache('shared', true, null, null, 'control panel');
    expect($service->getTemplateCache('shared', true))->toBe('control panel');

    request()->attributes->set('isCpRequest', false);
    expect($service->getTemplateCache('shared', true))->toBeNull();
});

it('does not extend dependency deadlines when writing caches', function (int $elapsed) {
    $this->freezeSecond();
    $service = app(TemplateCaches::class);
    $service->startTemplateCache(global: true);
    app(DependencyCollector::class)->setExpiryDate(now()->addSeconds(30));

    $this->travel($elapsed)->seconds();
    $service->endTemplateCache('expiry-cache', true, null, null, 'cached body');
    expect($service->getTemplateCache('expiry-cache', true))->toBe($elapsed < 30 ? 'cached body' : null);

    $this->travel(30)->seconds();
    expect($service->getTemplateCache('expiry-cache', true))->toBeNull();
})->with([10, 30, 40]);

it('stores blocks that link to private transforms, but not blocks that expire as they render', function (bool $expiresNow) {
    // A private transform's URL stays the same once it's generated, unlike a temporary one
    $body = '<img src="https://example.test/actions/assets/generate-transform?transformToken=token">';
    $service = app(TemplateCaches::class);
    $service->startTemplateCache(global: true);

    if ($expiresNow) {
        app(CacheDependencyCollector::class)->noCache();
    }

    $service->endTemplateCache('transform-cache', true, null, null, $body);

    expect($service->getTemplateCache('transform-cache', true))->toBe($expiresNow ? null : $body);
})->with(['private transform' => false, 'expires as it renders' => true]);

it('scopes non-global caches by request type and page number', function () {
    setTemplateCacheConsoleState(false);

    swapTemplateCacheRequest('/admin/news?page=2');
    $service = app(TemplateCaches::class);
    $service->startTemplateCache(global: false);
    $service->endTemplateCache('scoped-cache', false, null, null, 'cp-page-two');

    swapTemplateCacheRequest('/admin/news');
    expect(app(TemplateCaches::class)->getTemplateCache('scoped-cache', false))->toBeNull();

    swapTemplateCacheRequest('/news?page=2');
    expect(app(TemplateCaches::class)->getTemplateCache('scoped-cache', false))->toBeNull();

    swapTemplateCacheRequest('/admin/news?page=2');
    expect(app(TemplateCaches::class)->getTemplateCache('scoped-cache', false))->toBe('cp-page-two');
});

it('scopes non-global caches using the paginator current page resolver', function () {
    setTemplateCacheConsoleState(false);
    swapTemplateCacheRequest('/admin/news?page=2');
    Paginator::currentPageResolver(fn () => 3);

    $service = app(TemplateCaches::class);
    $service->startTemplateCache(global: false);
    $service->endTemplateCache('resolved-page-cache', false, null, null, 'cp-page-three');

    swapTemplateCacheRequest('/admin/news?page=3');
    expect(app(TemplateCaches::class)->getTemplateCache('resolved-page-cache', false))->toBe('cp-page-three');

    swapTemplateCacheRequest('/admin/news?page=2');
    expect(app(TemplateCaches::class)->getTemplateCache('resolved-page-cache', false))->toBe('cp-page-three');
});

it('does not read or write template caches when the original request had a token', function (string $contextKey) {
    setTemplateCacheConsoleState(false);
    swapTemplateCacheRequest('/news');
    Context::addHidden($contextKey, true);

    $service = app(TemplateCaches::class);

    $service->startTemplateCache(global: false);
    $service->endTemplateCache('preview-cache', false, null, null, 'preview body');

    expect($service->getTemplateCache('preview-cache', false))->toBeNull();
})->with([
    'token' => HandleTokenRequest::HAD_TOKEN_KEY,
    'site token' => ResolveSite::HAD_SITE_TOKEN_KEY,
]);

function swapTemplateCacheRequest(string $uri): void
{
    app()->instance('request', Request::create($uri));
    app()->forgetScopedInstances();
}

function setTemplateCacheConsoleState(bool $runningInConsole): void
{
    new ReflectionProperty(app(), 'isRunningInConsole')->setValue(app(), $runningInConsole);
}

it('does not read or write template caches with pending invalidations', function () {
    $service = app(TemplateCaches::class);
    $elementCaches = app(ElementCaches::class);
    $cacheWithElementTag = function (string $key, string $body) use ($service): void {
        $service->startTemplateCache(global: true);
        app(CacheDependencyCollector::class)->addTags(['element::'.Entry::class]);
        $service->endTemplateCache($key, true, null, null, $body);
    };

    $cacheWithElementTag('element-cache', 'cached body');
    expect($service->getTemplateCache('element-cache', true))->toBe('cached body');

    app(CacheInvalidator::class)->deferInvalidations(function () use ($service, $elementCaches, $cacheWithElementTag) {
        $elementCaches->invalidateForElementType(Entry::class);

        expect($service->getTemplateCache('element-cache', true))->toBeNull();

        $cacheWithElementTag('new-element-cache', 'new body');

        expect(Cache::get('template::new-element-cache::1'))->toBeNull();
    });
});
