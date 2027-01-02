<?php

declare(strict_types=1);

use CraftCms\Cms\Dashboard\Contracts\WidgetInterface;
use CraftCms\Cms\Dashboard\CustomDashboards;
use CraftCms\Cms\Dashboard\Dashboard;
use CraftCms\Cms\Dashboard\Models\Widget as WidgetModel;
use CraftCms\Cms\Dashboard\Widgets\CraftSupport;
use CraftCms\Cms\Dashboard\Widgets\Feed;
use CraftCms\Cms\Dashboard\Widgets\Markdown as MarkdownWidget;
use CraftCms\Cms\Dashboard\Widgets\MyDrafts;
use CraftCms\Cms\Dashboard\Widgets\RecentEntries;
use CraftCms\Cms\Dashboard\Widgets\Widget;
use CraftCms\Cms\Dashboard\WidgetTypes;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Entry\Conditions\AuthorConditionRule;
use CraftCms\Cms\Http\Controllers\Dashboard\DashboardController;
use CraftCms\Cms\Http\Controllers\Dashboard\WidgetsController;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Models\UserGroup;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Once;

use function CraftCms\Cms\currentUser;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

beforeEach(function (): void {
    actingAs(User::find()->one());
    WidgetModel::query()->delete();
});

/** The builder's widgets as it posts them back, edited by `$edit`. */
function builderWidgets(?Closure $edit = null): array
{
    $widgets = collect(get(route('craft.cp.settings.dashboard.index'))->assertOk()->inertiaProps('widgets'))
        ->map(fn (array $widget) => [
            'key' => $widget['key'],
            'hidden' => $widget['hidden'],
            ...collect($widget['widget'])->only(['type', 'settings', 'colspan', 'color'])->all(),
        ])
        ->keyBy('key')
        ->all();

    return array_values($edit ? $edit($widgets) : $widgets);
}

it('saves nothing when nothing was changed', function (): void {
    putJson(route('craft.cp.settings.dashboard.update-default'), ['widgets' => builderWidgets()])->assertOk();

    expect(app(ProjectConfig::class)->get(ProjectConfig::PATH_DASHBOARD))->toBeNull();
});

it('saves alongside custom widgets with long file names', function (): void {
    $basePath = app()->basePath();
    $fixturePath = sys_get_temp_dir().'/craft-custom-widgets-'.bin2hex(random_bytes(8));
    app()->setBasePath($fixturePath);

    try {
        File::ensureDirectoryExists(resource_path('widgets'));
        File::put(resource_path('widgets/'.str_repeat('quarterly-report', 4).'.md'), "---\nshowByDefault: true\n---\n# Report");
        File::put(resource_path('widgets/'.str_repeat('é', 60).'.md'), "---\nshowByDefault: true\n---\n# Résumé");

        putJson(route('craft.cp.settings.dashboard.update-default'), ['widgets' => builderWidgets(fn (array $widgets) => [
            ...$widgets,
            'craft-news' => [...$widgets['craft-news'], 'colspan' => 2],
        ])])->assertOk();
    } finally {
        app()->setBasePath($basePath);
        File::deleteDirectory($fixturePath);
    }
});

it('saves only what changed, and users’ dashboards get it', function (): void {
    putJson(route('craft.cp.settings.dashboard.update-default'), ['widgets' => builderWidgets(function (array $widgets): array {
        $widgets['craft-news']['settings']['limit'] = 2;
        $widgets['recent-entries']['hidden'] = true;
        $widgets['w-abc123'] = ['key' => 'w-abc123', 'type' => MyDrafts::class, 'settings' => [], 'colspan' => 2, 'color' => 'teal', 'hidden' => false];

        return $widgets;
    })])->assertOk();

    expect(app(CustomDashboards::class)->getDefault()['widgets'])->toEqual([
        'recent-entries' => ['hidden' => true],
        'craft-news' => ['settings' => ['limit' => 2]],
        'w-abc123' => ['type' => MyDrafts::class, 'settings' => ['limit' => 10], 'colspan' => 2, 'color' => 'teal'],
    ]);

    Once::flush();
    $widgets = app(Dashboard::class)->getAllWidgets();

    expect($widgets->map(fn (WidgetInterface $widget) => $widget::class)->all())->not->toContain(RecentEntries::class)
        ->toContain(MyDrafts::class)
        ->and($widgets->first(fn (WidgetInterface $widget) => $widget instanceof Feed)->limit)->toBe(2);
});

