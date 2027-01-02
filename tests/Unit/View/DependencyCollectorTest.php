<?php

declare(strict_types=1);

use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\View\CacheCollectors\DependencyCollector;
use CraftCms\Cms\View\Data\TemplateCacheContext;
use CraftCms\Cms\View\TemplateCaches;

beforeEach(function (): void {
    $this->freezeSecond();
    app()->forgetScopedInstances();

    $this->collector = app(DependencyCollector::class);
    $this->context = new TemplateCacheContext(
        cacheKey: 'test-cache',
        global: true,
        resources: false,
    );
});

it('lets either legacy API finish a collection started by the other', function (): void {
    $elements = app(ElementCaches::class);
    $elements->startCollectingCacheInfo();
    $elements->collectCacheTags(['outer']);
    $this->collector->begin($this->context);
    $this->collector->collectTags(['inner']);

    [$inner] = $elements->stopCollectingCacheInfo();
    expect($inner->tags)->toBe(['inner'])
        ->and($this->collector->end($this->context)['tags'])->toBe(['outer', 'inner'])
        ->and($elements->isCollectingCacheInfo())->toBeFalse();
});

it('lets both legacy APIs see a template collection without stopping it', function (): void {
    $elements = app(ElementCaches::class);
    $templates = app(TemplateCaches::class);
    $this->collector->begin($this->context);
    $templates->startTemplateCache(global: true);
    expect($elements->isCollectingCacheInfo())->toBeTrue()
        ->and($this->collector->isCollecting())->toBeTrue()
        ->and(fn () => $elements->stopCollectingCacheInfo())->toThrow(RuntimeException::class)
        ->and(fn () => $this->collector->stop())->toThrow(RuntimeException::class)
        ->and(fn () => $this->collector->end($this->context))->toThrow(RuntimeException::class);

    $elements->collectCacheTags(['block']);
    $templates->abortTemplateCache(global: true);
    expect($this->collector->end($this->context)['tags'])->toBe(['block']);
});

it('merges nested dependency payloads into the outer collection', function (int $outerExpiry, int $remaining): void {
    $this->collector->begin($this->context);
    $this->collector->collectTags(['outer-tag']);
    $this->collector->setExpiryDate(now()->addSeconds($outerExpiry));
    $this->travel(20)->seconds();

    $this->collector->begin($this->context);
    $this->collector->collectTags(['inner-tag']);
    $expiryDate = now()->addSeconds(40);
    $this->collector->setExpiryDate($expiryDate);
    $this->travel(10)->seconds();

    $payload = $this->collector->end($this->context);
    $this->travel(10)->seconds();
    [$dependency, $duration] = $this->collector->stop();

    expect($payload['expiryDate'])->toBe(DateTimeHelper::toIso8601($expiryDate))
        ->and($duration)->toBe($remaining)
        ->and($payload['tags'])->toBe(['inner-tag'])
        ->and($dependency?->tags)->toEqualCanonicalizing(['outer-tag', 'inner-tag']);
})->with([[90, 20], [50, 10], [30, 0]]);

it('keeps the shortest expiry date in a collection', function (): void {
    $this->collector->begin($this->context);
    $this->collector->setExpiryDate(now()->add(2, 'minutes'));
    $this->collector->setExpiryDate(now()->add(1, 'minute'));

    $this->travel(20)->seconds();
    [, $duration] = $this->collector->stop();

    expect($duration)->toBe(40);
});

it('applies cached dependency payloads into an active outer collection', function (int $elapsed, int $remaining): void {
    $this->collector->begin($this->context);

    $this->collector->apply([
        'tags' => ['cached-tag'],
        'expiryDate' => DateTimeHelper::toIso8601(now()->add(45, 'seconds')),
    ], $this->context);

    $this->travel($elapsed)->seconds();
    [$dependency, $duration] = $this->collector->stop();

    expect($dependency?->tags)->toContain('cached-tag')
        ->and($duration)->toBe($remaining);
})->with([[15, 30], [45, 0], [60, 0]]);

it('leaves collections without a deadline unconstrained', function (): void {
    $this->collector->begin($this->context);
    expect($this->collector->end($this->context))->toBe(['tags' => [], 'expiryDate' => null]);

    $this->collector->begin($this->context);
    $this->collector->setExpiryDate(now()->subSecond());
    expect($this->collector->stop())->toBe([null, null]);
});

it('collects an element’s expiry when its tag was added first', function (): void {
    // An ID query or CacheDependencyCollector::addTags() can add the element's tag before Twig reads the element.
    $expiryDate = now()->addMinutes(10);
    $entry = new Entry(['id' => 5, 'expiryDate' => $expiryDate]);

    $this->collector->begin($this->context);
    $this->collector->collectTags(['element::5']);
    $this->collector->collectElement($entry);
    [$dependency, $duration] = $this->collector->stop();

    // Element expiry dates round down to the minute.
    expect($duration)->toBe($expiryDate->copy()->startOfMinute()->getTimestamp() - now()->getTimestamp())
        ->and($dependency?->tags)->toEqualCanonicalizing(['element::5', 'element', 'element::'.Entry::class]);
});
