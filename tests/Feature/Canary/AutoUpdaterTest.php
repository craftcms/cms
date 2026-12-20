<?php

declare(strict_types=1);

use CraftCms\Cms\Canary\AutoUpdater;
use CraftCms\Cms\Canary\Http\AutoUpdateController;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Console\SchedulerHeartbeat;
use CraftCms\Cms\Database\Backups;
use CraftCms\Cms\Support\Composer;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Update\Maintenance;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

const INSTALLED_REF = '1111111111111111111111111111111111111111';
const NEW_REF = '2222222222222222222222222222222222222222';
const NEWER_REF = '3333333333333333333333333333333333333333';

/**
 * Fakes Packagist's minified branch metadata, where each entry lists only the keys that differ from the one before,
 * and the Canary version GitHub reads from each build's `Cms.php`.
 *
 * @param  array<string, string>  $branches  Branch versions and their commits, in Packagist's order
 */
function fakeCanaryPackagist(array $branches, int $githubStatus = 200): void
{
    $entries = [];
    $previousRef = null;

    foreach ($branches as $version => $ref) {
        $entry = ['version' => $version];

        if ($ref !== $previousRef) {
            $entry['source'] = ['type' => 'git', 'url' => 'https://github.com/craftcms/cms.git', 'reference' => $ref];
        }

        $entries[] = $entry;
        $previousRef = $ref;
    }

    // A fresh client, as an earlier fake's stubs would otherwise answer first
    Http::swap(new Factory(app(Dispatcher::class)));
    Http::fake([
        AutoUpdater::PACKAGIST_URL => Http::response(['minified' => 'composer/2.0', 'packages' => ['craftcms/cms' => $entries]]),
        'raw.githubusercontent.com/*' => fn ($request) => $githubStatus === 200
            ? Http::response("<?php\n    public const string CANARY_VERSION = '6.0.0-beta.4-20261220.".(str_contains($request->url(), NEWER_REF) ? '2' : '1')."';\n")
            : Http::response('', $githubStatus),
    ]);
}

/**
 * An auto-updater that Composer says installed `craftcms/cms` from `$branch` at `$ref`, as the test suite runs from a
 * checkout.
 */
function canaryAutoUpdater(string $branch = 'dev-6.x-canary', string $ref = INSTALLED_REF): AutoUpdater
{
    $autoUpdater = Mockery::mock(AutoUpdater::class, [
        app(GeneralConfig::class),
        app(Composer::class),
        app(Backups::class),
        app(Maintenance::class),
        app(SchedulerHeartbeat::class),
    ])->makePartial()->shouldAllowMockingProtectedMethods();
    // It would write the project's composer.json, so tests only see that it's called
    $autoUpdater->shouldReceive('revertComposerChanges')->byDefault();
    $autoUpdater->shouldReceive('installedBuild')->andReturnUsing(
        fn () => preg_match('/^dev-\d+\.x-canary$/', $branch) ? ['branch' => $branch, 'reference' => $ref] : null,
    );
    app()->instance(AutoUpdater::class, $autoUpdater);

    return $autoUpdater;
}

beforeEach(function () {
    Cache::flush();
    Process::fake();
    $this->backups = $this->mock(Backups::class);
    $this->composer = $this->partialMock(Composer::class);
    $this->composer->shouldReceive('getIsAvailable')->andReturnTrue()->byDefault();
    $this->composer->shouldReceive('getConfig')->andReturn(['require' => ['craftcms/cms' => 'dev-6.x-canary']])->byDefault();
});

it('offers the installed branch’s newest commit, named by its Canary version', function () {
    // The source branch shares no commit with the build branch, and 6.x's entry carries the source the build's
    // entry would inherit if the minified list weren't expanded in order
    fakeCanaryPackagist(['6.x-dev' => INSTALLED_REF, 'dev-6.x-canary-src' => NEWER_REF, 'dev-6.x-canary' => NEW_REF]);

    expect(canaryAutoUpdater()->availableUpdate())->toBe('6.0.0-beta.4-20261220.1');
});