it('saves tabs and widgets moved onto them, and shows them in the builder', function (): void {
    putJson(route('craft.cp.settings.dashboard.update-default'), [
        'widgets' => builderWidgets(function (array $widgets): array {
            $widgets['craft-news']['tab'] = 't-news1';

            return $widgets;
        }),
        'tabs' => [
            ['key' => 'main', 'name' => 'General', 'hidden' => false],
            ['key' => 't-news1', 'name' => 'News', 'hidden' => false],
        ],
    ])->assertOk();

    expect(app(CustomDashboards::class)->getDefault())->toMatchArray([
        'tabOrder' => ['main', 't-news1'],
        'tabs' => ['t-news1' => ['name' => 'News']],
        'widgets' => ['craft-news' => ['tab' => 't-news1']],
    ]);

    $page = get(route('craft.cp.settings.dashboard.index'));

    expect(array_column($page->inertiaProps('dashboardTabs'), 'name', 'key'))->toBe(['main' => 'General', 't-news1' => 'News'])
        ->and(collect($page->inertiaProps('widgets'))->firstWhere('key', 'craft-news')['tab'])->toBe('t-news1');
});

it('shows a saved dashboard’s changes in its builder', function (): void {
    app(CustomDashboards::class)->saveDefault(['widgets' => ['craft-news' => ['settings' => ['title' => 'Our News']]]]);

    $news = collect(get(route('craft.cp.settings.dashboard.index'))->inertiaProps('widgets'))->firstWhere('key', 'craft-news');

    expect($news['widget']['title'])->toBe('Our News');
});

it('renders and validates a widget from the builder’s unsaved settings', function (): void {
    postJson(route('craft.cp.settings.dashboard.preview'), [
        'id' => 9, 'key' => 'w-new1', 'type' => Feed::class, 'settings' => ['url' => 'https://example.com/feed.rss', 'title' => 'Example'],
    ])
        ->assertOk()
        ->assertJsonPath('info.id', 9)
        ->assertJsonPath('info.title', 'Example');

    postJson(route('craft.cp.settings.dashboard.preview'), [
        'id' => 9, 'key' => 'w-new1', 'type' => Feed::class, 'settings' => ['url' => 'not a url', 'title' => 'Example'],
    ])->assertJsonValidationErrorFor('url');
});

it('lets admins set Recent Entries’ authors to environment variables, which only they can do', function (): void {
    $authorRule = ['class' => AuthorConditionRule::class, 'operator' => 'in', 'elementIds' => '$AUTHOR_ID'];

    putJson(route('craft.cp.settings.dashboard.update-default'), ['widgets' => builderWidgets(function (array $widgets) use ($authorRule): array {
        $widgets['recent-entries']['settings']['condition']['conditionRules']['rules'][] = $authorRule;

        return $widgets;
    })])->assertOk();

    // Users can still change the widget they inherit, and keep only their change.
    Once::flush();
    $widget = app(Dashboard::class)->getAllWidgets()->first(fn (WidgetInterface $widget) => $widget instanceof RecentEntries);

    postJson(action([WidgetsController::class, 'update']), [
        'widgetId' => $widget->id,
        'settings' => [...$widget->getSettings(), 'limit' => 3],
    ])->assertOk();

    expect(WidgetModel::find($widget->id)->settings)->toBe(['limit' => 3]);

    // But can't set it themselves, even by claiming their settings are for project config.
    postJson(action([WidgetsController::class, 'update']), [
        'widgetId' => $widget->id,
        'settings' => ['condition' => ['conditionRules' => [[...$authorRule, 'elementIds' => '$OTHER_ID']]], 'forProjectConfig' => true],
    ])->assertJsonValidationErrorFor('condition');

    postJson(action([WidgetsController::class, 'store']), [
        'type' => RecentEntries::class,
        'settings' => ['condition' => ['conditionRules' => [$authorRule]], 'forProjectConfig' => true],
    ])->assertJsonValidationErrorFor('condition');
});

