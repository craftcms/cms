<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\Dashboard\Widgets\FeedController;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Cache;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

it('requires login', function (): void {
    postJson(action([FeedController::class, 'cacheData']))
        ->assertUnauthorized();
});

it('caches feed data for the current user and URL', function (int $cacheDuration, ?string $afterTwoDays): void {
    Cms::config()->cacheDuration = $cacheDuration;
    $user = User::find()->one();
    actingAs($user);
    $key = sprintf('feed:%s:https://craftcms.com/news.rss', $user->id);

    expect(Cache::has($key))->toBeFalse();

    postJson(action([FeedController::class, 'cacheData']), [
        'url' => 'https://craftcms.com/news.rss',
        'data' => 'just some data',
    ])->assertOk();

    expect(Cache::get($key))->toBe('just some data');

    $this->travel(2)->days();

    expect(Cache::get($key))->toBe($afterTwoDays);
})->with([
    'one day' => [86400, null],
    'no cache expiry' => [0, 'just some data'],
]);

it('requires a valid url', function (): void {
    actingAs(User::find()->one());

    expect(Cache::has('feed:not-an-url'))->toBeFalse();

    postJson(action([FeedController::class, 'cacheData']), [
        'url' => 'not-an-url',
        'data' => 'just some data',
    ])->assertJsonValidationErrorFor('url');

    expect(Cache::has('feed:not-an-url'))->toBeFalse();
});
