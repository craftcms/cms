<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Commands\MigrateCommand;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Shared\Models\Info;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\Facades\ProjectConfig as ProjectConfigFacade;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Update\Maintenance;
use CraftCms\Cms\Update\Updates;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Events\MaintenanceModeEnabled;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Prompts\Prompt;
use Symfony\Component\Yaml\Yaml;

use function Pest\Laravel\artisan;

afterEach(function (): void {
    MigrateCommand::flushState();
});

afterAll(function (): void {
    RefreshDatabaseState::$migrated = false;
});

it('runs migrations', function (): void {
    DB::table(Table::MIGRATIONS)->delete();

    expect(DB::table(Table::MIGRATIONS)->count())->toBe(0);

    artisan('craft:migrate:all')
        ->expectsOutputToContain('Checking for pending migrations')
        ->expectsOutputToContain('new Craft migrations to be applied:')
        ->expectsConfirmation('Apply the above migrations?', 'yes')
        ->expectsOutputToContain('Application is now in maintenance mode.')
        ->expectsConfirmation('Create database backup?', 'no')
        ->expectsOutputToContain('Application is now live.')
        ->run();

    expect(DB::table(Table::MIGRATIONS)->count())->toBeGreaterThan(0);
});

it('only prints the SQL when pretending', function (): void {
    Info::fetch()->update(['migrationsHash' => null]);
    app()->forgetInstance(Updates::class);

    // Other parallel test processes would see a migration in the shared migrations folder
    $path = sys_get_temp_dir().'/'.uniqid('craft-pretend-test-');
    File::ensureDirectoryExists($path);
    $migration = "$path/2026_01_01_000000_create_pretend_test.php";
    MigrateCommand::registerMigrator(fn () => app(Migrator::class)->track('pretend-test')->setPaths([$path]));
    File::put($migration, '<?php return new class extends Illuminate\Database\Migrations\Migration {
        public function up(): void
        {
            $GLOBALS["pretendTestSystemName"] = CraftCms\Cms\Support\Facades\ProjectConfig::get("system.name");
            Illuminate\Support\Facades\Schema::create("pretend_test", fn ($table) => $table->id());
            CraftCms\Cms\Support\Facades\ProjectConfig::set("pretendTest", true);
            CraftCms\Cms\Support\Facades\ProjectConfig::saveModifiedConfigData();
            CraftCms\Cms\Support\Facades\ProjectConfig::set("pretendTestUnsaved", true);
        }
    };');

    $delta = Path::configDelta(ProjectConfig::CONFIG_DELTA_FILENAME);
    File::delete($delta);

    app(ProjectConfig::class)->regenerateExternalConfig();

    // Migrations read the project config from the database, not the cache
    $systemName = app(ProjectConfig::class)->get('system.name');
    $configVersion = DB::table(Table::INFO)->value('configVersion');
    Cache::flush();

    // With automatic YAML writes, project config changes would mark the YAML files as parsed when the command finishes
    app()->forgetInstance(ProjectConfig::class);
    ProjectConfigFacade::clearResolvedInstance(ProjectConfig::class);
    app(ProjectConfig::class)->writeYamlAutomatically = true;

    try {
        $exitCode = Artisan::call('craft:migrate:all', [
            '--force' => true,
            '--pretend' => true,
            '--no-interaction' => true,
        ]);
        $output = Artisan::output();
    } finally {
        File::deleteDirectory($path);
    }

    $connection = Schema::getConnection();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('create table '.$connection->getSchemaGrammar()->wrapTable('pretend_test'))
        ->and($output)->toContain('insert into '.$connection->getQueryGrammar()->wrapTable(Table::PROJECTCONFIG))
        ->and($output)->toContain("'pretendTestUnsaved'")
        ->and($GLOBALS['pretendTestSystemName'])->toBe($systemName)
        ->and($output)->not->toContain('maintenance mode');

    $projectConfig = app(ProjectConfig::class);

    expect($projectConfig->waitingToUpdateParsedConfigTimes)->toBeFalse();

    $projectConfig->flushChanges();
    $projectConfig->reset();

    expect(File::exists($delta))->toBeFalse()
        ->and(Schema::hasTable('pretend_test'))->toBeFalse()
        ->and($projectConfig->get('pretendTest'))->toBeNull()
        ->and(DB::table(Table::MIGRATIONS)->where('migration', '2026_01_01_000000_create_pretend_test')->exists())->toBeFalse()
        ->and(DB::table(Table::INFO)->value('migrationsHash'))->toBeNull()
        ->and(DB::table(Table::INFO)->value('configVersion'))->toBe($configVersion);
});

