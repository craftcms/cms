<?php

declare(strict_types=1);

use CraftCms\Cms\Dashboard\Dashboard;
use CraftCms\Cms\Dashboard\Events\WidgetDeleting;
use CraftCms\Cms\Dashboard\Events\WidgetSaving;
use CraftCms\Cms\Dashboard\Models\Widget as WidgetModel;
use CraftCms\Cms\Dashboard\Widgets\AboutCraft;
use CraftCms\Cms\Dashboard\Widgets\CraftSupport;
use CraftCms\Cms\Dashboard\Widgets\Feed;
use CraftCms\Cms\Dashboard\Widgets\RecentEntries;
use CraftCms\Cms\Dashboard\Widgets\Widget;
use CraftCms\Cms\Dashboard\WidgetTypes;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Conditions\AuthorConditionRule;
use CraftCms\Cms\Http\Controllers\Dashboard\WidgetsController;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Tests\TestClasses\Dashboard\AdminOnlyWidget;
use CraftCms\Cms\Ui\Controls\ElementSelect;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function () {
    actingAs(User::find()->one());

    WidgetModel::all()->each->delete();
});

it('requires authentication', function (string $action) {
    Auth::logout();

    postJson(action([WidgetsController::class, $action]))
        ->assertUnauthorized();
})->with([
    'store',
    'update',
    'updateColspan',
    'updateColor',
    'reorder',
    'delete',
]);

it('can store a widget with settings', function () {
    $response = postJson(action([WidgetsController::class, 'store']), [
        'type' => Feed::class,
        'settings' => [
            'title' => 'Craft News',
            'url' => 'https://craftcms.com/news.rss',
        ],
    ])->assertOk();

    $response->assertJsonPath('info.title', 'Craft News');

    expect(WidgetModel::count())->toBe(1);
    tap(WidgetModel::query()->firstOrFail(), function (WidgetModel $widget) {
        expect(Widget::fromConfig($widget)->url)->toBe('https://craftcms.com/news.rss');
    });
});

it('can refresh widget settings without saving', function () {
    postJson(action([WidgetsController::class, 'refreshSettings']), [
        'type' => Feed::class,
        'settings' => [
            'title' => 'Craft News',
            'url' => 'https://craftcms.com/news.rss',
            'limit' => 25,
        ],
        'namespace' => 'new-widget-settings',
    ])->assertOk()
        ->assertJsonPath('ui.scope', ['new-widget-settings'])
        ->assertJsonPath('ui.values.new-widget-settings.limit', 25);

    expect(WidgetModel::count())->toBe(0);
});

it('builds a widget’s settings for project config when they’ll be kept there', function (bool $forProjectConfig, string $authorControl) {
    $builder = postJson(action([WidgetsController::class, 'refreshSettings']), [
        'type' => RecentEntries::class,
        'settings' => ['condition' => ['conditionRules' => [
            ['class' => AuthorConditionRule::class, 'operator' => 'in', 'elementIds' => [1]],
        ]]],
        'namespace' => 'settings',
        'forProjectConfig' => $forProjectConfig,
    ])->assertOk()->json('ui.nodes.0.control.props.builder');

    expect($builder['config']['forProjectConfig'])->toBe($forProjectConfig)
        ->and(Arr::first($builder['rules'])['ui']['nodes'][0]['control']['type'])->toBe($authorControl);
})->with([
    'on the settings page, authors are IDs or environment variables' => [true, Text::class],
    'on a user’s dashboard, authors are chosen' => [false, ElementSelect::class],
]);

test('store needs a valid type', function () {
    postJson(action([WidgetsController::class, 'store']), [
        'type' => 'invalid',
    ])->assertUnprocessable()
        ->assertJsonValidationErrorFor('type');
});

it('can update a widget with settings', function () {
    $dashboard = app(Dashboard::class);
    $dashboard->saveWidget($widget = $dashboard->createWidget([
        'type' => Feed::class,
        'settings' => [
            'title' => 'Craft News',
            'url' => 'https://craftcms.com/news.rss',
        ],
    ]));

    expect(Widget::fromConfig(WidgetModel::first())->url)->toBe('https://craftcms.com/news.rss');

    $response = postJson(action([WidgetsController::class, 'update']), [
        'widgetId' => $widget->id,
        'settings' => [
            'title' => 'Craft News',
            'limit' => 10,
            'url' => 'https://craftcms.com/feed.rss',
        ],
    ])->assertOk();

    $response->assertJsonPath('info.title', 'Craft News')->assertJsonPath('info.data.limit', 10);

    expect(WidgetModel::query()->findOrFail($widget->id)->settings)
        ->toMatchArray(['title' => 'Craft News', 'url' => 'https://craftcms.com/feed.rss', 'limit' => 10]);
});

