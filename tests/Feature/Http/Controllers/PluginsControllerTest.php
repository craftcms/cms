<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Component\MissingComponents;
use CraftCms\Cms\Http\Controllers\PluginsController;
use CraftCms\Cms\License\LicenseInfoRefresh;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Api;
use CraftCms\Cms\Support\Composer;
use CraftCms\Cms\Tests\TestClasses\TestPlugin\src\TestPlugin;
use CraftCms\Cms\Tests\TestClasses\TestPlugin\src\TestPluginSettingsRequest;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;
use function CraftCms\Cms\template;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());

    // Load test plugin
    loadTestPlugin();

    TestPlugin::$useSettings = true;
    TestPlugin::$useSettingsUi = true;
    TestPlugin::$settingsRequestClass = Request::class;
});

test('requires authentication', function (): void {
    Auth::logout();

    get(action([PluginsController::class, 'index']))->assertRedirect();
    postJson(action([PluginsController::class, 'install'], ['test-plugin']))->assertUnauthorized();
    postJson(action([PluginsController::class, 'uninstall'], ['test-plugin']))->assertUnauthorized();
    postJson(action([PluginsController::class, 'enable'], ['test-plugin']))->assertUnauthorized();
    postJson(action([PluginsController::class, 'disable'], ['test-plugin']))->assertUnauthorized();
    postJson(action([PluginsController::class, 'renderSettingsUi'], ['test-plugin']))->assertUnauthorized();
});

test('index shows plugin list page', function (): void {
    get(action([PluginsController::class, 'index']))
        ->assertOk()
        ->assertSee(t('Plugins'));
});

test('index shows read-only state when allowAdminChanges is false', function (): void {
    Cms::config()->allowAdminChanges = false;

    get(action([PluginsController::class, 'index']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('settings/Plugins')
            ->where('readOnly', true)
        );
});

test('explains disabled package actions only when Composer is the restriction', function (bool $available, bool $allowUpdates, bool $allowAdminChanges, ?string $reason): void {
    Cms::config()->allowUpdates = $allowUpdates;
    Cms::config()->allowAdminChanges = $allowAdminChanges;
    $composer = $this->partialMock(Composer::class);
    $composer->shouldReceive('getIsAvailableForUi')->andReturn($available);
    $composer->shouldNotReceive('getIsAvailable');

    get(action([PluginsController::class, 'index']))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('composerUnavailableReason', $reason));
})->with([
    'missing Composer' => [false, true, true, 'Composer 2.2.0 or later must be installed and available in the PATH environment variable.'],
    'available Composer' => [true, true, true, null],
    'updates disabled' => [false, false, true, null],
    'read only' => [false, true, false, null],
]);

test('install validates edition', function (): void {
    postJson(action([PluginsController::class, 'install'], ['test-plugin']), [
        'edition' => [],
    ])->assertJsonValidationErrors(['edition']);
});

test('install returns success message on successful installation', function (): void {
    $plugins = app(Plugins::class);
    $plugins->enablePlugin('test-plugin');
    $plugins->uninstallPlugin('test-plugin');

    expect($plugins->isPluginInstalled('test-plugin'))->toBeFalse();

    postJson(action([PluginsController::class, 'install'], ['test-plugin']))
        ->assertOk()
        ->assertJsonPath('message', 'Plugin installed.');

    expect($plugins->isPluginInstalled('test-plugin'))->toBeTrue()
        ->and($plugins->isPluginEnabled('test-plugin'))->toBeTrue();
});

test('plugin actions return the plugin’s updated info', function (): void {
    $act = fn (string $action) => postJson(action([PluginsController::class, $action], ['test-plugin']))
        ->assertOk()
        ->assertJsonPath('plugin.handle', 'test-plugin');

    $act('disable')->assertJsonPath('plugin.isInstalled', true)->assertJsonPath('plugin.isEnabled', false)->assertJsonPath('plugin.hasCpSettings', false);
    $act('enable')->assertJsonPath('plugin.isEnabled', true)->assertJsonPath('plugin.hasCpSettings', true);
    $act('uninstall')->assertJsonPath('plugin.isInstalled', false)->assertJsonPath('plugin.isEnabled', false)->assertJsonPath('plugin.hasCpSettings', false);
    $act('install')->assertJsonPath('plugin.isInstalled', true)->assertJsonPath('plugin.isEnabled', true)->assertJsonPath('plugin.hasCpSettings', true);
});