it('reads a build’s commit from the entry before it, when Packagist’s minified list leaves it out', function () {
    fakeCanaryPackagist(['dev-6.x-canary-src' => NEW_REF, 'dev-6.x-canary' => NEW_REF]);

    expect(canaryAutoUpdater()->availableUpdate())->toBe('6.0.0-beta.4-20261220.1');
});

it('names a build by its short commit hash when GitHub doesn’t say its Canary version', function () {
    fakeCanaryPackagist(['dev-6.x-canary' => NEW_REF], githubStatus: 404);

    expect(canaryAutoUpdater()->availableUpdate())->toBe('2222222');
});

it('offers nothing when the installed commit is the newest, or the branch isn’t on Packagist', function (array $branches) {
    fakeCanaryPackagist($branches);

    expect(canaryAutoUpdater()->availableUpdate())->toBeNull();
})->with([
    'up to date' => [['6.x-dev' => NEW_REF, 'dev-6.x-canary' => INSTALLED_REF]],
    'no such branch' => [['6.x-dev' => NEW_REF, 'dev-7.x-canary' => NEWER_REF]],
]);

it('records when Packagist last answered, and whether the last check failed', function () {
    $autoUpdater = canaryAutoUpdater();
    Http::fake([
        AutoUpdater::PACKAGIST_URL => Http::sequence()
            ->pushStatus(500)
            ->push(['packages' => ['craftcms/cms' => [['version' => 'dev-6.x-canary', 'source' => ['reference' => INSTALLED_REF]]]]]),
    ]);

    expect($autoUpdater->availableUpdate())->toBeNull()
        ->and($autoUpdater->status())
        ->checkedAt->toBeNull()
        ->checkFailed->toBeTrue();

    $before = microtime(true);

    expect($autoUpdater->availableUpdate(refresh: true))->toBeNull()
        ->and($autoUpdater->status())
        ->checkedAt->toBeGreaterThanOrEqual($before)
        ->checkFailed->toBeFalse();
});

it('updates the Canary packages the project requires, and runs migrations in a fresh process', function () {
    fakeCanaryPackagist(['dev-6.x-canary' => NEW_REF]);
    $this->composer->shouldReceive('getConfig')->andReturn(['require' => [
        'craftcms/cms' => 'dev-6.x-canary',
        'craftcms/yii2-adapter' => 'dev-6.x-canary as 6.0.999.x-dev',
        'vendor/plugin' => '^1.0',
    ]]);
    $this->backups->shouldReceive('backup')->once()->andReturn(storage_path('backups/canary.sql'));
    $this->composer->shouldReceive('install')->once()->with([
        'craftcms/cms' => 'dev-6.x-canary',
        'craftcms/yii2-adapter' => 'dev-6.x-canary as 6.0.999.x-dev',
    ], Mockery::type('callable'));
    $autoUpdater = canaryAutoUpdater();

    expect($autoUpdater->update())->toBe('6.0.0-beta.4-20261220.1');
    Process::assertRan(fn ($process): bool => in_array('craft:migrate:all', $process->command, true));

    expect($autoUpdater->status())
        ->updating->toBeNull()
        ->lastUpdate->toMatchArray(['to' => '6.0.0-beta.4-20261220.1'])
        ->failed->toBeNull();
});

