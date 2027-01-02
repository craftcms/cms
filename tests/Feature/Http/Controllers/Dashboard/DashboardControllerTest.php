<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Dashboard\Models\Widget;
use CraftCms\Cms\Dashboard\Widgets\MyDrafts;
use CraftCms\Cms\Dashboard\Widgets\QuickPost;
use CraftCms\Cms\Dashboard\WidgetTypes;
use CraftCms\Cms\Http\Controllers\Dashboard\DashboardController;
use CraftCms\Cms\Tests\TestClasses\Dashboard\AdminOnlyWidget;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

it('requires login', function () {
    get(action([DashboardController::class, 'index']))
        ->assertRedirect(Cms::config()->routing->cpTrigger.'/login');
});

it('can be rendered', function () {
    actingAs(User::find()->one());

    get(action([DashboardController::class, 'index']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('Dashboard')
            ->has('crumbs', 1)
            ->where('crumbs.0.label', t('Dashboard'))
            ->where('crumbs.0.href', null)
            ->has('widgets', 4)
            ->where('widgets.0.name', 'Recent Entries')
            ->where('widgets.2.name', 'Feed')
            ->where('widgets.3.name', 'About Craft CMS'));
});

it('does not load axios', function () {
    actingAs(User::find()->one());

    get(action([DashboardController::class, 'index']))
        ->assertOk()
        ->assertDontSee('legacy/axios/dist/axios.js');
});

it('reloads dashboard tabs without building the widget picker', function () {
    actingAs(User::find()->one());
    app(WidgetTypes::class)->register(UnavailablePickerWidget::class);

    get(route('craft.cp.dashboard'), [
        'X-Inertia' => 'true',
        'X-Inertia-Partial-Component' => 'Dashboard',
        'X-Inertia-Partial-Data' => 'dashboardTabs',
    ])->assertOk()
        ->assertJsonPath('props.dashboardTabs.0.key', 'main')
        ->assertJsonMissingPath('props.widgetTypes');
});

it('can render a Quick Post widget with empty settings', function () {
    $user = User::find()->one();
    actingAs($user);
    Widget::query()->create([
        'userId' => $user->id,
        'type' => QuickPost::class,
        'settings' => [],
        'sortOrder' => 1,
    ]);

    get(action([DashboardController::class, 'index']))
        ->assertOk();
});

it('preserves an intentionally empty dashboard', function () {
    actingAs($user = User::find()->one());
    UserModel::query()->whereKey($user->id)->update(['hasDashboard' => true]);

    get(route('craft.cp.dashboard'))
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->has('widgets', 0));

    expect(Widget::query()->where('userId', $user->id)->where('hidden', false)->count())->toBe(0);
});

it('omits hidden widgets from the dashboard', function () {
    actingAs($user = User::find()->one());
    UserModel::query()->whereKey($user->id)->update(['hasDashboard' => true]);
    app(WidgetTypes::class)->register(HiddenDashboardWidget::class);
    Widget::query()->create([
        'userId' => $user->id,
        'type' => HiddenDashboardWidget::class,
        'settings' => [],
        'sortOrder' => 1,
    ]);

    get(route('craft.cp.dashboard'))
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->has('widgets', 0));
});

it('omits widgets the user can no longer use', function () {
    app(WidgetTypes::class)->register(AdminOnlyWidget::class);
    $admin = User::find()->one();
    $user = UserModel::factory()->active()->withPermissions(['accessCp'])->create(['hasDashboard' => true])->asElement();
    UserModel::query()->whereKey($admin->id)->update(['hasDashboard' => true]);

    foreach ([$admin, $user] as $owner) {
        foreach ([AdminOnlyWidget::class, MyDrafts::class] as $i => $type) {
            Widget::query()->create([
                'userId' => $owner->id,
                'type' => $type,
                'settings' => [],
                'sortOrder' => $i + 1,
            ]);
        }
    }

    actingAs($admin);
    get(route('craft.cp.dashboard'))
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('widgets', 2)
            ->where('widgets.0.type', AdminOnlyWidget::class)
            ->where('widgets.1.type', MyDrafts::class));

    // The single-instance My Drafts widget stays, even though it isn’t selectable anymore
    actingAs($user);
    get(route('craft.cp.dashboard'))
        ->assertDontSee(AdminOnlyWidget::HTML)
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('widgets', 1)
            ->where('widgets.0.type', MyDrafts::class));
});

class HiddenDashboardWidget extends CraftCms\Cms\Dashboard\Widgets\Widget
{
    public function component(): ?string
    {
        return null;
    }

    public function props(): array
    {
        throw new LogicException('Hidden widgets must not render props.');
    }
}

it('renders a plugin component without a core widget mapping', function () {
    actingAs($user = User::find()->one());
    UserModel::query()->whereKey($user->id)->update(['hasDashboard' => true]);
    app(WidgetTypes::class)->register(DashboardVueWidget::class);

    Widget::query()->create([
        'userId' => $user->id,
        'type' => DashboardVueWidget::class,
        'settings' => [],
        'sortOrder' => 1,
    ]);

    get(route('craft.cp.dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->where('widgets.0.component', 'example:dashboard-widget')
            ->where('widgets.0.hasSettings', true)
            ->where('widgetTypes.'.DashboardVueWidget::class.'.hasSettings', true)
            ->where('widgets.0.data.message', 'Plugin component'));
});

class DashboardVueWidget extends CraftCms\Cms\Dashboard\Widgets\Widget
{
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        throw new LogicException('The dashboard must not build the settings form until it is opened.');
    }

    public function component(): string
    {
        return 'example:dashboard-widget';
    }

    public function props(): array
    {
        return ['message' => 'Plugin component'];
    }
}

class UnavailablePickerWidget extends DashboardVueWidget
{
    public static function isSelectable(): bool
    {
        throw new LogicException('Only the widget picker needs to check this type.');
    }
}