it('validates when updating', function () {
    $dashboard = app(Dashboard::class);
    $dashboard->saveWidget($widget = $dashboard->createWidget([
        'type' => Feed::class,
        'settings' => [
            'title' => 'Craft News',
            'url' => 'https://craftcms.com/news.rss',
        ],
    ]));

    postJson(action([WidgetsController::class, 'update']), [
        'widgetId' => $widget->id,
        'settings' => [],
    ])
        ->assertJsonValidationErrorFor('title')
        ->assertJsonValidationErrorFor('url')
        ->assertJsonValidationErrorFor('limit');
});

it('can update the colspan of a widget', function (int|string $colspan) {
    $dashboard = app(Dashboard::class);
    $dashboard->saveWidget($widget = $dashboard->createWidget(AboutCraft::class));

    expect(WidgetModel::first()->colspan)->toBeNull();

    postJson(action([WidgetsController::class, 'updateColspan']), [
        'id' => $widget->id,
        'colspan' => $colspan,
    ])->assertOk();

    expect(WidgetModel::first()->colspan)->toBe(2);
})->with([2, '2']);

it('makes new widgets gray', function () {
    $id = postJson(action([WidgetsController::class, 'store']), ['type' => RecentEntries::class])
        ->assertOk()
        ->assertJsonPath('info.color', 'gray')
        ->json('info.id');

    expect(WidgetModel::find($id)->color)->toBe('gray');
});

it('can change and clear the color of a widget', function () {
    $dashboard = app(Dashboard::class);
    $dashboard->saveWidget($widget = $dashboard->createWidget(AboutCraft::class));

    postJson(action([WidgetsController::class, 'updateColor']), [
        'id' => $widget->id,
        'color' => 'teal',
    ])->assertOk();

    expect(WidgetModel::first()->color)->toBe('teal');

    postJson(action([WidgetsController::class, 'updateColor']), [
        'id' => $widget->id,
        'color' => null,
    ])->assertOk();

    expect(WidgetModel::first()->color)->toBeNull()
        ->and($dashboard->getWidgetById($widget->id)->color)->toBeNull();
});

it('only accepts palette colors for a widget', function (array $payload) {
    $dashboard = app(Dashboard::class);
    $dashboard->saveWidget($widget = $dashboard->createWidget(AboutCraft::class));

    postJson(action([WidgetsController::class, 'updateColor']), ['id' => $widget->id, ...$payload])
        ->assertJsonValidationErrorFor('color');

    expect(WidgetModel::first()->color)->toBe('gray');
})->with([
    'unknown color' => [['color' => 'chartreuse']],
    'hex color' => [['color' => '#ff0000']],
    'missing color' => [[]],
]);

it('keeps a widget’s color when its settings are saved', function () {
    $dashboard = app(Dashboard::class);
    $dashboard->saveWidget($widget = $dashboard->createWidget([
        'type' => Feed::class,
        'color' => 'violet',
        'settings' => ['title' => 'Craft News', 'url' => 'https://craftcms.com/news.rss'],
    ]));

    postJson(action([WidgetsController::class, 'update']), [
        'widgetId' => $widget->id,
        'settings' => ['title' => 'Craft News', 'limit' => 10, 'url' => 'https://craftcms.com/feed.rss'],
    ])->assertOk()->assertJsonPath('info.color', 'violet');

    expect(WidgetModel::query()->findOrFail($widget->id)->color)->toBe('violet');
});

it('restores a deleted widget’s color, including none', function (?string $color) {
    $id = postJson(action([WidgetsController::class, 'store']), ['type' => RecentEntries::class, 'color' => $color])
        ->assertOk()
        ->assertJsonPath('info.color', $color)
        ->json('info.id');

    expect(WidgetModel::find($id)->color)->toBe($color);
})->with(['amber', null]);

