<?php

declare(strict_types=1);

use CraftCms\Cms\Dashboard\Contracts\WidgetInterface;
use CraftCms\Cms\Dashboard\CustomDashboards;
use CraftCms\Cms\Dashboard\Dashboard;
use CraftCms\Cms\Dashboard\Models\DashboardTab;
use CraftCms\Cms\Dashboard\Models\Widget as WidgetModel;
use CraftCms\Cms\Dashboard\Widgets\AboutCraft;
use CraftCms\Cms\Dashboard\Widgets\Feed;
use CraftCms\Cms\Dashboard\Widgets\MyDrafts;
use CraftCms\Cms\Dashboard\Widgets\RecentEntries;
use CraftCms\Cms\Http\Controllers\Dashboard\DashboardTabsController;
use CraftCms\Cms\Http\Controllers\Dashboard\WidgetsController;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Once;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function () {
    actingAs(User::find()->one());
    WidgetModel::query()->delete();
    DashboardTab::query()->delete();
});

/** The user's tabs, loaded afresh, as each tab's name and its widgets' classes. */
function userTabs(): array
{
    Once::flush();

    return array_map(
        fn (array $tab): array => [$tab['name'], array_map(fn (WidgetInterface $widget): string => $widget::class, $tab['widgets'])],
        app(Dashboard::class)->getTabs(),
    );
}

it('lets users add a tab, move widgets onto it, show it alone, and remove it again', function () {
    $key = postJson(action([DashboardTabsController::class, 'store']), ['name' => 'Mine'])->assertOk()->json('key');
    $news = app(Dashboard::class)->getAllWidgets()->first(fn (WidgetInterface $widget): bool => $widget instanceof Feed);

    postJson(action([DashboardTabsController::class, 'moveWidget']), ['id' => $news->id, 'tab' => $key])->assertOk();
    postJson(action([WidgetsController::class, 'store']), ['type' => MyDrafts::class, 'tab' => $key])->assertOk();

    $tabs = userTabs();

    expect(array_keys($tabs))->toBe(['main', $key])
        ->and($tabs[$key])->toBe(['Mine', [Feed::class, MyDrafts::class]])
        ->and($tabs['main'][1])->not->toContain(Feed::class);

    Once::flush();
    $page = get(route('craft.cp.dashboard', ['tab' => $key]))->assertOk();

    // The settings sidebar lists the other tabs' widgets, and can open their settings.
    $mainWidgets = collect($page->inertiaProps('dashboardTabs'))->firstWhere('key', 'main')['widgets'];

    expect($page->inertiaProps('selectedTab'))->toBe($key)
        ->and(array_column($page->inertiaProps('widgets'), 'type'))->toBe([Feed::class, MyDrafts::class])
        ->and(array_column($mainWidgets, 'hasSettings', 'type'))->toMatchArray([RecentEntries::class => true, AboutCraft::class => false]);

    postJson(action([DashboardTabsController::class, 'delete']), ['key' => $key])->assertOk();
    $tabs = userTabs();

    // The inherited widget goes back to its tab; the one the user added on the removed tab goes with it.
    expect(array_keys($tabs))->toBe(['main'])
        ->and($tabs['main'][1])->toContain(Feed::class)
        ->not->toContain(MyDrafts::class);
});

it('keeps users’ changes to inherited tabs, without bringing back tabs admins hide or remove', function () {
    $dashboards = app(CustomDashboards::class);
    $default = ['tabOrder' => ['main', 't-news'], 'tabs' => ['t-news' => ['name' => 'News']], 'widgets' => ['craft-news' => ['tab' => 't-news']]];
    $dashboards->saveDefault($default);
    Once::flush();

    postJson(action([DashboardTabsController::class, 'rename']), ['key' => 't-news', 'name' => 'Updates'])->assertOk();
    postJson(action([DashboardTabsController::class, 'reorder']), ['keys' => ['t-news', 'main']])->assertOk();

    expect(array_map(fn (array $tab) => $tab[0], userTabs()))->toBe(['t-news' => 'Updates', 'main' => 'General'])
        ->and(userTabs()['t-news'][1])->toBe([Feed::class]);

    // Removing a tab of their own sends an inherited widget back to the admin's tab, not the main one.
    $key = postJson(action([DashboardTabsController::class, 'store']), ['name' => 'Mine'])->json('key');
    $news = app(Dashboard::class)->getAllWidgets()->first(fn (WidgetInterface $widget): bool => $widget instanceof Feed);
    postJson(action([DashboardTabsController::class, 'moveWidget']), ['id' => $news->id, 'tab' => $key])->assertOk();
    postJson(action([DashboardTabsController::class, 'delete']), ['key' => $key])->assertOk();

    expect(userTabs()['t-news'][1])->toBe([Feed::class]);

    $dashboards->saveDefault([...$default, 'tabs' => ['t-news' => ['name' => 'News', 'hidden' => true]]]);

    expect(array_keys(userTabs()))->toBe(['main'])
        ->and(userTabs()['main'][1])->not->toContain(Feed::class);

    // With the tab gone, the user's renamed copy of it doesn't come back as a tab of its own.
    $dashboards->saveDefault([]);

    expect(array_keys(userTabs()))->toBe(['main'])
        ->and(userTabs()['main'][1])->toContain(Feed::class);
});

it('doesn’t let users remove the main tab', function () {
    postJson(action([DashboardTabsController::class, 'delete']), ['key' => 'main'])->assertJsonValidationErrorFor('key');

    expect(array_keys(userTabs()))->toBe(['main']);
});
