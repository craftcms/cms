<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Experiment\Experiment;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Update\Updates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\ExpectationFailedException;

use function Pest\Laravel\artisan;

beforeEach(function () {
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

    app()->forgetInstance(Experiments::class);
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
    app()->forgetInstance(Experiments::class);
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
    $this->experiments->install('testFeature');
    $this->experiments->uninstall('testFeature');

    expect($this->experiments->isInstalled('testFeature'))->toBeFalse()
        ->and(DB::table(Table::EXPERIMENTS)->exists())->toBeFalse()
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

    File::put("$this->migrationsPath/2026_12_18_000001_add_column.php", <<<PHP
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration {
            public function up(): void
            {
                Schema::table('$this->table', fn (Blueprint \$table) => \$table->string('label')->nullable());
            }

            public function down(): void
            {
                Schema::table('$this->table', fn (Blueprint \$table) => \$table->dropColumn('label'));
            }
        };
        PHP);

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

it('rejects experiments that aren’t registered', function () {
    $this->experiments->install('missing');
})->throws(InvalidArgumentException::class);

it('rejects duplicate handles', function () {
    $this->experiments->register(new Experiment('testFeature', 'Again'));
})->throws(InvalidArgumentException::class);
