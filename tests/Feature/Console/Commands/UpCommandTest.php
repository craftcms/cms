<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Console\Commands\ClearCachesCommand;
use CraftCms\Cms\Console\Commands\UpCommand;
use CraftCms\Cms\Database\Backups;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\License\LicenseInfoRefresh;
use CraftCms\Cms\Support\Api;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Utility\Utilities\ClearCaches;
use Illuminate\Console\Command;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\artisan;
use function Pest\Laravel\mock;

beforeEach(function (): void {
    // Default cache options aren't registered while tests are running, but craft:up clears this one.
    ClearCaches::add('compiled-templates', [
        'label' => 'Compiled templates',
        'action' => fn () => null,
    ]);
    Artisan::registerCommand(new ClearCachesCommand(
        signature: 'craft:clear-caches:compiled-templates',
        description: 'Compiled templates',
    ));
});

afterEach(function (): void {
    ClearCaches::flushState();
    UpCommand::flushState();
});

it('runs registered tasks in the order they were added, with their output below their task lines', function (): void {
    Artisan::registerCommand(new class extends Command
    {
        protected $signature = 'test:up-task';

        public function handle(): void
        {
            $this->components->info('Command message');
        }
    });

    UpCommand::add('Running a closure', function (Factory $components): void {
        $components->warn('Closure warning');
    });
    UpCommand::add('Running a command', 'test:up-task');

    expect(Artisan::call('craft:up', ['--noBackup' => true]))->toBe(0)
        ->and(Artisan::output())->toMatch('/Running a closure[^\n]*DONE\R.*Closure warning.*Running a command[^\n]*DONE\R.*Command message/s');
});

it('fails when a registered task fails, but still runs the tasks after it', function (Closure|string $failingTask): void {
    $ran = false;

    Artisan::registerCommand(new ClosureCommand('test:up-failing-task', fn () => 1));

    UpCommand::add('Failing', $failingTask);
    UpCommand::add('Succeeding', function () use (&$ran): void {
        $ran = true;
    });

    artisan('craft:up', ['--noBackup' => true])->assertFailed();

    expect($ran)->toBeTrue();
})->with([
    'closure returning false' => [fn () => fn () => false],
    'closure throwing' => [fn () => fn () => throw new RuntimeException('Nope')],
    'command exiting non-zero' => ['test:up-failing-task'],
]);

it('skips the database backup before content migrations with --noBackup', function (): void {
    mock(Backups::class)->shouldNotReceive('backup');

    $databasePath = app()->databasePath();
    $temporaryPath = storage_path('runtime/up-migrations-'.uniqid());
    app()->useDatabasePath($temporaryPath);
    File::ensureDirectoryExists(database_path('migrations'));
    File::put(database_path('migrations/2026_01_01_000000_up_content_migration.php'), '<?php return new class extends Illuminate\Database\Migrations\Migration {};');

    try {
        artisan('craft:up', ['--noBackup' => true, '--no-interaction' => true])->assertSuccessful();
    } finally {
        app()->useDatabasePath($databasePath);
        File::deleteDirectory($temporaryPath);
    }

    expect(DB::table(Table::MIGRATIONS)->where('migration', '2026_01_01_000000_up_content_migration')->whereNull('track')->exists())->toBeTrue();
});

it('clears compiled Blade views', function (): void {
    // Composer installs package files with their commit's mtime, so an updated
    // Blade view can be older than its stale compiled copy, which Laravel would
    // otherwise keep serving.
    $compiledPath = config('view.compiled');
    File::ensureDirectoryExists($compiledPath);
    $staleView = $compiledPath.'/stale-compiled-view.php';
    File::put($staleView, '<?php echo $headHtml->toHtml(); ?>');

    artisan('craft:up', ['--noBackup' => true])
        ->expectsOutputToContain('Compiled views')
        ->assertSuccessful();

    expect(File::exists($staleView))->toBeFalse();
});

it('succeeds when no compiled views directory is configured', function (): void {
    config(['view.compiled' => false]);

    artisan('craft:up', ['--noBackup' => true])
        ->doesntExpectOutputToContain('Compiled views')
        ->assertSuccessful();
});

it('lists licensing issues and only continues if confirmed', function (bool $confirmed): void {
    Http::fake([Api::craftApiEndpoint().'/updates*' => Http::response(['cms' => []], headers: [
        'X-Craft-License-Info' => 'craft:1;pro;astray',
    ])]);

    $ran = false;
    UpCommand::add('Tracking', function () use (&$ran): void {
        $ran = true;
    });

    $version = Cms::VERSION;

    $command = artisan('craft:up', ['--noBackup' => true])
        ->expectsOutputToContain("Craft isn’t licensed to run version $version")
        ->expectsConfirmation('Continue anyway?', $confirmed ? 'yes' : 'no');

    $confirmed ? $command->assertSuccessful() : $command->assertFailed();
    $command->run();

    expect($ran)->toBe($confirmed);
})->with([
    'confirmed' => true,
    'declined' => false,
]);

it('updates the license info again at the end when something changed', function (bool $changed): void {
    Http::fake([Api::craftApiEndpoint().'/updates*' => Http::response(['cms' => []])]);

    if ($changed) {
        // As a migration or a plugin installed from project config would
        app(LicenseInfoRefresh::class)->queue();
    }

    expect(Artisan::call('craft:up', ['--noBackup' => true]))->toBe(0)
        ->and(substr_count(Artisan::output(), 'Updating license info'))->toBe($changed ? 2 : 1);

    Http::assertSentCount($changed ? 2 : 1);
})->with([
    'changed' => true,
    'unchanged' => false,
]);