it('keeps a site that is already down in maintenance mode after migrating', function (): void {
    DB::table(Table::MIGRATIONS)->delete();
    app()->maintenanceMode()->activate(['secret' => 'admin']);

    try {
        artisan('craft:migrate:all', ['--track' => 'craft', '--force' => true, '--no-backup' => true, '--no-interaction' => true])
            ->doesntExpectOutputToContain('Application is now live.')
            ->assertSuccessful();

        expect(DB::table(Table::MIGRATIONS)->count())->toBeGreaterThan(0)
            ->and(app()->isDownForMaintenance())->toBeTrue()
            ->and(app()->maintenanceMode()->data())->toMatchArray(['secret' => 'admin']);
    } finally {
        app()->maintenanceMode()->deactivate();
    }
});

it('brings a site a failed migration run left down back up after migrating', function (): void {
    DB::table(Table::MIGRATIONS)->delete();
    app()->maintenanceMode()->activate(['craftMigrate' => true]);

    try {
        artisan('craft:migrate:all', ['--track' => 'craft', '--force' => true, '--no-backup' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Application is now live.')
            ->assertSuccessful();

        expect(DB::table(Table::MIGRATIONS)->count())->toBeGreaterThan(0)
            ->and(app()->isDownForMaintenance())->toBeFalse();
    } finally {
        app()->maintenanceMode()->deactivate();
    }
});

it('brings a site a failed migration run left down back up when there is nothing to migrate', function (): void {
    app()->maintenanceMode()->activate(['craftMigrate' => true]);

    try {
        artisan('craft:migrate:all', ['--force' => true, '--no-backup' => true, '--noContent' => true])
            ->expectsOutputToContain('No new migrations found.')
            ->expectsOutputToContain('Application is now live.')
            ->assertSuccessful();

        expect(app()->isDownForMaintenance())->toBeFalse();
    } finally {
        app()->maintenanceMode()->deactivate();
    }
});

it('keeps a site a failed migration run left down while another track has pending migrations', function (bool $craftPending): void {
    // Like `craft:up`'s first run, which skips the track whose migration failed
    $path = sys_get_temp_dir().'/'.uniqid('craft-pending-test-');
    File::ensureDirectoryExists($path);
    File::put("$path/2026_01_01_000000_pending_test.php", '<?php return new class extends Illuminate\Database\Migrations\Migration {
        public function up(): void
        {
        }
    };');
    MigrateCommand::registerMigrator(fn () => app(Migrator::class)->track('pending-test')->setPaths([$path]));
    if ($craftPending) {
        DB::table(Table::MIGRATIONS)->where('track', 'craft')->delete();
    }
    app()->maintenanceMode()->activate(['craftMigrate' => true]);

    try {
        artisan('craft:migrate:all', ['--track' => 'craft', '--force' => true, '--no-backup' => true, '--no-interaction' => true])
            ->doesntExpectOutputToContain('Application is now live.')
            ->assertSuccessful();

        expect(app()->isDownForMaintenance())->toBeTrue();
    } finally {
        File::deleteDirectory($path);
        app()->maintenanceMode()->deactivate();
    }
})->with([
    'nothing to migrate' => false,
    'after migrating' => true,
]);

it('keeps a site a failed migration run left down while a Craft migration is pending with a matching hash', function (): void {
    // Like after rolling back a Craft migration
    $lastMigration = DB::table(Table::MIGRATIONS)->where('track', 'craft')->orderByDesc('id')->value('migration');
    DB::table(Table::MIGRATIONS)->where('migration', $lastMigration)->delete();
    app(Updates::class)->updateCraftVersionInfo(false);
    app()->maintenanceMode()->activate(['craftMigrate' => true]);

    try {
        artisan('craft:migrate:all', ['--track' => 'content', '--force' => true, '--no-backup' => true, '--no-interaction' => true])
            ->expectsOutputToContain('No new migrations found.')
            ->doesntExpectOutputToContain('Application is now live.')
            ->assertSuccessful();

        expect(app()->isDownForMaintenance())->toBeTrue();
    } finally {
        app()->maintenanceMode()->deactivate();
    }
});

it('keeps the site down when an admin turns maintenance mode on right after the command does', function (): void {
    $path = sys_get_temp_dir().'/'.uniqid('craft-race-test-');
    File::ensureDirectoryExists($path);
    File::put("$path/2026_01_01_000000_race_test.php", '<?php return new class extends Illuminate\Database\Migrations\Migration {
        public function up(): void
        {
        }
    };');
    MigrateCommand::registerMigrator(fn () => app(Migrator::class)->track('race-test')->setPaths([$path]));
    Event::listen(MaintenanceModeEnabled::class, fn () => app(Maintenance::class)->set(true, null));

    try {
        artisan('craft:migrate:all', ['--track' => 'race-test', '--force' => true, '--no-backup' => true, '--no-interaction' => true])
            ->doesntExpectOutputToContain('Application is now live.')
            ->assertSuccessful();

        expect(app()->isDownForMaintenance())->toBeTrue();
    } finally {
        File::deleteDirectory($path);
        DB::table(Table::MIGRATIONS)->where('track', 'race-test')->delete();
        app()->maintenanceMode()->deactivate();
    }
});

it('keeps the site down when an admin turns maintenance mode on while migrations run', function (): void {
    $path = sys_get_temp_dir().'/'.uniqid('craft-takeover-test-');
    File::ensureDirectoryExists($path);
    File::put("$path/2026_01_01_000000_takeover_test.php", '<?php return new class extends Illuminate\Database\Migrations\Migration {
        public function up(): void
        {
            app(CraftCms\Cms\Update\Maintenance::class)->set(true, null);
        }
    };');
    MigrateCommand::registerMigrator(fn () => app(Migrator::class)->track('takeover-test')->setPaths([$path]));

    try {
        artisan('craft:migrate:all', ['--track' => 'takeover-test', '--force' => true, '--no-backup' => true, '--no-interaction' => true])
            ->doesntExpectOutputToContain('Application is now live.')
            ->assertSuccessful();

        expect(app()->isDownForMaintenance())->toBeTrue();
    } finally {
        File::deleteDirectory($path);
        DB::table(Table::MIGRATIONS)->where('track', 'takeover-test')->delete();
        app()->maintenanceMode()->deactivate();
    }
});

it('marks the site as down for migrations when a migration fails', function (): void {
    $migrator = Mockery::mock(Migrator::class);
    $migrator->expects('getTrack')->andReturn('custom');
    $migrator->expects('getPendingMigrations')->andReturn(['2026_01_01_000000_custom']);
    $migrator->allows('setOutput')->andReturnSelf();
    $migrator->allows('getMigrationName')->andReturn('Custom migration');
    $migrator->expects('run')->once()->andThrow(new RuntimeException('Migration failed.'));

    MigrateCommand::registerMigrator(fn () => $migrator);

    try {
        artisan('craft:migrate:all', [
            '--force' => true,
            '--no-backup' => true,
            '--no-interaction' => true,
            '--track' => 'custom',
            '--graceful' => true,
        ])->assertSuccessful();

        expect(app()->isDownForMaintenance())->toBeTrue()
            ->and(app()->maintenanceMode()->data())->toMatchArray(['craftMigrate' => true]);
    } finally {
        app()->maintenanceMode()->deactivate();
    }
});

it('keeps a site that is already down in maintenance mode when pretending', function (): void {
    Info::fetch()->update(['migrationsHash' => null]);
    app()->forgetInstance(Updates::class);
    app()->maintenanceMode()->activate([]);

    try {
        artisan('craft:migrate:all', [
            '--force' => true,
            '--pretend' => true,
            '--track' => 'craft',
            '--no-interaction' => true,
        ])->assertSuccessful();

        expect(app()->isDownForMaintenance())->toBeTrue();
    } finally {
        app()->maintenanceMode()->deactivate();
    }
});

it('does not write the project config YAML when pretending', function (): void {
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->writeYamlAutomatically = true;

    expect($projectConfig->getDoesExternalConfigExist())->toBeFalse();

    artisan('craft:migrate:all', [
        '--force' => true,
        '--pretend' => true,
        '--track' => 'custom',
    ])->assertSuccessful();

    expect($projectConfig->getDoesExternalConfigExist())->toBeFalse();
});

it('previews project config changes alongside pending YAML changes in read-only mode', function (): void {
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->writeYamlAutomatically = true;
    $projectConfig->regenerateExternalConfig();
    $projectConfig->readOnly = true;

    $file = Path::config($projectConfig->folderName).'/'.ProjectConfig::CONFIG_FILENAME;
    $yaml = Yaml::parseFile($file);
    $yaml['system']['name'] = 'Pending Name';
    file_put_contents($file, Yaml::dump($yaml, 20));

    MigrateCommand::registerMigrator(function () {
        $migrator = Mockery::mock(Migrator::class);
        $migrator->allows('getTrack')->andReturn('custom');
        $migrator->allows('getPendingMigrations')->andReturn(['2026_01_01_000000_custom']);
        $migrator->allows('setOutput')->andReturnSelf();
        $migrator->allows('getMigrationName')->andReturn('Custom migration');
        $migrator->expects('run')->andReturnUsing(function (): array {
            ProjectConfigFacade::set('pretendTest', true);

            return [];
        });

        return $migrator;
    });

    artisan('craft:migrate:all', [
        '--force' => true,
        '--pretend' => true,
        '--no-interaction' => true,
        '--track' => 'custom',
    ])->assertSuccessful();

    expect($projectConfig->readOnly)->toBeTrue()
        ->and($projectConfig->writeYamlAutomatically)->toBeTrue()
        ->and(Yaml::parseFile($file)['system']['name'])->toBe('Pending Name');
});

it('leaves a Yii-era migration table alone when pretending', function (): void {
    Schema::dropIfExists(Table::MIGRATIONS);
    Schema::create(Table::MIGRATIONS, function (Blueprint $table): void {
        $table->id();
        $table->string('track');
        $table->string('name');
        $table->dateTime('applyTime');
    });
    DB::table(Table::MIGRATIONS)->insert(['track' => 'craft', 'name' => 'm250101_000000_test', 'applyTime' => now()]);

    expect(fn () => artisan('craft:migrate:all', [
        '--force' => true,
        '--pretend' => true,
        '--no-interaction' => true,
    ])->run())->toThrow(RuntimeException::class, 'Migrations can’t be previewed');

    expect(Schema::hasColumn(Table::MIGRATIONS, 'migration'))->toBeFalse()
        ->and(DB::table(Table::MIGRATIONS)->value('name'))->toBe('m250101_000000_test');
});

it('fails without running migrations when production confirmation is declined', function (): void {
    app()->detectEnvironment(fn () => 'production');
    // Commands only route prompts to the test's expectations when the environment is `testing`.
    Prompt::fallbackWhen(true);
    DB::table(Table::MIGRATIONS)->delete();

    artisan('craft:migrate:all', ['--no-backup' => true])
        ->expectsConfirmation('Are you sure you want to run this command?', 'no')
        ->assertFailed();

    expect(DB::table(Table::MIGRATIONS)->count())->toBe(0);
});

it('fails and brings the site back up when the database backup fails', function (): void {
    Cms::config()->backups->onUpdate = true;
    Cms::config()->backups->command = 'exit 1';

    $lastMigration = DB::table(Table::MIGRATIONS)->where('track', 'craft')->orderByDesc('id')->value('migration');
    DB::table(Table::MIGRATIONS)->where('migration', $lastMigration)->delete();

    $exitCode = Artisan::call('craft:migrate:all', [
        '--force' => true,
        '--track' => 'craft',
        '--no-interaction' => true,
    ]);

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('Database backup failed')
        ->and(app()->isDownForMaintenance())->toBeFalse()
        ->and(DB::table(Table::MIGRATIONS)->where('migration', $lastMigration)->exists())->toBeFalse();
});

it('adds the migration track column before checking pending migrations', function (): void {
    Schema::dropIfExists(Table::MIGRATIONS);
    Schema::create(Table::MIGRATIONS, function (Blueprint $table): void {
        $table->id();
        $table->string('migration');
        $table->integer('batch');
    });

    artisan('craft:migrate:all', [
        '--force' => true,
        '--no-backup' => true,
        '--track' => 'craft',
    ])
        ->expectsConfirmation('Apply the above migrations?', 'yes')
        ->assertSuccessful();

    expect(Schema::hasColumn(Table::MIGRATIONS, 'track'))->toBeTrue();
});

it('creates the migration table with its track column when there is none', function (): void {
    Schema::dropIfExists(Table::MIGRATIONS);

    artisan('craft:migrate:all', [
        '--force' => true,
        '--no-backup' => true,
        '--track' => 'craft',
    ])
        ->expectsConfirmation('Apply the above migrations?', 'yes')
        ->assertSuccessful();

    expect(Schema::hasColumn(Table::MIGRATIONS, 'track'))->toBeTrue();
});

it('excludes content migrations with the deprecated noContent flag', function (): void {
    File::ensureDirectoryExists(database_path('migrations'));
    $migration = database_path('migrations/2026_01_01_000000_content_migration.php');
    File::put($migration, '<?php return new class extends Illuminate\Database\Migrations\Migration {};');

    try {
        artisan('craft:migrate:all', ['--track' => 'content'])
            ->expectsOutputToContain('Total 1 new content migration to be applied:')
            ->expectsConfirmation('Apply the above migration?', 'no')
            ->assertSuccessful();

        artisan('craft:migrate:all', ['--noContent' => true])
            ->doesntExpectOutputToContain('content migration')
            ->expectsOutputToContain('No new migrations found.')
            ->assertSuccessful();
    } finally {
        File::delete($migration);
    }
});

it('runs additional migrators', function (): void {
    $migrator = Mockery::mock(Migrator::class);
    $migrator->expects('getTrack')->andReturn('custom');
    $migrator->expects('getPendingMigrations')->andReturn(['2026_01_01_000000_custom']);
    $migrator->allows('setOutput')->andReturnSelf();
    $migrator->allows('getMigrationName')->andReturn('Custom migration');
    $migrator->expects('run')->once()->andReturn([]);

    MigrateCommand::registerMigrator(fn () => $migrator);

    artisan('craft:migrate:all', [
        '--force' => true,
        '--no-backup' => true,
        '--no-interaction' => true,
        '--track' => 'custom',
    ])->assertSuccessful();
});

it('skips additional migrators without a track', function (): void {
    $migrator = Mockery::mock(Migrator::class);
    $migrator->expects('getTrack')->andReturnNull();

    MigrateCommand::registerMigrator(fn () => $migrator);

    artisan('craft:migrate:all', [
        '--force' => true,
        '--no-backup' => true,
        '--track' => 'custom',
    ])
        ->expectsOutputToContain('A migrator was registered without a track.')
        ->assertSuccessful();
});

it('allows project config changes without overwriting pending YAML changes', function (): void {
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->regenerateExternalConfig();
    $projectConfig->readOnly = true;
    $projectConfig->writeYamlAutomatically = true;

    $file = Path::config($projectConfig->folderName).'/'.ProjectConfig::CONFIG_FILENAME;
    $yaml = Yaml::parseFile($file);
    $yaml['system']['name'] = 'Pending Name';
    file_put_contents($file, Yaml::dump($yaml, 20));

    artisan('craft:migrate:all', [
        '--force' => true,
        '--no-backup' => true,
        '--track' => 'custom',
    ])->assertSuccessful();

    expect($projectConfig->readOnly)->toBeFalse()
        ->and($projectConfig->writeYamlAutomatically)->toBeFalse()
        ->and(Yaml::parseFile($file)['system']['name'])->toBe('Pending Name');
});

it('records Craft’s migrations hash when its migration files changed without anything to migrate', function (): void {
    $staleHash = sha1('removed migrations');
    Info::fetch()->update(['migrationsHash' => $staleHash]);
    ProjectConfigFacade::set(ProjectConfig::PATH_MIGRATIONS_HASH, $staleHash);
    app()->forgetInstance(Updates::class);

    artisan('craft:migrate:all', [
        '--force' => true,
        '--no-backup' => true,
        '--noContent' => true,
    ])->expectsOutputToContain('No new migrations found.')->assertSuccessful();

    $hash = app(Migrator::class)->track('craft')->getMigrationsHash();

    expect(Info::fetch()->migrationsHash)->toBe($hash)
        ->and(ProjectConfigFacade::get(ProjectConfig::PATH_MIGRATIONS_HASH))->toBe($hash);
});

it('won’t migrate a database that ran newer migrations than the codebase has', function (bool $unrunMigration): void {
    // Like after downgrading Craft, when the older codebase can also have a migration from a parallel branch
    $migrator = app(Migrator::class)->track('craft');
    $migration = $migrator->getNewestMigration();
    if ($unrunMigration) {
        DB::table(Table::MIGRATIONS)->where('track', 'craft')->where('migration', $migration)->delete();
    }
    $staleHash = sha1('newer migrations');
    Info::fetch()->update([
        'migrationsHash' => $staleHash,
        'newestMigration' => '2099_01_01_000000_from_the_future',
    ]);
    app()->forgetInstance(Updates::class);

    artisan('craft:migrate:all', [
        '--force' => true,
        '--no-backup' => true,
        '--noContent' => true,
    ])->expectsOutputToContain('does not support backtracking')->assertFailed();

    expect(Info::fetch()->migrationsHash)->toBe($staleHash)
        ->and(Info::fetch()->newestMigration)->toBe('2099_01_01_000000_from_the_future')
        ->and(array_map($migrator->getMigrationName(...), $migrator->getPendingMigrations()))
        ->toBe($unrunMigration ? [$migration] : []);
})->with([
    'nothing to migrate' => [false],
    'an unrun migration' => [true],
]);

it('writes out the project config YAML before migrating if it does not exist', function (): void {
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->readOnly = true;
    $projectConfig->writeYamlAutomatically = true;

    expect($projectConfig->getDoesExternalConfigExist())->toBeFalse();

    artisan('craft:migrate:all', [
        '--force' => true,
        '--no-backup' => true,
        '--track' => 'custom',
    ])->assertSuccessful();

    expect($projectConfig->getDoesExternalConfigExist())->toBeTrue()
        ->and($projectConfig->readOnly)->toBeTrue()
        ->and($projectConfig->writeYamlAutomatically)->toBeTrue();
});
