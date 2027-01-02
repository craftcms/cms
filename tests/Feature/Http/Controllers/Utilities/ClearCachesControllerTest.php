<?php

declare(strict_types=1);

use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Http\Controllers\Utilities\ClearCachesController;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Utility\Utilities\ClearCaches;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function () {
    actingAs(User::findOne());
});

afterEach(function () {
    ClearCaches::flushState();
});

test('unauthorized users cannot access cache clearing utility', function () {
    Cms::config()->cp->disabledUtilities = [ClearCaches::id()];

    postJson(action([ClearCachesController::class, 'clearCaches']), [
        'caches' => 'all',
    ])
        ->assertForbidden();
});

test('can clear specific caches', function () {
    ClearCaches::add('first', [
        'label' => 'First cache',
        'action' => fn () => Cache::forget('first-cache'),
    ]);
    ClearCaches::add('second', [
        'label' => 'Second cache',
        'action' => fn () => Cache::forget('second-cache'),
    ]);
    Cache::put('first-cache', 'value');
    Cache::put('second-cache', 'value');

    postJson(action([ClearCachesController::class, 'clearCaches']), [
        'caches' => ['first'],
    ])
        ->assertOk()
        ->assertJsonPath('message', 'Caches cleared.');

    expect(Cache::has('first-cache'))->toBeFalse()
        ->and(Cache::has('second-cache'))->toBeTrue();
});

test('sends the utility’s form back where it came from', function () {
    ClearCaches::add('first', [
        'label' => 'First cache',
        'action' => fn () => Cache::forget('first-cache'),
    ]);

    post(action([ClearCachesController::class, 'clearCaches']), [
        'caches' => ['first'],
    ])
        ->assertRedirectBack();
});

test('clears every cache when “All” is checked', function () {
    ClearCaches::add('first', [
        'label' => 'First cache',
        'action' => fn () => Cache::forget('first-cache'),
    ]);
    Cache::put('first-cache', 'value');

    postJson(action([ClearCachesController::class, 'clearCaches']), [
        'caches' => ['*'],
    ])->assertOk();

    expect(Cache::has('first-cache'))->toBeFalse();
});

test('invalidates the listed tags, or all of them', function (array $tags) {
    ClearCaches::addTag('first-tag', 'First tag');
    $gql = app(Gql::class);
    $gql->setCachedResult('tagged', ['value'], new TagDependency(['first-tag']), 60);
    expect($gql->getCachedResult('tagged'))->toBe(['value']);

    postJson(action([ClearCachesController::class, 'invalidateTags']), [
        'tags' => $tags,
    ])
        ->assertOk()
        ->assertJsonPath('message', 'Data caches invalidated.');

    expect($gql->getCachedResult('tagged'))->toBeNull();
})->with([
    'listed' => [['first-tag']],
    'all' => [['*']],
]);

test('requires caches to clear', function () {
    postJson(action([ClearCachesController::class, 'clearCaches']), [
        'caches' => [],
    ])->assertJsonValidationErrors(['caches' => 'Choose the caches to clear.']);
});

test('requires tags to invalidate', function () {
    postJson(action([ClearCachesController::class, 'invalidateTags']), [
        'tags' => [],
    ])->assertJsonValidationErrors(['tags' => 'Choose the caches to invalidate.']);
});

test('requires caches parameter', function () {
    postJson(action([ClearCachesController::class, 'clearCaches']), [])
        ->assertJsonValidationErrors(['caches']);
});

test('sends the invalidation form back where it came from', function () {
    Event::fake([CacheTagsInvalidated::class]);

    post(action([ClearCachesController::class, 'invalidateTags']), [
        'tags' => ['test-tag-1', 'test-tag-2'],
    ])
        ->assertRedirectBack();

    Event::assertDispatched(fn (CacheTagsInvalidated $event): bool => $event->tags === ['test-tag-1', 'test-tag-2']);
});

test('reports a failure when the cache store fails to invalidate tags', function () {
    failCacheStore();

    postJson(action([ClearCachesController::class, 'invalidateTags']), [
        'tags' => ['test-tag-1'],
    ])->assertBadRequest();
});

test('reports the failure as form errors to the utility', function () {
    failCacheStore();

    post(action([ClearCachesController::class, 'invalidateTags']), [
        'tags' => ['test-tag-1'],
    ], ['X-Inertia' => 'true'])
        ->assertRedirect()
        ->assertSessionHasErrors('tags');
});

test('invalidates tags right away inside a transaction', function () {
    DependencyCache::put('tagged', 'value', null, new TagDependency(['test-tag-1']));

    DB::transaction(function () {
        postJson(action([ClearCachesController::class, 'invalidateTags']), [
            'tags' => ['test-tag-1'],
        ])->assertOk();

        expect(DependencyCache::get('tagged'))->toBeNull();
    });
});
