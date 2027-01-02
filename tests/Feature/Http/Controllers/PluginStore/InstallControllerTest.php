<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\PluginStore\InstallController;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Support\Api;
use CraftCms\Cms\Support\Composer;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::find()->one());

    $this->hashedData = Crypt::encrypt(Json::encode([
        'packageName' => 'craftcms/test-plugin',
        'handle' => 'test-plugin',
        'edition' => 'standard',
        'version' => '1.0.0',
        'licenseKey' => Str::random(24),
    ]));
});

dataset('routes', [
    'index',
    'craftInstall',
    'enable',
    'migrate',
    'precheck',
    'recheckComposer',
    'composerInstall',
    'composerRemove',
    'finish',
    'updateLicenseInfo',
]);

it('aborts when allow updates is false', function (): void {
    Cms::config()->allowUpdates(false);

    postJson(action([InstallController::class, 'index']))->assertForbidden();
});

it('requires authentication, adminChanges and admin for all routes', function (string $action): void {
    auth()->logout();

    postJson(action([InstallController::class, $action]))->assertUnauthorized();

    CraftCms\Cms\User\Models\User::first()->update(['admin' => false]);
    UserPermissions::saveUserPermissions(CraftCms\Cms\User\Models\User::first()->id, ['accessCp']);
    actingAs(User::find()->one());

    postJson(action([InstallController::class, $action]))->assertForbidden();

    CraftCms\Cms\User\Models\User::first()->update(['admin' => true]);
    actingAs(User::find()->one());
    Cms::config()->allowAdminChanges(false);

    postJson(action([InstallController::class, $action]))->assertForbidden();
})->with('routes');

test('all routes validate data', function (string $action): void {
    if ($action === 'index') {
        postJson(action([InstallController::class, $action]))
            ->assertJsonValidationErrors([
                'packageName',
                'handle',
                'edition',
                'version',
            ]);

        return;
    }

    postJson(action([InstallController::class, $action]), [
        'data' => 'invalid-data',
    ])->assertJsonValidationErrors([
        'data',
    ]);
})->with('routes');

test('index', function (): void {
    postJson(action([InstallController::class, 'index']), [
        'packageName' => 'craftcms/test-plugin',
        'handle' => 'test-plugin',
        'edition' => 'standard',
        'version' => '1.0.0',
    ])
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('updater/Index')
            ->where('title', 'Plugin Installer')
            ->where('initialState.nextUrl', action([InstallController::class, 'precheck']))
            ->where('initialState.finishUrl', action([InstallController::class, 'finish']))
        );
});

test('missing Composer prevents the installation workflow from starting', function (): void {
    $this->partialMock(Composer::class)->shouldReceive('getIsAvailable')->andReturnFalse();

    $state = postJson(action([InstallController::class, 'index']), [
        'packageName' => 'craftcms/test-plugin',
        'handle' => 'test-plugin',
        'edition' => 'standard',
        'version' => '1.0.0',
    ])->assertOk()->viewData('page')['props']['initialState'];

    expect($state['error'])->toBe('Composer 2.2.0 or later must be installed and available in the PATH environment variable.')
        ->and($state)->not->toHaveKey('nextUrl');
});

test('index requires the Yii2 adapter alongside plugins that need it', function (array $input, array $composerRequire, array $requirements): void {
    $composer = $this->partialMock(Composer::class);
    $composer->shouldReceive('getConfig')->andReturn(['require' => $composerRequire]);
    $composer->shouldReceive('install')->once()->with($requirements, Mockery::any());

    $state = postJson(action([InstallController::class, 'index']), [
        'packageName' => 'craftcms/test-plugin',
        'handle' => 'test-plugin',
        'edition' => 'standard',
        'version' => '^1.0.0',
        ...$input,
    ])->viewData('page')['props']['initialState'];

    postJson(action([InstallController::class, 'composerInstall']), [
        'data' => $state['data'],
    ])->assertOk();
})->with([
    'required' => [['requiresYii2Adapter' => '1'], [], ['craftcms/test-plugin' => '^1.0.0', 'craftcms/yii2-adapter' => '*']],
    'required and already in composer.json' => [['requiresYii2Adapter' => '1'], ['craftcms/yii2-adapter' => '^6.0'], ['craftcms/test-plugin' => '^1.0.0']],
    'not required' => [[], [], ['craftcms/test-plugin' => '^1.0.0']],
]);

test('craftInstall preserves cleanup options when Composer is unavailable', function (): void {
    $this->partialMock(Composer::class)->shouldReceive('getIsAvailable')->andReturnFalse();
    $plugins = $this->partialMock(Plugins::class);
    $plugins->shouldReceive('installPlugin')->once()->with('test-plugin', 'standard')
        ->andThrow(new RuntimeException('Installation failed.'));
    $plugins->shouldReceive('getComposerPluginInfo')->with('test-plugin')->andReturnNull();

    postJson(action([InstallController::class, 'craftInstall']), [
        'data' => $this->hashedData,
    ])
        ->assertSee('craftcms\/test-plugin has been added')
        ->assertSee('Leave it uninstalled')
        ->assertSee('Remove it')
        ->assertSee('Troubleshoot');
});

test('enable', function (): void {
    loadTestPlugin();

    postJson(action([InstallController::class, 'enable']), [
        'data' => $this->hashedData,
    ])->assertJsonFragment([
        'nextUrl' => action([InstallController::class, 'migrate']),
        'status' => 'Updating the plugin…',
    ]);
});

test('migrate', function (): void {
    loadTestPlugin();
    Http::fake([Api::craftApiEndpoint().'/updates*' => Http::response(['cms' => []])]);

    postJson(action([InstallController::class, 'enable']), [
        'data' => $this->hashedData,
    ]);

    $data = postJson(action([InstallController::class, 'migrate']), [
        'data' => $this->hashedData,
    ])->assertJsonPath('status', 'Updating license info…')
        ->assertJsonPath('nextUrl', action([InstallController::class, 'updateLicenseInfo']))
        ->assertJsonMissingPath('finished')
        ->json('data');

    // The license info step sends the request, so the migrate request doesn't
    Http::assertNothingSent();

    postJson(action([InstallController::class, 'updateLicenseInfo']), [
        'data' => $data,
    ])->assertJsonFragment([
        'finished' => true,
        'status' => 'All done!',
    ]);

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => str_starts_with($request->url(), Api::craftApiEndpoint().'/updates?'));
});

test('a failed license info update still finishes the install', function (): void {
    Http::fake([Api::craftApiEndpoint().'/updates*' => Http::response([], 500)]);

    postJson(action([InstallController::class, 'updateLicenseInfo']), [
        'data' => $this->hashedData,
    ])->assertOk()->assertJsonFragment([
        'finished' => true,
        'status' => 'All done!',
    ]);
});

test('finish', function (): void {
    postJson(action([InstallController::class, 'finish']), [
        'data' => $this->hashedData,
    ])->assertJsonFragment([
        'finished' => true,
        'returnUrl' => cp_url('plugin-store'),
    ]);
});
