<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\Utilities\DbBackupController;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Utility\Utilities\DbBackup;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function () {
    actingAs(User::findOne());
});

test('unauthorized users cannot access database backup utility', function () {
    Cms::config()->cp->disabledUtilities = [DbBackup::id()];

    postJson(action(DbBackupController::class))
        ->assertForbidden();
});

test('download backup returns a file when requested', function () {
    Cms::config()->backups->command = 'touch {file}';

    $response = post(
        action(DbBackupController::class),
        ['downloadBackup' => true],
    );

    $response->assertOk();
    expect($response->headers->get('Content-Disposition'))->toContain('attachment');
    expect($response->headers->get('Content-Type'))->toStartWith('application/zip');
});

test('download backup request over inertia is redirected', function () {
    Cms::config()->backups->command = 'touch {file}';

    post(
        action(DbBackupController::class),
        ['downloadBackup' => false],
        [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
        ],
    )->assertRedirect();
});

test('an inertia visit is sent to download the backup it created', function () {
    Cms::config()->backups->command = 'touch {file}';

    $response = post(
        action(DbBackupController::class),
        ['downloadBackup' => true],
        [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
        ],
    );

    $response->assertConflict();
    $location = $response->headers->get('X-Inertia-Location');
    expect($location)->toBe(action([DbBackupController::class, 'download']));

    $download = get($location);
    $download->assertOk();
    expect($download->headers->get('Content-Disposition'))->toContain('attachment');

    // The backup is only handed over once.
    get($location)->assertNotFound();
});
