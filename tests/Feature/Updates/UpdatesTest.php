<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\AboutCraft;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Http\Listeners\PrepareCraftForNextOperation;
use CraftCms\Cms\License\License;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Shared\Models\Info;
use CraftCms\Cms\Support\Api;
use CraftCms\Cms\Support\Composer;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Update\Data\Update;
use CraftCms\Cms\Update\Data\UpdateRelease;
use CraftCms\Cms\Update\Data\Updates as UpdatesData;
use CraftCms\Cms\Update\Events\CriticalUpdateReleased;
use CraftCms\Cms\Update\Updates;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function (): void {
    $this->updates = app(Updates::class);

    Http::fake([
        Api::craftApiEndpoint().'/updates*' => [
            'cms' => [],
            'plugins' => [],
        ],
    ]);
});

it('is a singleton', function (): void {
    expect($this->updates)->toBe(app(Updates::class));
});

it('explains why package commands cannot run without Composer', function (string $command, array $arguments): void {
    $this->partialMock(Composer::class)->shouldReceive('getIsAvailable')->andReturnFalse();

    $this->artisan($command, $arguments)
        ->expectsOutput('Composer 2.2.0 or later must be installed and available in the PATH environment variable.')
        ->assertExitCode(1);
})->with([
    'update' => ['craft:update', ['handle' => ['craft'], '--force' => true]],
    'install' => ['craft:update:composer-install', []],
]);

it('does not request a license key for Craft Cloud projects', function (): void {
    $this->mock(License::class, function ($mock): void {
        $mock->shouldReceive('key')->andReturnNull();
        $mock->shouldReceive('environmentKey')->andReturnNull();
    });
    $this->mock(Api::class, function ($mock): void {
        $mock->shouldNotReceive('getLicenseInfo');
        $mock->shouldReceive('getUpdates')->andReturn(['cms' => ['status' => 'eligible'], 'plugins' => []]);
    });
    putenv('CRAFT_CLOUD_PROJECT_ID=test-project');

    try {
        $this->artisan('craft:update:info')
            ->doesntExpectOutput('No license key found.')
            ->assertExitCode(0);
    } finally {
        putenv('CRAFT_CLOUD_PROJECT_ID');
    }
});

it('can check if update info is cached', function (): void {
    expect($this->updates->isUpdateInfoCached())->toBeFalse();

    Cache::put(Updates::class, new UpdatesData);

    expect($this->updates->isUpdateInfoCached())->toBeTrue();

    Cache::forget(Updates::class);

    expect($this->updates->isUpdateInfoCached())->toBeFalse();

    $this->updates->cacheUpdates(new UpdatesData);

    expect($this->updates->isUpdateInfoCached())->toBeTrue();
});

it('can determine the total amount of available updates', function (): void {
    expect($this->updates->totalAvailableUpdates())->toBe(0);

    $this->updates->cacheUpdates(new UpdatesData(
        cms: new Update(releases: [new UpdateRelease('1.0.0')]),
    ));

    expect($this->updates->totalAvailableUpdates())->toBe(1);
});

it('can determine if a critical update is available', function (): void {
    expect($this->updates->isCriticalUpdateAvailable())->toBeFalse();

    $this->updates->cacheUpdates(new UpdatesData(
        cms: new Update(releases: [new UpdateRelease('1.0.0', critical: false)]),
    ));

    expect($this->updates->isCriticalUpdateAvailable())->toBeFalse();

    $this->updates->cacheUpdates(new UpdatesData(
        cms: new Update(releases: [new UpdateRelease('1.0.0', critical: true)]),
    ));

    expect($this->updates->isCriticalUpdateAvailable())->toBeTrue();
});

it('can get updates', function (): void {
    $this->updates->cacheUpdates($updatesData = new UpdatesData(
        cms: new Update(releases: [new UpdateRelease('1.0.0')]),
    ));

    expect($this->updates->getUpdates())->toBe($updatesData);
    expect($this->updates->totalAvailableUpdates())->toBe(1);

    expect($this->updates->getUpdates(true))->not()->toBe($updatesData);
    expect($this->updates->totalAvailableUpdates())->toBe(0);
});