it('colspan must be between 1 and 4', function () {
    $dashboard = app(Dashboard::class);
    $dashboard->saveWidget($widget = $dashboard->createWidget(AboutCraft::class));

    postJson(action([WidgetsController::class, 'updateColspan']), [
        'id' => $widget->id,
        'colspan' => 0,
    ])->assertJsonValidationErrorFor('colspan');

    postJson(action([WidgetsController::class, 'updateColspan']), [
        'id' => $widget->id,
        'colspan' => 5,
    ])->assertJsonValidationErrorFor('colspan');
});

it('can reorder widgets', function () {
    $dashboard = app(Dashboard::class);
    $dashboard->saveWidget($widget1 = $dashboard->createWidget(AboutCraft::class));
    $dashboard->saveWidget($widget2 = $dashboard->createWidget(CraftSupport::class));

    expect(WidgetModel::query()->orderBy('sortOrder')->pluck('id')->all())->toBe([$widget1->id, $widget2->id]);

    postJson(action([WidgetsController::class, 'reorder']), [
        // For some reason the frontend encodes this as json so we test this behavior here
        'ids' => json_encode([$widget2->id, $widget1->id]),
    ])->assertOk();

    expect(WidgetModel::query()->orderBy('sortOrder')->pluck('id')->all())->toBe([$widget2->id, $widget1->id]);
});

it('can delete a widget', function () {
    $dashboard = app(Dashboard::class);
    $dashboard->saveWidget($widget1 = $dashboard->createWidget(AboutCraft::class));

    expect(WidgetModel::count())->toBe(1);

    postJson(action([WidgetsController::class, 'delete']), [
        'id' => $widget1->id,
    ])->assertOk();

    expect(WidgetModel::count())->toBe(0);
});

it('does not report a cancelled widget save or deletion as successful', function (string $operation) {
    $dashboard = app(Dashboard::class);
    $dashboard->saveWidget($widget = $dashboard->createWidget(AboutCraft::class));

    $eventClass = $operation === 'update'
        ? WidgetSaving::class
        : WidgetDeleting::class;

    Event::listen($eventClass, function ($event) {
        $event->isValid = false;
    });

    postJson(action([WidgetsController::class, $operation]), [
        'id' => $widget->id, 'widgetId' => $widget->id, 'settings' => [],
    ])->assertUnprocessable();

    expect(WidgetModel::query()->whereKey($widget->id)->exists())->toBeTrue();
})->with(['update', 'delete']);

it('rejects changes to another user’s widget', function (string $operation) {
    $dashboard = app(Dashboard::class);
    $dashboard->saveWidget($widget = $dashboard->createWidget(AboutCraft::class));

    $before = WidgetModel::query()->findOrFail($widget->id)->getAttributes();
    actingAs(UserModel::factory()->admin()->create());

    postJson(action([WidgetsController::class, $operation]), [
        'id' => $widget->id, 'widgetId' => $widget->id,
        'settings' => [], 'colspan' => 2, 'color' => 'red', 'ids' => json_encode([$widget->id]),
    ])->assertUnprocessable();

    expect(WidgetModel::query()->findOrFail($widget->id)->getAttributes())->toBe($before);
})->with(['update', 'delete', 'updateColspan', 'updateColor', 'reorder']);

it('rejects adding another instance of a singleton widget', function () {
    UserModel::query()->whereKey(Auth::id())->update(['hasDashboard' => true]);
    app(Dashboard::class)->saveWidget(app(Dashboard::class)->createWidget(AboutCraft::class));

    postJson(action([WidgetsController::class, 'store']), ['type' => AboutCraft::class])
        ->assertJsonValidationErrorFor('type');

    expect(WidgetModel::query()->where('type', AboutCraft::class)->where('hidden', false)->count())->toBe(1);
});

it('rejects updating a widget the user can no longer use', function () {
    app(WidgetTypes::class)->register(AdminOnlyWidget::class);
    $user = UserModel::factory()->active()->withPermissions(['accessCp'])->create(['hasDashboard' => true]);
    $widget = WidgetModel::query()->create([
        'userId' => $user->id,
        'type' => AdminOnlyWidget::class,
        'settings' => [],
        'sortOrder' => 1,
    ]);
    actingAs($user->asElement());

    postJson(action([WidgetsController::class, 'update']), ['widgetId' => $widget->id])
        ->assertForbidden()
        ->assertDontSee(AdminOnlyWidget::HTML);
});

