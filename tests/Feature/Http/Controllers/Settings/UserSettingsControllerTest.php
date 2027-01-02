<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\Controllers\Settings\Users\UserFieldsController;
use CraftCms\Cms\Http\Controllers\Settings\Users\UserGroupsController;
use CraftCms\Cms\Http\Controllers\Settings\Users\UserSettingsController;
use CraftCms\Cms\Http\Controllers\Settings\VolumesController;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\UserGroup;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

beforeEach(function (): void {
    actingAs(User::find()->one());

    config()->set('filesystems.disks.user-photo-public', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/user-settings-test/public'),
        'url' => 'https://example.test/uploads',
    ]);
    config()->set('filesystems.disks.user-photo-private', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/user-settings-test/private'),
    ]);
});

it('requires authentication', function (): void {
    Auth::logout();

    get(action([UserSettingsController::class, 'index']))->assertRedirect();
    post(action([UserSettingsController::class, 'renderUi']))->assertRedirect();
    post(action([UserSettingsController::class, 'store']))->assertRedirect();
});

it('leads each user settings screen with a linked Users crumb', function (string $controller): void {
    Edition::set(Edition::Pro);

    get(action([$controller, 'index']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->count('crumbs', 2)
            ->where('crumbs.0.label', 'Settings')
            ->where('crumbs.1.label', 'Users')
            ->where('crumbs.1.href', cp_url('settings/users'))
            ->etc());
})->with([
    'groups' => UserGroupsController::class,
    'fields' => UserFieldsController::class,
    'settings' => UserSettingsController::class,
]);

it('requires admin changes to save settings', function (): void {
    Cms::config()->allowAdminChanges = false;

    get(action([UserSettingsController::class, 'index']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/users/Settings')
            ->where('readOnly', true));

    post(action([UserSettingsController::class, 'renderUi']))->assertForbidden();
    post(action([UserSettingsController::class, 'store']))->assertForbidden();
});

it('renders the inertia user settings screen', function (): void {
    get(action([UserSettingsController::class, 'index']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/users/Settings')
            ->where('title', 'User Settings')
            ->where('ui.values.requireEmailVerification', true)
            ->where('ui.values.allowPublicRegistration', false)
            ->where('ui.refreshable', true)
            ->where('submit.method', 'post')
            ->where('submit.url', action([UserSettingsController::class, 'store']))
            ->where('refreshUrl', action([UserSettingsController::class, 'renderUi']))
            ->where('ui.nodes', function ($nodes): bool {
                $paths = collect($nodes)->pluck('control.path');

                return $paths->contains(['require2fa'])
                    && $paths->contains(['allowPublicRegistration']);
            })
            ->has('subnav', 3))
        ->assertOk();
});

it('only shows settings supported by the current edition', function (): void {
    Edition::set(Edition::Solo);

    get(action([UserSettingsController::class, 'index']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('refreshUrl', null)
            ->where('ui.nodes', function ($nodes): bool {
                $paths = collect($nodes)->pluck('control.path');

                return $paths->doesntContain(['require2fa'])
                    && $paths->doesntContain(['allowPublicRegistration']);
            }));
});

it('uses the control panel route for saving settings', function (): void {
    post(action([UserSettingsController::class, 'store']))
        ->assertRedirectBack()
        ->assertSessionHasNoErrors();

    post(sprintf(
        '/%s/%s/user-settings/save-user-settings',
        Cms::config()->routing->cpTrigger,
        Cms::config()->routing->actionTrigger,
    ))->assertNotFound();
});

it('exposes all user photo volumes', function (): void {
    $publicVolume = Volume::factory()->create([
        'name' => 'Public Photos',
        'handle' => 'publicPhotos',
        'disk' => 'user-photo-public',
    ]);
    $privateVolume = Volume::factory()->create([
        'name' => 'Private Photos',
        'handle' => 'privatePhotos',
        'disk' => 'user-photo-private',
    ]);
    app(Volumes::class)->reset();

    get(action([UserSettingsController::class, 'index']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ui.nodes', function ($nodes) use ($publicVolume, $privateVolume): bool {
                $control = collect($nodes)
                    ->pluck('control')
                    ->firstWhere('path', ['photoVolumeUid']);
                $values = collect($control['props']['options'])->pluck('value');
                $create = collect($control['props']['options'])->firstWhere('value', '__createVolume__');

                return $values->contains((string) $publicVolume->uid)
                    && $values->contains((string) $privateVolume->uid)
                    && $create['data']['create'] === [
                        'url' => action([VolumesController::class, 'create']),
                        'resultKey' => 'volume',
                        'labelField' => 'name',
                        'valueField' => 'uid',
                    ];
            }));
});

it('refreshes public registration fields without losing their current values', function (): void {
    $values = [
        'photoVolumeUid' => '',
        'photoSubpath' => '',
        'require2fa' => false,
        'requireEmailVerification' => true,
        'allowPublicRegistration' => true,
        'validateOnPublicRegistration' => true,
        'deactivateByDefault' => true,
        'defaultGroup' => '',
    ];

    $shown = post(action([UserSettingsController::class, 'renderUi']), [
        'values' => $values,
        'scope' => [],
    ])->assertOk()
        ->assertJsonPath('ui.values.allowPublicRegistration', true)
        ->assertJsonPath('ui.values.validateOnPublicRegistration', true);

    $hidden = post(action([UserSettingsController::class, 'renderUi']), [
        'values' => [...$values, 'allowPublicRegistration' => false],
        'scope' => [],
    ])->assertOk()
        ->assertJsonPath('ui.values.allowPublicRegistration', false)
        ->assertJsonPath('ui.values.validateOnPublicRegistration', true);

    $shownNode = collect(flattenUiNodes($shown->json('ui.nodes')))->firstWhere('control.path', ['validateOnPublicRegistration']);
    $hiddenNode = collect(flattenUiNodes($hidden->json('ui.nodes')))->firstWhere('control.path', ['validateOnPublicRegistration']);

    expect($shownNode['component'])->toBe('craft:field')
        ->and($hiddenNode['component'])->toBe('craft:hidden-field');
});

it('rejects unknown user photo volume uids', function (): void {
    post(action([UserSettingsController::class, 'store']), [
        'photoVolumeUid' => Str::uuid()->toString(),
    ])->assertSessionHasErrors('photoVolumeUid');
});

it('can save a user photo volume uid', function (): void {
    $privateVolume = Volume::factory()->create([
        'name' => 'Private Photos',
        'handle' => 'privatePhotos',
        'disk' => 'user-photo-private',
    ]);
    app(Volumes::class)->reset();

    post(action([UserSettingsController::class, 'store']), [
        'photoVolumeUid' => $privateVolume->uid,
        'photoSubpath' => '{username}',
    ])->assertRedirectBack()
        ->assertSessionHasNoErrors();

    expect(ProjectConfig::get('users.photoVolumeUid'))->toBe($privateVolume->uid)
        ->and(ProjectConfig::get('users.photoSubpath'))->toBe('{username}');
});

test('require2fa only gets saved when above team edition', function (): void {
    Edition::set(Edition::Solo);

    post(action([UserSettingsController::class, 'store']), [
        'require2fa' => 'all',
    ])->assertRedirectBack();

    expect(ProjectConfig::get('users.require2fa'))->toBeFalsy();

    Edition::set(Edition::Team);

    post(action([UserSettingsController::class, 'store']), [
        'require2fa' => 'all',
    ])->assertRedirectBack()
        ->assertSessionHasNoErrors();

    expect(ProjectConfig::get('users.require2fa'))->toBe('all');
});

it('normalizes selected require2fa groups', function (): void {
    Edition::set(Edition::Pro);
    $group = UserGroup::factory()->create();

    post(action([UserSettingsController::class, 'store']), [
        'require2fa' => ['admins', $group->uid],
    ])->assertRedirectBack()
        ->assertSessionHasNoErrors();

    expect(ProjectConfig::get('users.require2fa'))->toBe(['admins', $group->uid]);
});

it('rejects invalid require2fa values', function (): void {
    Edition::set(Edition::Pro);

    post(action([UserSettingsController::class, 'store']), [
        'require2fa' => ['nope'],
    ])->assertSessionHasErrors('require2fa');
});

test('user settings only get saved when above pro edition', function (string $property, mixed $value): void {
    if ($property === 'defaultGroup') {
        $value = UserGroup::factory()->create()->uid;
    }

    Edition::set(Edition::Team);

    $initialValue = ProjectConfig::get("users.$property");

    post(action([UserSettingsController::class, 'store']), [
        $property => $value,
    ])->assertRedirectBack();

    expect(ProjectConfig::get("users.$property"))->toBe($initialValue);

    Edition::set(Edition::Pro);

    post(action([UserSettingsController::class, 'store']), [
        $property => $value,
    ])->assertRedirectBack();

    expect(ProjectConfig::get("users.$property"))->toBe($value);
})->with([
    'require email verification' => ['requireEmailVerification', false],
    'validate public registration' => ['validateOnPublicRegistration', true],
    'allow public registration' => ['allowPublicRegistration', true],
    'deactivate by default' => ['deactivateByDefault', true],
    'default group' => ['defaultGroup', null],
]);