it('records when it fetched updates, and passes it to the About Craft CMS widget', function (): void {
    actingAs(User::find()->one());
    $this->freezeSecond();
    $this->mock(Api::class)->shouldReceive('getUpdates')->andReturn(['cms' => ['status' => 'eligible'], 'plugins' => []]);
    app()->forgetInstance(Updates::class);
    $updates = app(Updates::class);

    expect(app(AboutCraft::class)->toArray()['updates']['dateFetched'])->toBeNull();

    expect($updates->getUpdates(true)->dateFetched?->getTimestamp())->toBe(now()->getTimestamp())
        ->and(app(AboutCraft::class)->toArray()['updates']['dateFetched'])->toBe(now()->format(DATE_ATOM));
});

it('leaves out when it fetched updates that it couldn’t fetch', function (): void {
    $this->mock(Api::class)->shouldReceive('getUpdates')->andThrow(new RuntimeException('Offline'));
    app()->forgetInstance(Updates::class);

    expect(app(Updates::class)->getUpdates(true)->dateFetched)->toBeNull();
});

it('reports a Craft update when a migration file hasn’t run', function (): void {
    expect($this->updates->isCraftUpdatePending())->toBeFalse();

    unrunNewestCraftMigration();

    expect($this->updates->isCraftUpdatePending())->toBeTrue();
    expect($this->updates->isUpdatePending())->toBeTrue();
});

it('stops reporting a Craft update that another process ran when a long-lived process prepares its next operation', function (): void {
    unrunNewestCraftMigration();
    expect($this->updates->isCraftUpdatePending())->toBeTrue();
    Info::fetch()->update(['migrationsHash' => app(Migrator::class)->track('craft')->getMigrationsHash()]);

    app(PrepareCraftForNextOperation::class)->prepare(app());

    expect($this->updates->isCraftUpdatePending())->toBeFalse();
});

it('checks the migration files once per request and sees a different deployment on the next one', function (): void {
    new ReflectionProperty(app(), 'isRunningInConsole')->setValue(app(), false);
    expect($this->updates->hasCraftVersionChanged())->toBeFalse();

    Aliases::set('@migrations', database_path('migrations'));
    expect($this->updates->isCraftDatabaseCompatible())->toBeTrue();

    app(PrepareCraftForNextOperation::class)->prepare(app());

    expect($this->updates->isCraftDatabaseCompatible())->toBeFalse()
        ->and($this->updates->hasCraftVersionChanged())->toBeTrue();
});

it('reports no Craft update when the migration files changed but have all run', function (): void {
    Info::fetch()->update(['migrationsHash' => sha1('other migrations')]);
    app()->forgetInstance(Updates::class);

    expect(app(Updates::class)->isCraftUpdatePending())->toBeFalse();
});

it('records changed Craft migration files on a request without writing over pending YAML changes', function (): void {
    $staleHash = sha1('removed migrations');
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->set(ProjectConfig::PATH_MIGRATIONS_HASH, $staleHash);
    $projectConfig->saveModifiedConfigData();
    $projectConfig->regenerateExternalConfig();
    $file = Path::config($projectConfig->folderName).'/'.ProjectConfig::CONFIG_FILENAME;
    $yaml = Yaml::parseFile($file);
    $yaml['system']['name'] = 'Pending Name';
    file_put_contents($file, Yaml::dump($yaml, 20));
    Info::fetch()->update(['migrationsHash' => $staleHash]);
    app()->forgetInstance(Updates::class);

    get('/');

    expect(Info::fetch()->migrationsHash)->toBe(app(Migrator::class)->track('craft')->getMigrationsHash())
        ->and(Yaml::parseFile($file)['system']['name'])->toBe('Pending Name');
});

it('reports a Craft update for a database that never stored a migrations hash', function (): void {
    Info::fetch()->update(['migrationsHash' => null]);
    app()->forgetInstance(Updates::class);

    expect(app(Updates::class)->isCraftUpdatePending())->toBeTrue();
});

it('reports a database that ran newer Craft migrations than the codebase has as incompatible', function (string $newestMigration, bool $compatible): void {
    expect($this->updates->isCraftDatabaseCompatible())->toBeTrue();

    Info::fetch()->update([
        'migrationsHash' => sha1('other migrations'),
        'newestMigration' => $newestMigration,
    ]);

    expect($this->updates->isCraftDatabaseCompatible())->toBe($compatible);
})->with([
    'newer migration' => ['2099_01_01_000000_from_the_future', false],
    'older migration' => ['2023_06_17_070415_entrify_matrix_blocks', true],
]);