it('restores the database when a build’s migrations fail', function () {
    fakeCanaryPackagist(['dev-6.x-canary' => NEW_REF]);
    $yaml = Path::projectConfig('canary-test.yaml');
    File::put($yaml, "pending: true\n");
    // A migration that creates a table, and saves project config YAML, before a later one fails
    Process::fake(['*' => function () use ($yaml) {
        Schema::create('canary_failed_update', fn (Blueprint $table) => $table->id());
        File::put($yaml, "pending: false\n");

        return Process::result(errorOutput: 'Migration failed.', exitCode: 1);
    }]);
    $backup = storage_path('backups/canary.sql');
    $this->backups->shouldReceive('backup')->once()->andReturn($backup);
    app(GeneralConfig::class)->backups->commandFormat = 'custom';
    // A database cache loses its rows to the restore, as backups leave out the cache table's data
    $this->backups->shouldReceive('restore')->once()
        ->withArgs(fn (string $file, $connection = null, ?string $format = null) => $file === $backup && $format === 'custom')
        ->andReturnUsing(fn () => Cache::flush());
    $this->composer->shouldReceive('install')->once();
    $autoUpdater = canaryAutoUpdater();
    $autoUpdater->shouldReceive('revertComposerChanges')->once();

    try {
        expect(fn () => $autoUpdater->update())->toThrow(Throwable::class);
        expect(Schema::hasTable('canary_failed_update'))->toBeFalse()
            ->and(File::get($yaml))->toBe("pending: true\n");
    } finally {
        app(GeneralConfig::class)->backups->commandFormat = null;
        Schema::dropIfExists('canary_failed_update');
        File::delete($yaml);
    }

    expect(app(Maintenance::class)->isEnabled())->toBeFalse()
        ->and($autoUpdater->availableUpdate())->toBeNull()
        ->and($autoUpdater->canAutoUpdate())->toBeFalse()
        ->and($autoUpdater->status()['failed'])->toMatchArray(['version' => '6.0.0-beta.4-20261220.1', 'reference' => NEW_REF]);
});

it('stays in maintenance mode, and keeps the Composer files, when it can’t restore the database', function () {
    fakeCanaryPackagist(['dev-6.x-canary' => NEW_REF]);
    Process::fake(['*' => Process::result(errorOutput: 'Migration failed.', exitCode: 1)]);
    $this->backups->shouldReceive('backup')->once()->andReturn(storage_path('backups/canary.sql'));
    $this->backups->shouldReceive('restore')->once()->andThrow(new RuntimeException('pg_restore failed.'));
    $this->composer->shouldReceive('install')->once();
    $autoUpdater = canaryAutoUpdater();
    $autoUpdater->shouldNotReceive('revertComposerChanges');

    try {
        expect(fn () => $autoUpdater->update())->toThrow(RuntimeException::class, 'pg_restore failed.');
        expect(app(Maintenance::class)->isEnabled())->toBeTrue()
            ->and($autoUpdater->status())->updating->toBeNull();

        // A later update's cleanup leaves it down
        app(Maintenance::class)->finishUpdate();

        // The failed build is still installed, so its failure shows until the site is back up
        expect(app(Maintenance::class)->isEnabled())->toBeTrue()
            ->and(canaryAutoUpdater(ref: NEW_REF)->status()['failed'])->toMatchArray(['reference' => NEW_REF]);

        app(Maintenance::class)->set(false, null);

        expect(canaryAutoUpdater(ref: NEW_REF)->status()['failed'])->toBeNull();
    } finally {
        app(Maintenance::class)->set(false, null);
    }
});

it('reports the build Composer installed, when a newer one was published after the check', function () {
    fakeCanaryPackagist(['dev-6.x-canary' => NEW_REF]);
    $project = sys_get_temp_dir().'/'.uniqid('canary-project-');
    File::ensureDirectoryExists("$project/vendor/composer");
    File::put("$project/vendor/composer/installed.json", Json::encode(['packages' => [
        ['name' => 'craftcms/cms', 'source' => ['reference' => NEWER_REF]],
    ]]));
    $this->composer->shouldReceive('getJsonPath')->andReturn("$project/composer.json");
    $this->backups->shouldReceive('backup')->andReturn(storage_path('backups/canary.sql'));
    $this->composer->shouldReceive('install')->once();
    $autoUpdater = canaryAutoUpdater();

    try {
        expect($autoUpdater->update())->toBe('6.0.0-beta.4-20261220.2')
            ->and($autoUpdater->status()['lastUpdate'])->toMatchArray(['to' => '6.0.0-beta.4-20261220.2', 'reference' => NEWER_REF]);
    } finally {
        File::deleteDirectory($project);
    }
});