it('only offers and accepts widgets whose settings can be kept in project config', function (): void {
    app(WidgetTypes::class)->register(IdSettingsWidget::class);

    expect(get(route('craft.cp.settings.dashboard.index'))->inertiaProps('widgetTypes'))
        ->toHaveKey(MyDrafts::class)
        ->not->toHaveKey(IdSettingsWidget::class);

    putJson(route('craft.cp.settings.dashboard.update-default'), ['widgets' => builderWidgets(fn (array $widgets) => [
        ...$widgets,
        'w-ids1' => ['key' => 'w-ids1', 'type' => IdSettingsWidget::class, 'settings' => [], 'hidden' => false],
    ])])->assertJsonValidationErrorFor('type');

    expect(app(ProjectConfig::class)->get(ProjectConfig::PATH_DASHBOARD))->toBeNull();
});

it('lets admins add Markdown widgets, which users get sanitized but can’t add themselves', function (): void {
    expect(get(route('craft.cp.settings.dashboard.index'))->inertiaProps('widgetTypes'))->toHaveKey(MarkdownWidget::class);

    $markdown = ['key' => 'w-md1', 'type' => MarkdownWidget::class, 'hidden' => false, 'settings' => [
        'label' => 'House style',
        'title' => 'Our house style',
        'maxColspan' => '2',
        'content' => "**Be brief.**\n\n<script>alert(1)</script>",
    ]];

    putJson(route('craft.cp.settings.dashboard.update-default'), ['widgets' => builderWidgets(fn (array $widgets) => [
        ...$widgets,
        'w-md1' => ['key' => 'w-md1', 'type' => MarkdownWidget::class, 'hidden' => false, 'settings' => ['content' => 'No label']],
    ])])->assertJsonValidationErrorFor('label');

    putJson(route('craft.cp.settings.dashboard.update-default'), ['widgets' => builderWidgets(fn (array $widgets) => [...$widgets, 'w-md1' => $markdown])])
        ->assertOk();

    Once::flush();
    $page = get(action([DashboardController::class, 'index']));
    $widget = collect($page->inertiaProps('widgets'))->firstWhere('name', 'House style');

    expect($widget)->not->toBeNull()
        ->and($widget['title'])->toBe('Our house style')
        ->and($widget['maxColspan'])->toBe(2)
        ->and($widget['fragment']['html'])->toContain('<strong>Be brief.</strong>')->not->toContain('<script')
        ->and($widget['type'])->toBe(MarkdownWidget::class.':w-md1')
        ->and($page->inertiaProps('widgetTypes')[MarkdownWidget::class.':w-md1']['selectable'])->toBeFalse();

    postJson(action([WidgetsController::class, 'store']), ['type' => MarkdownWidget::class])->assertJsonValidationErrorFor('type');

    // Users can't change its settings, so later changes in Settings → Dashboard still reach them.
    postJson(action([WidgetsController::class, 'update']), [
        'widgetId' => $widget['id'],
        'settings' => [...$markdown['settings'], 'title' => 'My title', 'content' => 'Mine'],
    ])->assertOk();

    putJson(route('craft.cp.settings.dashboard.update-default'), ['widgets' => builderWidgets(fn (array $widgets) => [
        ...$widgets,
        'w-md1' => [...$markdown, 'settings' => [...$markdown['settings'], 'title' => 'New title', 'content' => '**Be briefer.**']],
    ])])->assertOk();

    Once::flush();
    $widget = collect(get(action([DashboardController::class, 'index']))->inertiaProps('widgets'))->firstWhere('name', 'House style');

    expect($widget['title'])->toBe('New title')
        ->and($widget['fragment']['html'])->toContain('<strong>Be briefer.</strong>');
});

