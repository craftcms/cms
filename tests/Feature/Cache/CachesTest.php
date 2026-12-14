<?php

declare(strict_types=1);

use CraftCms\Cms\Cache\Caches;
use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Entry\Elements\Entry;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;

it('invalidates tags, skipping empty ones', function () {
    Event::fake([CacheTagsInvalidated::class]);

    expect(app(Caches::class)->invalidateTags(['nav', '', 'nav', '0']))->toBe(['nav', '0'])
        ->and(app(Caches::class)->invalidateTags(''))->toBe([]);
    Event::assertDispatchedTimes(CacheTagsInvalidated::class, 1);
    Event::assertDispatched(fn (CacheTagsInvalidated $event) => $event->tags === ['nav', '0']);
});

it('keeps tags it failed to invalidate right away pending, unless there are too many', function () {
    failCacheStore();
    $many = array_map(fn (int $i) => "many-$i", range(1, 1001));

    expect(fn () => app(Caches::class)->invalidateTagsOrFail(['nav']))->toThrow(RuntimeException::class)
        ->and(fn () => app(Caches::class)->invalidateTagsOrFail($many))->toThrow(RuntimeException::class)
        ->and(app(Caches::class)->hasPendingInvalidations(['nav']))->toBeTrue()
        ->and(app(Caches::class)->hasPendingInvalidations(['many-1']))->toBeFalse();
});

it('collects tags, elements and the earliest expiry date with collect()', function () {
    $element = new Entry;
    $element->id = 123;

    ['result' => $result, 'tags' => $tags, 'expiryDate' => $expiryDate] = app(Caches::class)->collect(function () use ($element) {
        expect(app(Caches::class)->isCollecting())->toBeTrue();

        app(Caches::class)->addTags('foo');
        app(Caches::class)->addElement($element);
        app(Caches::class)->addExpiryDate(now()->addMinutes(10));
        app(Caches::class)->addExpiryDate(now()->addMinutes(5));

        return 'result';
    });

    expect($result)->toBe('result')
        ->and(app(Caches::class)->isCollecting())->toBeFalse()
        ->and($tags)->toBe(['foo', 'element', 'element::'.Entry::class, 'element::123'])
        ->and($expiryDate?->getTimestamp())->toBe(now()->addMinutes(5)->getTimestamp());
});

it('expires the collection even when the clock ticks during noCache()', function () {
    $clock = now()->toMutable();
    Date::setTestNow(fn () => $clock->addSecond());

    $caches = app(Caches::class);
    ['expiryDate' => $expiry] = $caches->collect(function () use ($caches) {
        $caches->addExpiryDate(now()->addHour());
        $caches->noCache();
    });

    expect($expiry)->not->toBeNull()->toBeLessThanOrEqual(now());
});

it('returns no tags or expiry date when collect() collects nothing', function () {
    ['tags' => $tags, 'expiryDate' => $expiryDate] = app(Caches::class)->collect(fn () => null);

    expect($tags)->toBe([])
        ->and($expiryDate)->toBeNull();
});

it('stops collecting when the collect() callback throws', function () {
    ['tags' => $outerTags] = app(Caches::class)->collect(function () {
        try {
            app(Caches::class)->collect(function () {
                startCacheCollection();
                app(Caches::class)->addTags('inner');

                throw new RuntimeException('Query failed');
            });
        } catch (RuntimeException) {
        }

        app(Caches::class)->addTags('outer');
    });

    expect(app(Caches::class)->isCollecting())->toBeFalse()
        ->and($outerTags)->toBe(['inner', 'outer']);
});