it('won’t run migrations for a database that ran newer migrations than the codebase has', function (): void {
    unrunNewestCraftMigration();
    Info::fetch()->update(['newestMigration' => '2099_01_01_000000_from_the_future']);
    $staleHash = Info::fetch()->migrationsHash;

    expect(fn () => $this->updates->runMigrations(['craft']))->toThrow(RuntimeException::class, 'does not support backtracking')
        ->and(Info::fetch()->migrationsHash)->toBe($staleHash)
        ->and(Info::fetch()->newestMigration)->toBe('2099_01_01_000000_from_the_future')
        ->and($this->updates->isCraftUpdatePending())->toBeTrue();
});

it('reports a new Craft version to the Craft API once, after the response', function (): void {
    Info::fetch()->update(['version' => '5.0.0']);

    get('/');
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => str_starts_with($request->url(), Api::craftApiEndpoint().'/updates?'));
    expect(Info::fetch()->version)->toBe(Cms::VERSION);

    get('/');
    Http::assertSentCount(1);
});

it('can return if migrations are pending', function (): void {
    expect($this->updates->areMigrationsPending())->toBeFalse();

    unrunNewestCraftMigration();

    expect($this->updates->areMigrationsPending())->toBeTrue();

    $this->updates->updateCraftVersionInfo();

    expect($this->updates->areMigrationsPending())->toBeFalse();
});

it('formats CLI updates with the original package and selected version', function (?string $pinned, bool $critical, bool $expired = false, bool $info = false): void {
    $target = $pinned ?? '2.0.0';
    $this->mock(License::class)->shouldReceive('key')->andReturn('test-license');
    $this->mock(Api::class)->shouldReceive('getUpdates')->once()->andReturn([
        'cms' => ['status' => 'eligible'],
        'plugins' => ['example' => [
            'status' => $expired ? 'expired' : 'eligible', 'packageName' => 'new/package',
            'releases' => [['version' => '2.0.0', 'critical' => true]],
        ]],
    ]);
    $this->partialMock(Plugins::class)->shouldReceive('getPluginInfo')->with('example')->andReturn([
        'isInstalled' => true, 'version' => '1.0.0', 'packageName' => 'old/package',
    ]);
    $this->partialMock(Composer::class)->shouldReceive('install')->times($info ? 0 : 1)
        ->with(['new/package' => "^$target", 'old/package' => false], Mockery::type('callable'));
    $this->mock(Updates::class)->shouldReceive('getUpdates')->with(true)->andReturn(new UpdatesData);
    Process::fake();
    $seen = [];
    Event::listen(CriticalUpdateReleased::class, function ($event) use (&$seen, $critical): void {
        $seen[] = $event->update->packageName;
        $event->isValid = $critical;
    });

    $this->withoutMockingConsoleOutput();
    expect(Artisan::call($info ? 'craft:update:info' : 'craft:update', $info ? [] : [
        'handle' => ['example'.($pinned ? ":$pinned" : '')], '--no-migrate' => true, '--with-expired' => $expired,
    ]))->toBe(0);
    $output = Artisan::output();
    expect($output)->toContain($target)
        ->and(str_contains($output, 'CRITICAL'))->toBe($critical);

    expect($seen)->toBe(['new/package']);

    if ($info) {
        Process::assertNothingRan();
    } else {
        Process::assertRan(fn ($process) => in_array('craft:update:info', (array) $process->command, true));
    }
})->with([[null, true], ['1.5.0', true], [null, false], [null, true, true], [null, true, false, true]]);

/**
 * Removes the newest Craft migration’s row and forgets the stored migrations hash, as if the migration file had just
 * been added.
 */
function unrunNewestCraftMigration(): void
{
    DB::table(Table::MIGRATIONS)
        ->where('track', 'craft')
        ->where('migration', app(Migrator::class)->track('craft')->getNewestMigration())
        ->delete();
    Info::fetch()->update(['migrationsHash' => sha1('other migrations')]);
    app()->forgetInstance(Updates::class);
    test()->updates = app(Updates::class);
}
