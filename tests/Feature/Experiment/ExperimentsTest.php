<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Experiment\Experiment;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\Http\Controllers\Updates\UpdaterController;
use CraftCms\Cms\Http\Middleware\CheckForUpdates;
use CraftCms\Cms\Support\Api;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Update\Updates;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\ExpectationFailedException;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\postJson;

beforeEach(function () {
    // The test database has Craft's own experiments installed, and these tests start with none
    $this->installedExperiments = array_keys(app(Experiments::class)->installed());
    foreach ($this->installedExperiments as $handle) {
        app(Experiments::class)->uninstall($handle);
    }

    $this->migrationsPath = sys_get_temp_dir().'/'.uniqid('craft-experiment-test-');
    File::ensureDirectoryExists($this->migrationsPath);
    $this->table = 'experiment_'.uniqid();

    File::put("$this->migrationsPath/2026_12_18_000000_create_experiment_table.php", <<<PHP
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration {
            public function up(): void
            {
                Schema::create('$this->table', function (Blueprint \$table): void {
                    \$table->id();
                });
            }

            public function down(): void
            {
                Schema::dropIfExists('$this->table');
            }
        };
        PHP);

    $this->experiments = app(Experiments::class);
    $this->experiments->register(new Experiment(
        handle: 'testFeature',
        name: 'Test feature',
        migrationsPath: $this->migrationsPath,
    ));
});

afterEach(function () {
    Schema::dropIfExists($this->table);
    File::deleteDirectory($this->migrationsPath);

    foreach ($this->installedExperiments as $handle) {
        if (! app(Experiments::class)->isInstalled($handle)) {
            app(Experiments::class)->install($handle);
        }
    }
});

it('runs an experiment’s migrations on its own track when it’s installed', function () {
    expect($this->experiments->isInstalled('testFeature'))->toBeFalse();
    $configBefore = ProjectConfig::get();

    $this->experiments->install('testFeature');

    expect($this->experiments->isInstalled('testFeature'))->toBeTrue()
        ->and(DB::table(Table::EXPERIMENTS)->pluck('handle')->all())->toBe(['testFeature'])
        ->and(ProjectConfig::get())->toBe($configBefore)
        ->and(Schema::hasTable($this->table))->toBeTrue()
        ->and(DB::table(Table::MIGRATIONS)->where('track', 'experiment:testFeature')->pluck('migration')->all())
        ->toBe(['2026_12_18_000000_create_experiment_table'])
        ->and(DB::table(Table::MIGRATIONS)->where('track', 'craft')->where('migration', '2026_12_18_000000_create_experiment_table')->exists())
        ->toBeFalse();
});

it('rolls back an experiment’s migrations when it’s uninstalled', function () {
    // No Craft migration creates the table, so a database can switch back to craftcms/cms once every experiment is gone
    expect(Schema::hasTable(Table::EXPERIMENTS))->toBeFalse();

    $this->experiments->install('testFeature');
    $this->experiments->uninstall('testFeature');

    expect($this->experiments->isInstalled('testFeature'))->toBeFalse()
        ->and(Schema::hasTable(Table::EXPERIMENTS))->toBeFalse()
        ->and(Schema::hasTable($this->table))->toBeFalse()
        ->and(DB::table(Table::MIGRATIONS)->where('track', 'experiment:testFeature')->exists())->toBeFalse();
});

it('can install an experiment again after uninstalling it', function () {
    $this->experiments->install('testFeature');
    $this->experiments->uninstall('testFeature');
    $this->experiments->install('testFeature');

    expect(Schema::hasTable($this->table))->toBeTrue()
        ->and(DB::table(Table::MIGRATIONS)->where('track', 'experiment:testFeature')->count())->toBe(1);
});

it('rolls back the migrations that ran when installing fails', function () {
    File::put("$this->migrationsPath/2026_12_18_000001_fail.php", <<<'PHP'
        <?php

        use Illuminate\Database\Migrations\Migration;

        return new class extends Migration {
            public function up(): void
            {
                throw new RuntimeException('Nope.');
            }

            public function down(): void {}
        };
        PHP);

    expect(fn () => $this->experiments->install('testFeature'))->toThrow(RuntimeException::class, 'Nope.')
        ->and($this->experiments->isInstalled('testFeature'))->toBeFalse()
        ->and(Schema::hasTable($this->table))->toBeFalse()
        ->and(DB::table(Table::MIGRATIONS)->where('track', 'experiment:testFeature')->exists())->toBeFalse();
});

