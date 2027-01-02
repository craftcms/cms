<?php

declare(strict_types=1);

use CraftCms\Cms\Dashboard\Contracts\WidgetInterface;
use CraftCms\Cms\Dashboard\Dashboard;
use CraftCms\Cms\Dashboard\DefaultWidgets;
use CraftCms\Cms\Dashboard\Models\DashboardTab as DashboardTabModel;
use CraftCms\Cms\Dashboard\Models\Widget as WidgetModel;
use CraftCms\Cms\Dashboard\Widgets\Feed;
use CraftCms\Cms\Dashboard\Widgets\MyDrafts;
use CraftCms\Cms\Dashboard\Widgets\QuickPost;
use CraftCms\Cms\Dashboard\Widgets\RecentEntries;
use CraftCms\Cms\Dashboard\WidgetTypes;
use CraftCms\Cms\Http\Controllers\Dashboard\WidgetsController;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Tests\TestClasses\Dashboard\AdminOnlyWidget;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Once;

use function CraftCms\Cms\currentUser;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::find()->one());
    WidgetModel::query()->delete();

    setDefaultWidgets([
        'recent-entries' => ['type' => RecentEntries::class],
        'craft-news' => ['type' => Feed::class, 'settings' => ['url' => 'https://craftcms.com/news.rss', 'title' => 'Craft News']],
    ]);
});

function setDefaultWidgets(array $widgets): void
{
    app()->instance(DefaultWidgets::class, new class($widgets) extends DefaultWidgets
    {
        public function __construct(private readonly array $widgets) {}

        public function all(): array
        {
            return $this->widgets;
        }
    });
    app()->forgetInstance(Dashboard::class);
    Once::flush();
}

/** The user's dashboard, loaded afresh, as each widget's class and title. */
function dashboardWidgets(): array
{
    Once::flush();

    return app(Dashboard::class)->getAllWidgets()
        ->map(fn (WidgetInterface $widget) => [$widget::class, $widget->getTitle()])
        ->all();
}

function dashboardWidget(string $class): WidgetInterface
{
    Once::flush();

    return app(Dashboard::class)->getAllWidgets()->first(fn (WidgetInterface $widget) => $widget instanceof $class);
}

function ownWidget(string $type, int $sortOrder, array $settings = []): void
{
    WidgetModel::create(['userId' => currentUser()->id, 'type' => $type, 'sortOrder' => $sortOrder, 'settings' => $settings]);
}

it('gets changes to the defaults, keeping the settings the user changed', function (): void {
    $feed = dashboardWidget(Feed::class);
    $feed->limit = 3;
    app(Dashboard::class)->saveWidget($feed);

    setDefaultWidgets([
        'recent-entries' => ['type' => RecentEntries::class],
        'craft-news' => ['type' => Feed::class, 'settings' => ['url' => 'https://craftcms.com/news.rss', 'title' => 'Craft CMS News']],
        'my-drafts' => ['type' => MyDrafts::class],
    ]);

    $feed = dashboardWidget(Feed::class);

    expect([$feed->title, $feed->limit, $feed->url])->toBe(['Craft CMS News', 3, 'https://craftcms.com/news.rss'])
        ->and(array_column(dashboardWidgets(), 0))->toBe([RecentEntries::class, Feed::class, MyDrafts::class]);
});

it('merges dashboards made before they were inherited, with the user’s widgets first and removed defaults left out', function (): void {
    UserModel::query()->whereKey(currentUser()->id)->update(['hasDashboard' => true]);
    ownWidget(QuickPost::class, 1, ['section' => 1]);
    ownWidget(RecentEntries::class, 2);

    setDefaultWidgets([
        'recent-entries' => ['type' => RecentEntries::class],
        'craft-news' => ['type' => Feed::class, 'settings' => ['url' => 'https://craftcms.com/news.rss', 'title' => 'Craft News']],
        'my-drafts' => ['type' => MyDrafts::class],
    ]);

    expect(array_column(dashboardWidgets(), 0))->toBe([QuickPost::class, RecentEntries::class, MyDrafts::class]);
});

it('leaves out an inherited widget of a type the user already has, even once they delete theirs', function (): void {
    ownWidget(Feed::class, 1, ['url' => 'https://example.com/feed.rss', 'title' => 'Example']);

    expect(dashboardWidgets())->toBe([[Feed::class, 'Example'], [RecentEntries::class, 'Recent Entries']]);

    app(Dashboard::class)->deleteWidget(dashboardWidget(Feed::class));

    expect(dashboardWidgets())->toBe([[RecentEntries::class, 'Recent Entries']]);
});

it('keeps an inherited widget the user deletes hidden, until they reset their dashboard', function (): void {
    app(Dashboard::class)->deleteWidget(dashboardWidget(RecentEntries::class));

    setDefaultWidgets([
        'recent-entries' => ['type' => RecentEntries::class, 'colspan' => 2],
        'craft-news' => ['type' => Feed::class, 'settings' => ['url' => 'https://craftcms.com/news.rss', 'title' => 'Craft News']],
    ]);

    expect(array_column(dashboardWidgets(), 0))->toBe([Feed::class]);

    app(Dashboard::class)->resetUserWidgets();

    expect(array_column(dashboardWidgets(), 0))->toBe([RecentEntries::class, Feed::class]);
});