it('stops before Composer runs when it can’t copy the project config files', function () {
    fakeCanaryPackagist(['dev-6.x-canary' => NEW_REF]);
    $this->backups->shouldReceive('backup')->andReturn(storage_path('backups/canary.sql'));
    $this->composer->shouldNotReceive('install');
    File::partialMock()->shouldReceive('copyDirectory')->andReturnFalse();

    expect(fn () => canaryAutoUpdater()->update())->toThrow(RuntimeException::class, 'Couldn’t copy the project config files')
        ->and(app(Maintenance::class)->isEnabled())->toBeFalse();
});

it('turns on maintenance mode before backing up the database', function () {
    fakeCanaryPackagist(['dev-6.x-canary' => NEW_REF]);
    $this->backups->shouldReceive('backup')->once()->andReturnUsing(function () {
        expect(app(Maintenance::class)->isEnabled())->toBeTrue();

        return storage_path('backups/canary.sql');
    });
    $this->composer->shouldReceive('install')->once();

    expect(canaryAutoUpdater()->update())->toBe('6.0.0-beta.4-20261220.1')
        ->and(app(Maintenance::class)->isEnabled())->toBeFalse();
});

it('tells pages about the newest build the last check found', function () {
    fakeCanaryPackagist(['dev-6.x-canary' => NEW_REF]);
    $autoUpdater = canaryAutoUpdater();

    expect($autoUpdater->status())->available->toBeNull()->reference->toBe(INSTALLED_REF);

    $autoUpdater->availableUpdate();

    expect($autoUpdater->status())->available->toBe('6.0.0-beta.4-20261220.1');
});

it('leaves the database alone and skips a build that Composer can’t install, until a newer one', function () {
    fakeCanaryPackagist(['dev-6.x-canary' => NEW_REF]);
    // Restoring it would end every session, as backups leave out the sessions table
    $this->backups->shouldReceive('backup')->once()->andReturn(storage_path('backups/canary.sql'));
    $this->backups->shouldNotReceive('restore');
    $this->composer->shouldReceive('install')->once()->andThrow(new RuntimeException('Your requirements could not be resolved.'));
    $autoUpdater = canaryAutoUpdater();

    expect(fn () => $autoUpdater->update())->toThrow(RuntimeException::class);

    expect($autoUpdater->availableUpdate())->toBeNull();
    Process::assertNothingRan();
    expect($autoUpdater->status())
        ->updating->toBeNull()
        ->failed->toMatchArray(['version' => '6.0.0-beta.4-20261220.1', 'error' => 'Your requirements could not be resolved.']);

    fakeCanaryPackagist(['dev-6.x-canary' => NEWER_REF]);

    expect($autoUpdater->availableUpdate(refresh: true))->toBe('6.0.0-beta.4-20261220.2');
});

it('installs a build on its own only an hour after the last install started, unless someone asks', function () {
    fakeCanaryPackagist(['dev-6.x-canary' => NEW_REF]);
    $this->backups->shouldReceive('backup')->andReturn(storage_path('backups/canary.sql'));
    $this->composer->shouldReceive('install')->twice();
    $autoUpdater = canaryAutoUpdater();

    expect($autoUpdater->canAutoUpdate())->toBeTrue()
        ->and($autoUpdater->update(automatic: true))->toBe('6.0.0-beta.4-20261220.1')
        ->and($autoUpdater->canAutoUpdate())->toBeFalse();

    // A newer build a minute later waits, but can still be installed by hand
    $this->travel(1)->minutes();
    fakeCanaryPackagist(['dev-6.x-canary' => NEWER_REF]);
    Cache::forget('craft.canary.latest');

    expect($autoUpdater->update(automatic: true))->toBeNull()
        ->and($autoUpdater->availableUpdate())->toBe('6.0.0-beta.4-20261220.2')
        ->and($autoUpdater->update())->toBe('6.0.0-beta.4-20261220.2');

    $this->travel(61)->minutes();

    expect($autoUpdater->canAutoUpdate())->toBeTrue();
});