it('runs migrations added to an installed experiment with the other pending migrations', function () {
    $this->experiments->install('testFeature');

    addExperimentLabelMigration($this->migrationsPath, $this->table);

    $updates = app(Updates::class);

    expect($updates->areMigrationsPending())->toBeTrue()
        ->and($updates->pendingMigrationHandles())->toContain('experiment:testFeature');

    artisan('craft:migrate:all', ['--no-backup' => true, '--no-interaction' => true])
        ->expectsOutputToContain('“Test feature” experiment')
        ->assertSuccessful();

    expect(Schema::hasColumn($this->table, 'label'))->toBeTrue()
        ->and($updates->pendingMigrationHandles())->not->toContain('experiment:testFeature');
});

it('installs and uninstalls experiments from the console', function () {
    $this->experiments->register(new Experiment(handle: 'otherFeature', name: 'Other feature'));

    artisan('craft:experiment:install', ['handle' => 'testFeature', '--no-interaction' => true])
        ->expectsOutputToContain('Installing “Test feature”')
        ->assertSuccessful();
    artisan('craft:experiment:install', ['handle' => 'otherFeature', '--no-interaction' => true])->assertSuccessful();

    expect(Schema::hasTable($this->table))->toBeTrue()
        ->and(array_keys($this->experiments->installed()))->toEqualCanonicalizing(['testFeature', 'otherFeature']);

    artisan('craft:experiment:uninstall', ['--all' => true, '--no-interaction' => true])->assertSuccessful();

    expect($this->experiments->installed())->toBe([])
        ->and(Schema::hasTable($this->table))->toBeFalse();
});

it('only changes experiments from the console with --force when admin changes are disallowed', function () {
    Cms::config()->allowAdminChanges = false;

    artisan('craft:experiment:install', ['handle' => 'testFeature'])
        ->expectsConfirmation('Are you sure you want to run this command?', 'no')
        ->assertFailed();

    expect($this->experiments->isInstalled('testFeature'))->toBeFalse();

    artisan('craft:experiment:install', ['handle' => 'testFeature', '--force' => true, '--no-interaction' => true])->assertSuccessful();

    expect($this->experiments->isInstalled('testFeature'))->toBeTrue();
});

it('fails in the console for experiments that aren’t registered', function () {
    artisan('craft:experiment:install', ['handle' => 'missing', '--no-interaction' => true])
        ->expectsOutputToContain('No experiment exists with the handle `missing`.')
        ->assertFailed();
});

it('installs, uninstalls and reinstalls every registered experiment without a trace', function () {
    foreach (array_keys($this->experiments->all()) as $handle) {
        assertExperimentRoundTrips($handle);
    }
});

it('catches an experiment whose down() leaves something behind', function () {
    File::put("$this->migrationsPath/2026_12_18_000001_add_column.php", <<<PHP
        <?php

        use Illuminate\\Database\\Migrations\\Migration;
        use Illuminate\\Database\\Schema\\Blueprint;
        use Illuminate\\Support\\Facades\\Schema;

        return new class extends Migration {
            public function up(): void
            {
                Schema::create('{$this->table}_extra', fn (Blueprint \$table) => \$table->id());
            }

            public function down(): void {}
        };
        PHP);

    try {
        expect(fn () => assertExperimentRoundTrips('testFeature'))
            ->toThrow(ExpectationFailedException::class, 'didn’t restore the schema');
    } finally {
        Schema::dropIfExists("{$this->table}_extra");
    }
});

it('refuses to install an experiment while another is being installed or uninstalled', function () {
    $lock = Cache::lock('craft-experiments', 600);
    $lock->get();

    try {
        expect(fn () => $this->experiments->install('testFeature'))->toThrow(RuntimeException::class);
    } finally {
        $lock->release();
    }

    expect($this->experiments->isInstalled('testFeature'))->toBeFalse()
        ->and(Schema::hasTable($this->table))->toBeFalse();
});