test('plugin changes report to the Craft API once, after the response', function (): void {
    Http::fake([Api::craftApiEndpoint().'/updates*' => Http::response(['cms' => []])]);
    $plugins = app(Plugins::class);
    $plugins->enablePlugin('test-plugin');
    $plugins->uninstallPlugin('test-plugin');
    app(LicenseInfoRefresh::class)->cancel();

    postJson(action([PluginsController::class, 'install'], ['test-plugin']))->assertOk();
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => str_starts_with($request->url(), Api::craftApiEndpoint().'/updates?'));

    postJson(action([PluginsController::class, 'disable'], ['test-plugin']))->assertOk();
    Http::assertSentCount(2);

    get(action([PluginsController::class, 'index']))->assertOk();
    Http::assertSentCount(2);
});

test('missing component actions target plugin CP routes', function (string $action, string $label): void {
    $html = template('_special/missing-component', [
        'error' => 'Missing plugin',
        'iconUrl' => '/icon.svg',
        'iconSvg' => null,
        'pluginName' => 'Test Plugin',
        'action' => [
            'label' => $label,
            'url' => cp_url("settings/plugins/test-plugin/$action"),
            'method' => 'post',
        ],
    ], TemplateMode::Cp);

    expect($html)
        ->toContain('form="x"')
        ->toContain('formaction="'.cp_url("settings/plugins/test-plugin/$action").'"')
        ->not->toContain('data-action=');
})->with([
    'install' => ['install', 'Install'],
    'enable' => ['enable', 'Enable'],
]);

test('missing component resolution preserves legacy plugin store actions', function (): void {
    $presentation = app(MissingComponents::class)->resolve('craft\redactor\Field');

    expect($presentation)
        ->toMatchArray([
            'error' => 'Support for Redactor fields has been moved to a plugin.',
            'pluginName' => 'Redactor',
            'action' => [
                'label' => 'Install',
                'url' => cp_url('plugin-store/redactor'),
                'method' => 'get',
            ],
        ]);
});

test('missing component resolution hides plugin actions in read-only mode', function (): void {
    Cms::config()->allowAdminChanges = false;

    expect(app(MissingComponents::class)->resolve(TestPlugin::class))
        ->toMatchArray([
            'pluginName' => null,
            'action' => null,
        ]);
});

test('switchEdition validates edition field', function (): void {
    postJson(action([PluginsController::class, 'switchEdition'], ['test-plugin']))
        ->assertJsonValidationErrors(['edition']);
});

test('switchEdition changes the plugin edition', function (): void {
    postJson(action([PluginsController::class, 'switchEdition'], ['test-plugin']), [
        'edition' => 'pro',
    ])->assertOk();

    expect(app(Plugins::class)->getPlugin('test-plugin')->edition)->toBe('pro');
});

test('editSettings returns 404 for non-existent plugin', function (): void {
    get(action([PluginsController::class, 'editSettings'], ['non-existent-plugin']))
        ->assertNotFound();
});

test('editSettings returns 403 when allowAdminChanges is false and plugin lacks readonly support', function (): void {
    Cms::config()->allowAdminChanges = false;

    app(Plugins::class)->getPlugin('test-plugin')->hasReadOnlyCpSettings = false;

    get(action([PluginsController::class, 'editSettings'], ['test-plugin']))
        ->assertForbidden();
});

