<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\BaseUpdaterController;
use CraftCms\Cms\Http\Controllers\PluginStore\RemoveController;
use CraftCms\Cms\Support\Composer;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Crypt;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;
use function Pest\Laravel\swap;

beforeEach(function (): void {
    actingAs(User::find()->one());

    $this->hashedData = Crypt::encrypt(Json::encode([
        'packageName' => 'craftcms/test-plugin',
    ]));
});

dataset('routes', [
    'index',
    'precheck',
    'recheckComposer',
    'composerRemove',
    'finish',
]);

test('plugin removals never install Composer packages', function (): void {
    postJson(cp_url('pluginstore/remove/'.BaseUpdaterController::ACTION_COMPOSER_INSTALL), [
        'data' => $this->hashedData,
    ])->assertNotFound();
});

it('uses normal CP routes', function (string $action): void {
    expect(parse_url(action([RemoveController::class, $action]), PHP_URL_PATH))
        ->toStartWith(parse_url(cp_url('pluginstore/remove'), PHP_URL_PATH));
})->with('routes');

it('requires authentication, adminChanges and admin for all routes', function (string $action): void {
    auth()->logout();

    postJson(action([RemoveController::class, $action]))->assertUnauthorized();

    CraftCms\Cms\User\Models\User::first()->update(['admin' => false]);
    UserPermissions::saveUserPermissions(CraftCms\Cms\User\Models\User::first()->id, ['accessCp']);
    actingAs(User::find()->one());

    postJson(action([RemoveController::class, $action]))->assertForbidden();

    CraftCms\Cms\User\Models\User::first()->update(['admin' => true]);
    actingAs(User::find()->one());
    Cms::config()->allowAdminChanges(false);

    postJson(action([RemoveController::class, $action]))->assertForbidden();
})->with('routes');

test('all routes validate data', function (string $action): void {
    if ($action === 'index') {
        postJson(action([RemoveController::class, $action]))
            ->assertJsonValidationErrors([
                'packageName',
            ]);

        return;
    }

    postJson(action([RemoveController::class, $action]), [
        'data' => 'invalid-data',
    ])->assertJsonValidationErrors([
        'data',
    ]);
})->with('routes');

test('index', function (): void {
    postJson(action([RemoveController::class, 'index']), [
        'packageName' => 'craftcms/test-plugin',
    ])
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('updater/Index')
            ->where('initialState.nextUrl', action([RemoveController::class, 'precheck']))
            ->where('initialState.finishUrl', action([RemoveController::class, 'finish']))
        );
});

test('composer-remove', function (): void {
    // Fake the composer uninstall call
    swap(Composer::class, new class extends Composer
    {
        #[Override]
        public function uninstall(array $packages, ?callable $callback = null): void
        {
            $callback('', '');
        }
    });

    postJson(action([RemoveController::class, 'composerRemove']), [
        'data' => $this->hashedData,
    ])->assertJsonFragment([
        'status' => 'The plugin was removed successfully.',
        'nextUrl' => action([RemoveController::class, 'finish']),
    ]);
});

test('missing Composer prevents the removal workflow from starting', function (): void {
    $this->partialMock(Composer::class)->shouldReceive('getIsAvailable')->andReturnFalse();

    postJson(action([RemoveController::class, 'index']), [
        'packageName' => 'craftcms/test-plugin',
    ])->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('initialState.error', 'Composer 2.2.0 or later must be installed and available in the PATH environment variable.')
        ->missing('initialState.nextUrl'));
});

test('finish', function (): void {
    postJson(action([RemoveController::class, 'finish']), [
        'data' => $this->hashedData,
    ])->assertJsonFragment([
        'finished' => true,
        'returnUrl' => \CraftCms\Cms\cp_url('settings/plugins'),
    ]);
});