it('rolls back an experiment whose migrations path is an alias', function () {
    Aliases::set('@experimentMigrations', $this->migrationsPath);
    $this->experiments->register(new Experiment(handle: 'aliased', name: 'Aliased', migrationsPath: '@experimentMigrations'));

    $this->experiments->install('aliased');

    expect(Schema::hasTable($this->table))->toBeTrue();

    $this->experiments->uninstall('aliased');

    expect(Schema::hasTable($this->table))->toBeFalse()
        ->and(DB::table(Table::MIGRATIONS)->where('track', 'experiment:aliased')->exists())->toBeFalse();
});

it('shows the database update screen when an installed experiment has new migrations', function () {
    $this->experiments->install('testFeature');
    addExperimentLabelMigration($this->migrationsPath, $this->table);
    TemplateMode::set(TemplateMode::Cp);

    $response = app(CheckForUpdates::class)->handle(Request::create(Cms::config()->routing->cpTrigger), fn () => 'passed');

    expect($response)->not->toBe('passed')
        ->and($response->getContent())->toContain('Complete the Update');
});

it('runs an installed experiment’s new migrations when the updater finishes an update', function () {
    actingAs(User::find()->one());
    Http::fake([Api::craftApiEndpoint().'/updates*' => Http::response(['cms' => []])]);
    $this->experiments->install('testFeature');
    addExperimentLabelMigration($this->migrationsPath, $this->table);

    $data = Crypt::encrypt(Json::encode([
        'install' => ['craft' => Cms::VERSION],
        'packageNames' => ['craft' => 'craftcms/cms'],
    ]));

    postJson(action([UpdaterController::class, 'serverCheck']), ['data' => $data])
        ->assertOk()
        ->assertJsonMissingPath('finished');

    postJson(action([UpdaterController::class, 'migrate']), ['data' => $data])->assertOk();

    expect(Schema::hasColumn($this->table, 'label'))->toBeTrue();
});

it('rejects experiments that aren’t registered', function () {
    $this->experiments->install('missing');
})->throws(InvalidArgumentException::class);

it('rejects duplicate handles', function (string $handle) {
    $this->experiments->register(new Experiment($handle, 'Again'));
})->with(['testFeature', 'testfeature'])->throws(InvalidArgumentException::class);

it('only accepts handles whose track fits the migrations table', function () {
    $handle = 'a'.str_repeat('b', 243);
    $this->experiments->register(new Experiment($handle, 'Long'));
    $this->experiments->install($handle);

    expect($this->experiments->isInstalled($handle))->toBeTrue()
        ->and(fn () => new Experiment($handle.'c', 'Too long'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Experiment($handle."\n", 'Too long'))->toThrow(InvalidArgumentException::class);
});

it('waits for an install or uninstall to finish before running an experiment’s new migrations', function () {
    $this->experiments->install('testFeature');
    addExperimentLabelMigration($this->migrationsPath, $this->table);
    $lock = Cache::lock('craft-experiments', 600);
    $lock->get();

    try {
        expect(fn () => artisan('craft:migrate:all', ['--no-backup' => true, '--no-interaction' => true])->run())
            ->toThrow(RuntimeException::class);
    } finally {
        $lock->release();
    }

    expect(Schema::hasColumn($this->table, 'label'))->toBeFalse();
});

it('won’t claim to uninstall every experiment while an installed one isn’t registered', function () {
    $this->experiments->install('testFeature');
    DB::table(Table::EXPERIMENTS)->insert(['handle' => 'unregistered', 'dateInstalled' => now()]);

    artisan('craft:experiment:uninstall', ['--all' => true, '--no-interaction' => true])
        ->expectsOutputToContain('unregistered')
        ->assertFailed();

    expect($this->experiments->isInstalled('testFeature'))->toBeTrue();
});

/**
 * Adds a migration to an experiment, which adds a `label` column to its table.
 */
function addExperimentLabelMigration(string $migrationsPath, string $table): void
{
    File::put("$migrationsPath/2026_12_18_000001_add_column.php", <<<PHP
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration {
            public function up(): void
            {
                Schema::table('$table', fn (Blueprint \$table) => \$table->string('label')->nullable());
            }

            public function down(): void
            {
                Schema::table('$table', fn (Blueprint \$table) => \$table->dropColumn('label'));
            }
        };
        PHP);
}