it('gives users the first matching group dashboard over the default one, on Craft Pro', function (): void {
    Edition::set(Edition::Pro);
    $dashboards = app(CustomDashboards::class);
    $editors = UserGroup::factory()->create();
    $writers = UserGroup::factory()->create();
    $user = UserModel::factory()->withPermissions(['accessCp'])->createElement();
    $editors->users()->attach($user->id);
    $writers->users()->attach($user->id);

    $dashboards->saveDefault(['widgets' => ['craft-news' => ['settings' => ['title' => 'Default news', 'limit' => 3]]]]);
    $dashboards->saveGroupDashboard(UserGroups::getGroupByUid($writers->uid), ['widgets' => ['craft-news' => ['settings' => ['title' => 'Writers news']]]]);
    $dashboards->saveGroupDashboard(UserGroups::getGroupByUid($editors->uid), ['widgets' => ['craft-news' => ['hidden' => true]]]);
    actingAs($user);

    $news = function (): ?Feed {
        Once::flush();

        return app(Dashboard::class)->getAllWidgets()->first(fn (WidgetInterface $widget) => $widget instanceof Feed);
    };

    expect([$news()->title, $news()->limit])->toBe(['Writers news', 3]);

    $dashboards->reorderGroupDashboards([$editors->uid, $writers->uid]);

    expect($news())->toBeNull();

    Edition::set(Edition::Team);

    expect($news()->title)->toBe('Default news');
});

it('offers users the Markdown widgets of each of their groups, and those they deleted', function (): void {
    Edition::set(Edition::Pro);
    $dashboards = app(CustomDashboards::class);
    $editors = UserGroup::factory()->create();
    $writers = UserGroup::factory()->create();
    $user = UserModel::factory()->withPermissions(['accessCp'])->createElement();
    $editors->users()->attach($user->id);
    $writers->users()->attach($user->id);

    $markdown = fn (string $label) => ['type' => MarkdownWidget::class, 'settings' => ['label' => $label, 'content' => "_{$label}_"]];
    $dashboards->saveDefault(['widgets' => ['w-all1' => $markdown('For everyone')]]);
    // The editors' dashboard is the one the user gets; the writers' only adds a widget.
    $dashboards->saveGroupDashboard(UserGroups::getGroupByUid($editors->uid), []);
    $dashboards->saveGroupDashboard(UserGroups::getGroupByUid($writers->uid), ['widgets' => ['w-wri1' => $markdown('For writers')]]);
    $outsiders = UserGroup::factory()->create();
    $dashboards->saveGroupDashboard(UserGroups::getGroupByUid($outsiders->uid), ['widgets' => ['w-out1' => $markdown('For outsiders')]]);
    actingAs($user);

    $page = function (): array {
        Once::flush();
        $page = get(action([DashboardController::class, 'index']));

        return [
            collect($page->inertiaProps('widgets'))->pluck('id', 'name')->all(),
            collect($page->inertiaProps('widgetTypes'))->filter(fn (array $info) => $info['selectable'])->keys()->all(),
        ];
    };
    $add = fn (string $key) => postJson(action([WidgetsController::class, 'store']), ['type' => MarkdownWidget::class.':'.$key]);

    [$widgets, $selectable] = $page();
    expect($widgets)->toHaveKey('For everyone')->not->toHaveKey('For writers')
        ->and($selectable)->toContain(MarkdownWidget::class.':w-wri1')
        ->not->toContain(MarkdownWidget::class.':w-all1')
        ->not->toContain(MarkdownWidget::class.':w-out1');

    $add('w-out1')->assertJsonValidationErrorFor('type');
    $add('w-wri1')->assertOk()->assertJsonPath('info.name', 'For writers');

    [$widgets, $selectable] = $page();
    expect($widgets)->toHaveKey('For writers')
        ->and($selectable)->not->toContain(MarkdownWidget::class.':w-wri1');
    $add('w-wri1')->assertJsonValidationErrorFor('type');

    // Deleting either one offers it again, and adding it back restores it.
    app(Dashboard::class)->deleteWidgetById($widgets['For writers']);
    app(Dashboard::class)->deleteWidgetById($widgets['For everyone']);
    [$widgets, $selectable] = $page();
    expect($widgets)->not->toHaveKeys(['For writers', 'For everyone'])
        ->and($selectable)->toContain(MarkdownWidget::class.':w-wri1', MarkdownWidget::class.':w-all1');

    $add('w-all1')->assertOk();
    $add('w-wri1')->assertOk();
    [$widgets] = $page();
    expect($widgets)->toHaveKeys(['For everyone', 'For writers']);
});

