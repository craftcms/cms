<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Http\Controllers\InstallController;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pest\Mixins\Expectation;

use function Pest\Laravel\postJson;

beforeEach(function () {
    // RefreshDatabase's manager would run Install's afterCommit callbacks before Install's own commit.
    app()->instance('db.transactions', $transactionsManager = new DatabaseTransactionsManager);

    foreach ($this->connectionsToTransact() as $name) {
        DB::connection($name)->rollBack(0);
        DB::connection($name)->setTransactionManager($transactionsManager);
    }

    // The next test reinstalls Craft, since this one wipes the database.
    RefreshDatabaseState::$migrated = false;

    Artisan::call('db:wipe');
    Context::forgetHidden('craft.info');
    Context::forgetHidden('craft.isInstalled');
    Cms::setIsInstalled(false);
    app(ProjectConfig::class)->reset();
    Cache::lock(ProjectConfig::MUTEX_NAME)->forceRelease();
});

it('runs app migrations that reference Craft tables on a fresh install', function (Closure $install) {
    $databasePath = app()->databasePath();
    app()->useDatabasePath(dirname(__DIR__, 2).'/Fixtures/InstallApp');

    try {
        $install();

        expect(DB::table('grades')->pluck('element_id')->all())
            ->toEqual(DB::table('elements')->pluck('id')->all())
            ->not->toBeEmpty()
            ->and(Schema::getForeignKeys('grades'))->toHaveCount(1)
            ->and(Schema::hasTable('app_notes'))->toBeTrue()
            ->and(app(Migrator::class)->track('content')->getPendingMigrations())->toBe([]);
    } finally {
        app()->useDatabasePath($databasePath);
    }
})->with([
    'craft:install' => [fn (): Expectation => expect(Artisan::call('craft:install', [
        '--username' => 'admin',
        '--email' => 'admin@example.com',
        '--password' => 'Password123!',
        '--siteName' => 'Test',
        '--siteUrl' => '$APP_URL',
        '--language' => 'en-US',
        '--timezone' => 'UTC',
        '--no-interaction' => true,
    ]))->toBe(0)],
    'web installer' => [fn () => postJson(action([InstallController::class, 'install']), [
        'account' => ['email' => 'admin@example.com', 'username' => 'admin', 'password' => 'Password123!'],
        'site' => ['name' => 'Test', 'baseUrl' => '$APP_URL', 'language' => 'en-US', 'timezone' => 'UTC'],
    ])->assertOk()],
]);

it('keeps Craft installed and the app migration pending when an app migration fails in the web installer', function () {
    $databasePath = app()->databasePath();
    app()->useDatabasePath(dirname(__DIR__, 2).'/Fixtures/InstallAppFailing');

    try {
        postJson(action([InstallController::class, 'install']), [
            'account' => ['email' => 'admin@example.com', 'username' => 'admin', 'password' => 'Password123!'],
            'site' => ['name' => 'Test', 'baseUrl' => '$APP_URL', 'language' => 'en-US', 'timezone' => 'UTC'],
        ])
            ->assertBadRequest()
            ->assertJsonPath('message', 'Craft was installed, but the app’s migrations failed: App migration failed.');

        expect(Cms::isInstalled(true))->toBeTrue()
            ->and(array_map(basename(...), app(Migrator::class)->track('content')->getPendingMigrations()))
            ->toBe(['2026_01_01_000000_fail.php']);
    } finally {
        app()->useDatabasePath($databasePath);
    }
});