test('editSettings loads for existing plugin', function (): void {
    app(Plugins::class)->getPlugin('test-plugin')->getSettings()->foo = 'saved value';

    get(action([PluginsController::class, 'editSettings'], ['test-plugin']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Ui')
            ->where('title', 'Test Plugin')
            ->where('ui.scope', ['settings'])
            ->where('ui.values.settings.foo', 'saved value')
            ->where('ui.nodes.0.control.path', ['settings', 'foo'])
            ->where('ui.nodes.0.control.mode', 'editable')
        );
});

test('editSettings renders settings validation errors', function (): void {
    app(Plugins::class)->getPlugin('test-plugin')->getSettings()->errors()->add('foo', 'Foo is invalid.');

    get(action([PluginsController::class, 'editSettings'], ['test-plugin']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ui.errors.0.path', ['settings', 'foo'])
            ->where('ui.errors.0.messages', ['Foo is invalid.'])
        );
});

test('plugin settings UI targets the plugin CP route', function (): void {
    get(action([PluginsController::class, 'editSettings'], ['test-plugin']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('submit', [
                'method' => 'post',
                'url' => cp_url('settings/plugins/test-plugin'),
            ])
        );
});

test('plugin settings UI is refreshable', function (): void {
    get(action([PluginsController::class, 'editSettings'], ['test-plugin']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ui.refreshable', true)
            ->where('refreshUrl', action([PluginsController::class, 'renderSettingsUi'], ['test-plugin']))
        );

    postJson(action([PluginsController::class, 'renderSettingsUi'], ['test-plugin']), [
        'values' => ['foo' => 'show-bar', 'bar' => 'unsaved value'],
        'scope' => ['settings'],
    ])
        ->assertOk()
        ->assertJsonPath('ui.scope', ['settings'])
        ->assertJsonPath('ui.refreshable', true)
        ->assertJsonPath('ui.values.settings.foo', 'show-bar')
        ->assertJsonPath('ui.values.settings.bar', 'unsaved value')
        ->assertJsonPath('ui.nodes.1.props.dependsOn', ['settings', 'foo'])
        ->assertJsonPath('ui.nodes.1.children.0.control.path', ['settings', 'bar']);
});

test('editSettings returns read-only settings response when supported', function (): void {
    Cms::config()->allowAdminChanges = false;

    get(action([PluginsController::class, 'editSettings'], ['test-plugin']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('readOnly', true)
            ->where('ui.refreshable', false)
            ->where('ui.nodes.0.control.mode', 'readOnly')
            ->missing('refreshUrl')
        );
});

test('standard editable settings responses require a settings model', function (): void {
    TestPlugin::$useSettings = false;
    $plugin = new class(app()) extends TestPlugin {};
    $plugin->handle = 'test-plugin';

    expect(fn () => $plugin->getSettingsResponse())
        ->toThrow(LogicException::class, 'must provide a settings model');
});

test('standard settings responses require a UI', function (): void {
    TestPlugin::$useSettingsUi = false;
    $plugin = new class(app()) extends TestPlugin {};
    $plugin->handle = 'test-plugin';

    expect(fn () => $plugin->getSettingsResponse())
        ->toThrow(LogicException::class, 'must return a Ui from settingsUi()');
});

test('plugins can override editable and read-only settings responses', function (): void {
    $plugin = new class(app()) extends TestPlugin
    {
        public function getSettingsResponse(): mixed
        {
            return response('custom editable response');
        }

        public function getReadOnlySettingsResponse(): mixed
        {
            return response('custom read-only response');
        }
    };
    $controller = app(PluginsController::class);

    expect($controller->editSettings('custom', $plugin)->getContent())->toBe('custom editable response');

    Cms::config()->allowAdminChanges = false;

    expect($controller->editSettings('custom', $plugin)->getContent())->toBe('custom read-only response');
});

test('saveSettings validates settings', function (): void {
    postJson(action([PluginsController::class, 'saveSettings'], ['test-plugin']), [
        'settings' => 'invalid',
    ])->assertJsonValidationErrors(['settings']);
});

test('saveSettings returns 404 for non-existent plugin', function (): void {
    postJson(action([PluginsController::class, 'saveSettings'], ['non-existent-plugin']))
        ->assertNotFound();
});

test('saveSettings persists plugin settings', function (bool $json): void {
    $response = $this->{$json ? 'postJson' : 'post'}(action([PluginsController::class, 'saveSettings'], ['test-plugin']), [
        'settings' => ['foo' => 'bar', 'bar' => 'baz'],
    ]);

    $json ? $response->assertOk() : $response->assertRedirect();

    $settings = app(Plugins::class)->getPlugin('test-plugin')->getSettings();

    expect($settings->foo)->toBe('bar');
    expect($settings->bar)->toBe('baz');
})->with(['JSON' => true, 'form' => false]);

test('saveSettings without a posted redirect returns to the settings page, not the Referer', function (): void {
    // Save and continue editing posts no `redirect`, and some browsers send
    // only the origin as the Referer.
    $this->withHeader('Referer', url('/'))
        ->post(action([PluginsController::class, 'saveSettings'], ['test-plugin']), [
            'settings' => ['foo' => 'bar', 'bar' => 'baz'],
        ])
        ->assertRedirect(cp_url('settings/plugins/test-plugin'));
});

test('saveSettings returns settings model validation errors for JSON requests without saving', function (): void {
    $url = action([PluginsController::class, 'saveSettings'], ['test-plugin']);
    app(ProjectConfig::class)->set('plugins.test-plugin.settings', ['foo' => 'saved value', 'bar' => 'saved bar']);

    postJson($url, ['settings' => ['foo' => '', 'bar' => 'unsaved bar']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['settings.foo' => 'The foo field is required.']);

    expect(app(ProjectConfig::class)->get('plugins.test-plugin.settings'))
        ->toMatchArray(['foo' => 'saved value', 'bar' => 'saved bar']);
});

test('saveSettings redirects form requests back with settings model errors without saving', function (): void {
    $editUrl = action([PluginsController::class, 'editSettings'], ['test-plugin']);
    app(ProjectConfig::class)->set('plugins.test-plugin.settings', ['foo' => 'saved value', 'bar' => 'saved bar']);

    $this->from($editUrl)
        ->post(action([PluginsController::class, 'saveSettings'], ['test-plugin']), [
            'settings' => ['foo' => '', 'bar' => 'unsaved bar'],
        ])
        ->assertRedirect($editUrl)
        ->assertSessionHasErrors(['settings.foo' => 'The foo field is required.']);

    expect(app(ProjectConfig::class)->get('plugins.test-plugin.settings'))
        ->toMatchArray(['foo' => 'saved value', 'bar' => 'saved bar']);
});

test('saveSettings uses plugin form request validation', function (): void {
    TestPlugin::$settingsRequestClass = TestPluginSettingsRequest::class;

    postJson(action([PluginsController::class, 'saveSettings'], ['test-plugin']), [
        'settings' => ['foo' => 'invalid'],
    ])->assertJsonValidationErrors(['settings.foo']);

    expect(app(Plugins::class)->getPlugin('test-plugin')->getSettings()->foo)->toBeNull();

    postJson(action([PluginsController::class, 'saveSettings'], ['test-plugin']), [
        'settings' => ['foo' => 'via-form-request', 'bar' => 'raw-only'],
    ])->assertOk();

    $settings = app(Plugins::class)->getPlugin('test-plugin')->getSettings();

    expect($settings->foo)->toBe('via-form-request');
    expect($settings->bar)->toBeNull();
});

test('respects read-only mode for install', function (): void {
    Cms::config()->allowAdminChanges = false;

    postJson(action([PluginsController::class, 'install'], ['test-plugin']))
        ->assertForbidden();
});

test('respects read-only mode for uninstall', function (): void {
    Cms::config()->allowAdminChanges = false;

    postJson(action([PluginsController::class, 'uninstall'], ['test-plugin']))
        ->assertForbidden();
});

test('respects read-only mode for enable', function (): void {
    Cms::config()->allowAdminChanges = false;

    postJson(action([PluginsController::class, 'enable'], ['test-plugin']))
        ->assertForbidden();
});

test('respects read-only mode for disable', function (): void {
    Cms::config()->allowAdminChanges = false;

    postJson(action([PluginsController::class, 'disable'], ['test-plugin']))
        ->assertForbidden();
});

test('respects read-only mode for switchEdition', function (): void {
    Cms::config()->allowAdminChanges = false;

    postJson(action([PluginsController::class, 'switchEdition'], ['test-plugin']), [
        'edition' => 'pro',
    ])
        ->assertForbidden();
});

test('respects read-only mode for saveSettings', function (bool $json): void {
    Cms::config()->allowAdminChanges = false;

    $this->{$json ? 'postJson' : 'post'}(action([PluginsController::class, 'saveSettings'], ['test-plugin']), [
        'settings' => ['foo' => 'not allowed'],
    ])
        ->assertForbidden();

    expect(app(Plugins::class)->getPlugin('test-plugin')->getSettings()->foo)->toBeNull();
})->with(['JSON' => true, 'form' => false]);

test('respects read-only mode for settings UI refresh', function (): void {
    Cms::config()->allowAdminChanges = false;

    postJson(action([PluginsController::class, 'renderSettingsUi'], ['test-plugin']), [
        'values' => [],
        'scope' => ['settings'],
    ])->assertForbidden();
});

test('enableAll and disableAll toggle every installed plugin', function (): void {
    $plugins = app(Plugins::class);
    $plugins->disablePlugin('test-plugin');

    postJson(action([PluginsController::class, 'enableAll']))
        ->assertOk()
        ->assertJsonPath('message', 'Plugins enabled.');

    expect($plugins->isPluginEnabled('test-plugin'))->toBeTrue();

    postJson(action([PluginsController::class, 'disableAll']))
        ->assertOk()
        ->assertJsonPath('message', 'Plugins disabled.');

    expect($plugins->isPluginEnabled('test-plugin'))->toBeFalse();
});

test('respects read-only mode for enableAll and disableAll', function (): void {
    Cms::config()->allowAdminChanges = false;

    postJson(action([PluginsController::class, 'enableAll']))->assertForbidden();
    postJson(action([PluginsController::class, 'disableAll']))->assertForbidden();
});
