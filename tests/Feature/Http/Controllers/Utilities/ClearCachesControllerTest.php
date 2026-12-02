<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Http\Controllers\Utilities\ClearCachesController;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Utility\Utilities\ClearCaches;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use Illuminate\Support\Facades\Cache;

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
        'tags' => [],
    ])->assertOk();

    expect(Cache::has('first-cache'))->toBeFalse();
});

test('invalidates tags on their own, or all of them', function (array $tags) {
    ClearCaches::addTag('first-tag', 'First tag');
    $gql = app(Gql::class);
    $gql->setCachedResult('tagged', ['value'], new TagDependency(['first-tag']), 60);
    expect($gql->getCachedResult('tagged'))->toBe(['value']);

    postJson(action([ClearCachesController::class, 'clearCaches']), [
        'caches' => [],
        'tags' => $tags,
    ])
        ->assertOk()
        ->assertJsonPath('message', 'Caches cleared.');

    expect($gql->getCachedResult('tagged'))->toBeNull();
})->with([
    'listed' => [['first-tag']],
    'all' => [['*']],
]);

test('requires caches or tags', function () {
    postJson(action([ClearCachesController::class, 'clearCaches']), [
        'caches' => [],
        'tags' => [],
    ])->assertJsonValidationErrors(['caches' => 'Choose the caches to clear.']);
});

test('requires caches parameter', function () {
    postJson(action([ClearCachesController::class, 'clearCaches']), [])
        ->assertJsonValidationErrors(['caches']);
});

test('can invalidate cache tags', function () {
    postJson(action([ClearCachesController::class, 'invalidateTags']), [
        'tags' => ['test-tag-1', 'test-tag-2'],
    ])
        ->assertRedirectBack();
});