it('asks Packagist only for changes since its last answer', function () {
    $lastModified = 'Sat, 19 Dec 2026 23:10:02 GMT';
    Http::swap(new Factory(app(Dispatcher::class)));
    Http::fake([
        AutoUpdater::PACKAGIST_URL => Http::sequence()
            ->push(['packages' => ['craftcms/cms' => [['version' => 'dev-6.x-canary', 'source' => ['reference' => NEW_REF]]]]], 200, ['Last-Modified' => $lastModified])
            ->push('', 304),
        'raw.githubusercontent.com/*' => Http::response("<?php\n    public const string CANARY_VERSION = '6.0.0-beta.4-20261220.1';\n"),
    ]);
    $autoUpdater = canaryAutoUpdater();

    expect($autoUpdater->availableUpdate())->toBe('6.0.0-beta.4-20261220.1')
        ->and($autoUpdater->availableUpdate(refresh: true))->toBe('6.0.0-beta.4-20261220.1');

    $packagist = Http::recorded(fn ($request) => $request->url() === AutoUpdater::PACKAGIST_URL)->values();
    expect($packagist)->toHaveCount(2)
        ->and($packagist[0][0]->hasHeader('If-Modified-Since'))->toBeFalse()
        ->and($packagist[1][0]->header('If-Modified-Since'))->toBe([$lastModified]);
    // GitHub's answer for a build doesn't change, so it's asked once
    Http::assertSentCount(3);
});

it('waits for Composer without skipping the build', function () {
    fakeCanaryPackagist(['dev-6.x-canary' => NEW_REF]);
    $this->composer->shouldReceive('getIsAvailable')->andReturnFalse();
    $this->composer->shouldNotReceive('install');
    $autoUpdater = canaryAutoUpdater();

    expect($autoUpdater->update())->toBeNull()
        ->and($autoUpdater->availableUpdate())->toBe('6.0.0-beta.4-20261220.1');
});

it('does nothing while another update holds the lock', function () {
    fakeCanaryPackagist(['dev-6.x-canary' => NEW_REF]);
    $this->composer->shouldNotReceive('install');
    $lock = Cache::lock('craft.canary.update', 60);
    $lock->get();

    try {
        expect(canaryAutoUpdater()->update())->toBeNull();
    } finally {
        $lock->release();
    }
});

it('turns off when CRAFT_CANARY_AUTO_UPDATES is false, or Craft wasn’t installed from a Canary branch', function (?string $env, string $branch, bool $enabled) {
    if ($env !== null) {
        putenv("CRAFT_CANARY_AUTO_UPDATES=$env");
    }

    try {
        $autoUpdater = canaryAutoUpdater($branch);

        expect($autoUpdater->isEnabled())->toBe($enabled)
            ->and($autoUpdater->pageData() !== null)->toBe($enabled);
    } finally {
        putenv('CRAFT_CANARY_AUTO_UPDATES');
    }
})->with([
    'unset' => [null, 'dev-6.x-canary', true],
    'false' => ['false', 'dev-6.x-canary', false],
    'true' => ['true', 'dev-6.x-canary', true],
    'the source branch' => [null, 'dev-6.x-canary-src', false],
    'a release' => [null, '6.0.0-beta.4', false],
]);

it('only checks from the control panel while the scheduler isn’t running', function () {
    $autoUpdater = canaryAutoUpdater();

    expect($autoUpdater->pageData())->poll->toBeTrue();

    app(SchedulerHeartbeat::class)->record();

    expect($autoUpdater->pageData())->poll->toBeFalse();
});

it('doesn’t let the control panel update when auto-updates are off', function () {
    putenv('CRAFT_CANARY_AUTO_UPDATES=false');
    fakeCanaryPackagist(['dev-6.x-canary' => NEW_REF]);
    $this->composer->shouldNotReceive('install');
    canaryAutoUpdater();
    actingAs(User::find()->admin()->one());

    try {
        postJson(action([AutoUpdateController::class, 'check']))->assertJsonPath('version', null);
        postJson(action([AutoUpdateController::class, 'update']))->assertForbidden();
    } finally {
        putenv('CRAFT_CANARY_AUTO_UPDATES');
    }
});
