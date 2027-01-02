<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\Utilities\DbBackupController;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\Utility\Utilities\DbBackup;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
});

test('unauthorized users cannot access database backup utility', function (): void {
    Cms::config()->cp->disabledUtilities = [DbBackup::id()];

    postJson(action(DbBackupController::class))
        ->assertForbidden();
});

test('download backup returns a file when requested', function (): void {
    Cms::config()->backups->command = 'touch {file}';

    $response = post(
        action(DbBackupController::class),
        ['downloadBackup' => true],
    );

    $response->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect($response->headers->get('Content-Disposition'))->toContain('attachment');
    expect($response->headers->get('Content-Type'))->toStartWith('application/zip');
});

test('download backup request over inertia is redirected', function (): void {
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

test('an inertia visit is sent to download the backup it created', function (): void {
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
    expect($location)->toStartWith(action([DbBackupController::class, 'download']).'?key=');

    $download = get($location);
    $download->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect($download->headers->get('Content-Disposition'))->toContain('attachment');

    // The backup is only handed over once.
    get($location)->assertNotFound();
});

test('a JSON request gets a URL to download the backup it created', function (): void {
    Cms::config()->backups->command = 'touch {file}';

    $response = postJson(action(DbBackupController::class), ['downloadBackup' => true]);

    $response->assertOk()->assertJsonPath('message', 'Backup created.');
    expect($response->headers->get('Content-Type'))->toStartWith('application/json');

    get($response->json('downloadUrl'))->assertOk()->assertDownload();
});

test('overlapping backups each download their own file', function (): void {
    Cms::config()->backups->command = 'echo backup-1 > {file}';
    $first = postJson(action(DbBackupController::class), ['downloadBackup' => true])->json('downloadUrl');
    Cms::config()->backups->command = 'echo backup-2 > {file}';
    $second = postJson(action(DbBackupController::class), ['downloadBackup' => true])->json('downloadUrl');

    $contents = fn (string $url): string => File::get(get($url)->assertOk()->baseResponse->getFile()->getPathname());

    expect($first)->not->toBe($second)
        ->and($contents($second))->toContain('backup-2')
        ->and($contents($first))->toContain('backup-1');
});

test('only the user who made a backup can download it', function (): void {
    Cms::config()->backups->command = 'touch {file}';

    $owner = User::findOne();
    $url = postJson(action(DbBackupController::class), ['downloadBackup' => true])->json('downloadUrl');

    actingAs(UserModel::factory()->admin()->create());

    get($url)->assertNotFound();

    actingAs($owner);

    get($url)->assertOk()->assertDownload();
});