it('saves only what a group’s dashboard changes from the default one, including undoing it', function (): void {
    Edition::set(Edition::Pro);
    $group = UserGroup::factory()->create(['name' => 'Editors']);
    UserPermissions::saveGroupPermissions($group->id, ['accessCp']);
    app(CustomDashboards::class)->saveDefault(['widgets' => ['craft-news' => ['hidden' => true, 'colspan' => 2]]]);

    $widgets = collect(get(route('craft.cp.settings.dashboard.edit', ['groupUid' => $group->uid]))->assertOk()->inertiaProps('widgets'))
        ->map(fn (array $widget) => [
            'key' => $widget['key'],
            'hidden' => $widget['key'] === 'craft-news' ? false : $widget['hidden'],
            ...collect($widget['widget'])->only(['type', 'settings', 'colspan', 'color'])->all(),
        ])
        ->all();

    putJson(route('craft.cp.settings.dashboard.update', ['groupUid' => $group->uid]), ['widgets' => $widgets])->assertOk();

    expect(app(CustomDashboards::class)->getGroupDashboard($group->uid)['dashboard'])
        ->toBe(['widgets' => ['craft-news' => ['hidden' => false]]]);
});

it('titles the default dashboard’s page apart from the Dashboard itself', function (): void {
    expect(get(route('craft.cp.settings.dashboard.index'))->assertOk()->inertiaProps('title'))
        ->toBe('Dashboard Settings');
});

it('renders a group’s dashboard as its members get it, without the widgets they can’t use', function (): void {
    Edition::set(Edition::Pro);
    $group = UserGroup::factory()->create();
    UserPermissions::saveGroupPermissions($group->id, ['accessCp']);

    $widgets = collect(get(route('craft.cp.settings.dashboard.edit', ['groupUid' => $group->uid]))->assertOk()->inertiaProps('widgets'))
        ->keyBy('key');
    $types = get(route('craft.cp.settings.dashboard.edit', ['groupUid' => $group->uid]))->inertiaProps('widgetTypes');

    expect($widgets['craft-support']['unavailable'])->toBeTrue()
        ->and($widgets['craft-support']['widget']['component'])->toBeNull()
        ->and($widgets['craft-news']['unavailable'])->toBeFalse()
        ->and($widgets['craft-news']['widget']['component'])->not->toBeNull()
        ->and($types)->not->toHaveKey(CraftSupport::class)
        ->and(currentUser()->isAdmin())->toBeTrue();
});

it('deletes a user group’s dashboard along with the group', function (): void {
    $group = UserGroups::getGroupByUid(UserGroup::factory()->create()->uid);
    app(CustomDashboards::class)->saveGroupDashboard($group, ['widgets' => ['craft-news' => ['hidden' => true]]]);

    UserGroups::deleteGroup($group);

    expect(app(ProjectConfig::class)->get(ProjectConfig::PATH_DASHBOARD.'.groups'))->toBeEmpty();
});

class IdSettingsWidget extends Widget
{
    public ?int $sectionId = null;

    public function component(): ?string
    {
        return null;
    }
}
