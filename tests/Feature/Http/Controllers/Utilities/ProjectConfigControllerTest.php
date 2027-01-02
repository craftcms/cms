<?php

declare(strict_types=1);

use CraftCms\Cms\Http\Controllers\Utilities\ProjectConfigController;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;

beforeEach(function (): void {
    actingAs(User::find()->one());
});

it('needs authentication for the routes', function (string $method, array $route): void {
    auth()->logout();

    $this->{$method}(action($route))->assertUnauthorized();

    CraftCms\Cms\User\Models\User::first()->update(['admin' => false]);
    UserPermissions::saveUserPermissions(CraftCms\Cms\User\Models\User::first()->id, ['accessCp']);

    actingAs(User::find()->one());

    $this->{$method}(action($route))->assertForbidden();
})->with([
    ['postJson', [ProjectConfigController::class, 'rebuild']],
    ['postJson', [ProjectConfigController::class, 'discard']],
    ['getJson', [ProjectConfigController::class, 'download']],
]);

it('can rebuild the project config', function (): void {
    post(action([ProjectConfigController::class, 'rebuild']))
        ->assertRedirectBack()
        ->assertCpMessage('success', t('Project config rebuilt successfully.'));
});

it('cannot rebuild the project config if it is readonly', function (): void {
    app(ProjectConfig::class)->readOnly = true;

    post(action([ProjectConfigController::class, 'rebuild']))
        ->assertForbidden();
});

it('can discard the project config changes', function (): void {
    post(action([ProjectConfigController::class, 'discard']))
        ->assertRedirectBack()
        ->assertCpMessage('success', t('External project config changes discarded.'));
});

it('reports when the project config files can’t be written', function (): void {
    $blocker = config_path('craft/project-config-write-blocker');
    File::ensureDirectoryExists(dirname($blocker));
    File::put($blocker, '');
    app(ProjectConfig::class)->folderName = 'project-config-write-blocker/project';

    try {
        post(action([ProjectConfigController::class, 'discard']))
            ->assertRedirectBack()
            ->assertCpMessage('error', t('Project config YAML files can’t be written in this environment.'));
    } finally {
        File::delete($blocker);
    }
});

it('reports when another process is changing the project config', function (): void {
    $lock = Cache::lock(ProjectConfig::MUTEX_NAME, 30);
    expect($lock->get())->toBeTrue();

    try {
        post(action([ProjectConfigController::class, 'discard']))
            ->assertRedirectBack()
            ->assertCpMessage('error', 'Project config is being modified by another process.');
    } finally {
        $lock->release();
    }
});

it('cannot discard the project config changes if it is readonly', function (): void {
    app(ProjectConfig::class)->readOnly = true;

    post(action([ProjectConfigController::class, 'discard']))
        ->assertForbidden();
});

it('can download the project config', function (): void {
    getJson(action([ProjectConfigController::class, 'download']))
        ->assertDownload('project.zip');
});