it('rejects refreshing settings for a widget type the user can’t select', function (bool $useSavedWidget) {
    app(WidgetTypes::class)->register(AdminOnlyWidget::class);
    $user = UserModel::factory()->active()->withPermissions(['accessCp'])->create(['hasDashboard' => true]);
    actingAs($user->asElement());

    $input = ['namespace' => 'widget-settings'];

    if ($useSavedWidget) {
        $widget = WidgetModel::query()->create([
            'userId' => $user->id,
            'type' => AdminOnlyWidget::class,
            'settings' => [],
            'sortOrder' => 1,
        ]);
        $input['widgetId'] = $widget->id;
    } else {
        $input['type'] = AdminOnlyWidget::class;
    }

    postJson(action([WidgetsController::class, 'refreshSettings']), $input)
        ->assertJsonValidationErrorFor('type');
})->with([
    'new widget type' => [false],
    'saved widget' => [true],
]);

it('refreshes settings for an existing singleton widget', function () {
    UserModel::query()->whereKey(Auth::id())->update(['hasDashboard' => true]);
    app(Dashboard::class)->saveWidget(app(Dashboard::class)->createWidget(AboutCraft::class));

    expect(AboutCraft::isSelectable())->toBeFalse();

    postJson(action([WidgetsController::class, 'refreshSettings']), [
        'type' => AboutCraft::class,
        'namespace' => 'widget1-settings',
    ])->assertOk();

    // The availability check doesn’t leak into later selectability checks
    expect(AboutCraft::isSelectable())->toBeFalse();
});

it('returns a saved widget’s settings UI with its saved settings', function () {
    $dashboard = app(Dashboard::class);
    $dashboard->saveWidget($widget = $dashboard->createWidget([
        'type' => Feed::class,
        'settings' => [
            'title' => 'Craft News',
            'url' => 'https://craftcms.com/news.rss',
            'limit' => 25,
        ],
    ]));

    postJson(action([WidgetsController::class, 'refreshSettings']), [
        'widgetId' => $widget->id,
        'namespace' => "widget{$widget->id}-settings",
    ])->assertOk()
        ->assertJsonPath('ui.scope', ["widget{$widget->id}-settings"])
        ->assertJsonPath("ui.values.widget{$widget->id}-settings.limit", 25);
});

test('refreshing settings needs a widget of the current user’s', function () {
    $dashboard = app(Dashboard::class);
    $dashboard->saveWidget($widget = $dashboard->createWidget(['type' => CraftSupport::class]));
    WidgetModel::query()->whereKey($widget->id)->update(['userId' => UserModel::factory()->create()->id]);

    postJson(action([WidgetsController::class, 'refreshSettings']), [
        'widgetId' => $widget->id,
        'namespace' => 'settings',
    ])->assertUnprocessable()
        ->assertJsonValidationErrorFor('widgetId');
});

it('puts back a reset dashboard once, as it was', function () {
    $tab = app(Dashboard::class)->createTab('Mine');
    postJson(action([WidgetsController::class, 'store']), [
        'type' => Feed::class,
        'settings' => ['title' => 'Craft News', 'url' => 'https://craftcms.com/news.rss'],
        'color' => 'teal',
        'tab' => $tab,
    ])->assertOk();
    $rows = fn (): array => [
        DB::table(Table::WIDGETS)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        DB::table(Table::DASHBOARD_TABS)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        UserModel::query()->whereKey(Auth::id())->value('hasDashboard'),
    ];
    $before = $rows();
    expect($before[0])->not->toBeEmpty()->and($before[1])->toHaveCount(1);

    postJson(action([WidgetsController::class, 'reset']))->assertOk();

    expect(WidgetModel::count())->toBe(0)
        ->and(DB::table(Table::DASHBOARD_TABS)->count())->toBe(0);

    postJson(action([WidgetsController::class, 'undoReset']))->assertOk();

    expect($rows())->toEqual($before);

    postJson(action([WidgetsController::class, 'undoReset']))->assertUnprocessable();
});

test('refreshing settings rejects element ID templates in a posted condition', function () {
    postJson(action([WidgetsController::class, 'refreshSettings']), [
        'type' => RecentEntries::class,
        'namespace' => 'settings',
        'settings' => [
            'condition' => [
                'conditionRules' => [
                    ['class' => AuthorConditionRule::class, 'operator' => 'in', 'elementIds' => '{{ currentUser.id }}'],
                ],
            ],
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrorFor('condition');
});
