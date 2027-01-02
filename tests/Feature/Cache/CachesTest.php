<?php

declare(strict_types=1);

use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Facades\CacheDependencyCollector;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;

it('invalidates tags, skipping empty ones', function (): void {
    Event::fake([CacheTagsInvalidated::class]);

    expect(app(CacheInvalidator::class)->invalidateTags(['nav', '', 'nav', '0']))->toBe(['nav', '0'])
        ->and(app(CacheInvalidator::class)->invalidateTags(''))->toBe([]);
    Event::assertDispatchedTimes(CacheTagsInvalidated::class, 1);
    Event::assertDispatched(fn (CacheTagsInvalidated $event) => $event->tags === ['nav', '0']);
});

it('keeps tags it failed to invalidate right away pending, unless there are too many', function (): void {
    failCacheStore();
    $many = array_map(fn (int $i) => "many-$i", range(1, 1000));

    expect(fn () => app(CacheInvalidator::class)->invalidateTagsOrFail(['nav']))->toThrow(RuntimeException::class)
        ->and(fn () => app(CacheInvalidator::class)->invalidateTagsOrFail($many))->toThrow(RuntimeException::class)
        ->and(app(CacheInvalidator::class)->hasPending(['nav']))->toBeTrue()
        ->and(app(CacheInvalidator::class)->hasPending(['many-1']))->toBeFalse();
});

it('collects tags, elements and the earliest expiry date', function (): void {
    $this->freezeSecond();
    $element = new Entry;
    $element->id = 123;

    $dependencies = CacheDependencyCollector::start();
    expect(CacheDependencyCollector::isCollecting())->toBeTrue();
    CacheDependencyCollector::addTags('foo');
    CacheDependencyCollector::addElement($element);
    CacheDependencyCollector::addExpiryDate(now()->addMinutes(10));
    CacheDependencyCollector::addExpiryDate(now()->addMinutes(5));
    CacheDependencyCollector::stop($dependencies);

    $this->travel(20)->seconds();
    expect(CacheDependencyCollector::isCollecting())->toBeFalse()
        ->and($dependencies->getTags())->toBe(['foo', 'element', 'element::'.Entry::class, 'element::123'])
        ->and($dependencies->getExpiryDate()?->getTimestamp())->toBe(now()->addSeconds(280)->getTimestamp())
        ->and($dependencies->getDuration())->toBe(280);
});

it('expires the collection even when the clock ticks during expireNow()', function (): void {
    $clock = now()->toMutable();
    Date::setTestNow(fn () => $clock->addSecond());

    $dependencies = CacheDependencyCollector::start();
    CacheDependencyCollector::addExpiryDate(now()->addHour());
    CacheDependencyCollector::expireNow();
    CacheDependencyCollector::stop($dependencies);

    expect($dependencies->getExpiryDate())->not->toBeNull()->toBeLessThanOrEqual(now())
        ->and($dependencies->getDuration())->toBe(0);
});

it('returns no tags or expiry date when nothing was collected', function (): void {
    $dependencies = CacheDependencyCollector::start();
    CacheDependencyCollector::stop($dependencies);

    expect($dependencies->getTags())->toBe([])
        ->and($dependencies->getExpiryDate())->toBeNull()
        ->and($dependencies->getDuration())->toBeNull();
});

it('stops the specified collection and its children but keeps the parent open', function (): void {
    $outer = CacheDependencyCollector::start();
    $inner = CacheDependencyCollector::start();
    $child = CacheDependencyCollector::start();
    CacheDependencyCollector::addTags('inner');
    CacheDependencyCollector::stop($inner);
    CacheDependencyCollector::addTags('outer');
    CacheDependencyCollector::stop($outer);

    expect(CacheDependencyCollector::isCollecting())->toBeFalse()
        ->and($outer->getTags())->toBe(['inner', 'outer'])
        ->and($inner->getTags())->toBe(['inner'])
        ->and($child->getTags())->toBe(['inner']);
});
