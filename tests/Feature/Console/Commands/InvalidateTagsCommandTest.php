<?php

declare(strict_types=1);

use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Utility\Utilities\ClearCaches;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\artisan;

it('clears the caches tagged with the tag and fires CacheTagsInvalidated', function (): void {
    Event::fake([CacheTagsInvalidated::class]);
    DependencyCache::put('tagged', 'value', null, new TagDependency(['template']));
    DependencyCache::put('untagged', 'value', null, new TagDependency(['other']));

    artisan('craft:invalidate-tags:template')->assertSuccessful();

    expect(DependencyCache::get('tagged'))->toBeNull()
        ->and(DependencyCache::get('untagged'))->toBe('value');
    Event::assertDispatched(fn (CacheTagsInvalidated $event) => $event->tags === ['template']);
});

it('invalidates every tag option with all', function (): void {
    Event::fake([CacheTagsInvalidated::class]);

    artisan('craft:invalidate-tags:all')->assertSuccessful();

    $tags = array_column(ClearCaches::tagOptions(), 'tag');
    expect($tags)->toContain('template');
    Event::assertDispatchedTimes(CacheTagsInvalidated::class, count($tags));

    foreach ($tags as $tag) {
        Event::assertDispatched(fn (CacheTagsInvalidated $event) => $event->tags === [$tag]);
    }
});

it('fails when the cache store fails', function (): void {
    failCacheStore();

    artisan('craft:invalidate-tags:template')->assertFailed();
    artisan('craft:invalidate-tags:all')->assertFailed();
    artisan('craft:invalidate-tags')
        ->expectsQuestion('Which caches do you want to clear?', ['template'])
        ->assertFailed();
});