it('adds new widgets after the inherited ones', function (): void {
    dashboardWidgets();
    app(Dashboard::class)->saveWidget(app(Dashboard::class)->createWidget(MyDrafts::class));

    expect(array_column(dashboardWidgets(), 0))->toBe([RecentEntries::class, Feed::class, MyDrafts::class]);
});

it('tells an inherited widget given no color from one with its inherited color', function (): void {
    $dashboard = app(Dashboard::class);
    $id = dashboardWidget(Feed::class)->id;

    expect(dashboardWidget(Feed::class)->color)->toBe(Color::Gray->value);

    $dashboard->changeWidgetColor($id, null);

    expect(dashboardWidget(Feed::class)->color)->toBeNull();

    $dashboard->changeWidgetColor($id, Color::Teal);

    expect(dashboardWidget(Feed::class)->color)->toBe(Color::Teal->value);
});

it('brings back a deleted inherited widget on undo, still getting changes to the defaults', function (): void {
    $id = dashboardWidget(Feed::class)->id;
    app(Dashboard::class)->deleteWidget(dashboardWidget(Feed::class));

    postJson(action([WidgetsController::class, 'store']), ['id' => $id, 'type' => Feed::class, 'settings' => ['url' => 'https://craftcms.com/news.rss', 'title' => 'Craft News']])
        ->assertOk()
        ->assertJsonPath('restored', true)
        ->assertJsonPath('info.id', $id);

    setDefaultWidgets([
        'recent-entries' => ['type' => RecentEntries::class],
        'craft-news' => ['type' => Feed::class, 'settings' => ['url' => 'https://craftcms.com/news.rss', 'title' => 'Craft CMS News']],
    ]);

    expect(dashboardWidgets())->toBe([[RecentEntries::class, 'Recent Entries'], [Feed::class, 'Craft CMS News']])
        ->and(WidgetModel::query()->where('type', Feed::class)->count())->toBe(1);
});

it('doesn’t restore an inherited widget the user can no longer use', function (): void {
    app(WidgetTypes::class)->register(AdminOnlyWidget::class);
    setDefaultWidgets(['admin-only' => ['type' => AdminOnlyWidget::class]]);
    $user = UserModel::factory()->active()->withPermissions(['accessCp'])->create();
    $row = WidgetModel::query()->create([
        'userId' => $user->id,
        'inheritedKey' => 'admin-only',
        'type' => AdminOnlyWidget::class,
        'hidden' => true,
    ]);
    actingAs($user->asElement());

    postJson(action([WidgetsController::class, 'store']), ['id' => $row->id, 'type' => AdminOnlyWidget::class])
        ->assertForbidden()
        ->assertDontSee(AdminOnlyWidget::HTML);

    expect($row->fresh()->hidden)->toBeTrue();
});

it('is customized once the user changes their dashboard, and not after a reset', function (Closure $change): void {
    UserModel::where('id', currentUser()->id)->update(['hasDashboard' => false]);
    DashboardTabModel::query()->delete();
    $dashboard = app(Dashboard::class);
    dashboardWidgets();

    expect($dashboard->isCustomized())->toBeFalse();

    $change($dashboard);

    expect($dashboard->isCustomized())->toBeTrue();

    $dashboard->resetUserWidgets();
    dashboardWidgets();

    expect($dashboard->isCustomized())->toBeFalse();
})->with([
    'a widget added' => fn (Dashboard $dashboard) => $dashboard->saveWidget($dashboard->createWidget(MyDrafts::class)),
    'a widget removed' => fn (Dashboard $dashboard) => $dashboard->deleteWidget(dashboardWidget(Feed::class)),
    'a widget resized' => fn (Dashboard $dashboard) => $dashboard->changeWidgetColspan(dashboardWidget(Feed::class)->id, 2),
    'a widget recolored' => fn (Dashboard $dashboard) => $dashboard->changeWidgetColor(dashboardWidget(Feed::class)->id, Color::Teal),
    'widgets reordered' => fn (Dashboard $dashboard) => $dashboard->reorderWidgets([dashboardWidget(Feed::class)->id, dashboardWidget(RecentEntries::class)->id]),
    'a setting changed' => function (Dashboard $dashboard): void {
        $feed = dashboardWidget(Feed::class);
        $feed->limit = 3;
        $dashboard->saveWidget($feed);
    },
    'a tab added' => fn (Dashboard $dashboard) => $dashboard->createTab('Mine'),
]);

it('isn’t customized by saving a widget’s inherited settings unchanged', function (string $type): void {
    UserModel::where('id', currentUser()->id)->update(['hasDashboard' => false]);
    DashboardTabModel::query()->delete();
    $dashboard = app(Dashboard::class);

    $dashboard->saveWidget(dashboardWidget($type));

    expect($dashboard->isCustomized())->toBeFalse();
})->with([
    'a feed' => [Feed::class],
    // Its default condition's rules get new UIDs each time it's created.
    'Recent Entries' => [RecentEntries::class],
]);
