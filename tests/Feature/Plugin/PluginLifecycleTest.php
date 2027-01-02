<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Plugin\Exceptions\InvalidPluginException;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Tests\TestClasses\TestPlugin\src\TestPlugin;
use CraftCms\Cms\Update\Updates;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    LifecycleTestPlugin::$registered = [];
    LifecycleTestPlugin::$booted = [];
    LifecycleTestPlugin::$registeredWhenBooted = [];
    LifecycleTestPlugin::$bootedWith = [];

    app()->forgetInstance(Plugins::class);
    app()->forgetInstance(FirstLifecycleTestPlugin::class);
    app()->forgetInstance(SecondLifecycleTestPlugin::class);
    app()->forgetInstance(DisabledLifecycleTestPlugin::class);
});

it('registers all enabled plugins before Laravel boots any of them', function (): void {
    $plugins = app(Plugins::class);

    configureLifecyclePlugins($plugins, [
        'a-first' => [FirstLifecycleTestPlugin::class, true],
        'b-second' => [SecondLifecycleTestPlugin::class, true],
        'c-disabled' => [DisabledLifecycleTestPlugin::class, false],
    ]);

    $booted = new ReflectionProperty(Application::class, 'booted');
    $wasBooted = $booted->getValue(app());
    $booted->setValue(app(), false);

    try {
        $plugins->loadPlugins();

        expect(LifecycleTestPlugin::$registered)
            ->toEqualCanonicalizing(['a-first', 'b-second'])
            ->and(LifecycleTestPlugin::$booted)->toBeEmpty();

        $bootProvider = new ReflectionMethod(Application::class, 'bootProvider');
        $bootProvider->invoke(app(), app()->getProvider(FirstLifecycleTestPlugin::class));
        $bootProvider->invoke(app(), app()->getProvider(SecondLifecycleTestPlugin::class));
    } finally {
        $booted->setValue(app(), $wasBooted);
    }

    expect(LifecycleTestPlugin::$booted)
        ->toEqualCanonicalizing(['a-first', 'b-second'])
        ->and(LifecycleTestPlugin::$registeredWhenBooted['a-first'])
        ->toEqualCanonicalizing(['a-first', 'b-second'])
        ->and(LifecycleTestPlugin::$registeredWhenBooted['b-second'])
        ->toEqualCanonicalizing(['a-first', 'b-second'])
        ->and(LifecycleTestPlugin::$bootedWith['a-first'])->toBe($plugins)
        ->and(LifecycleTestPlugin::$bootedWith['b-second'])->toBe($plugins)
        ->and($plugins->getPlugin('a-first'))
        ->toBe(app()->getProvider(FirstLifecycleTestPlugin::class))
        ->and(app()->getProvider(DisabledLifecycleTestPlugin::class))->toBeNull();
});

it('does not change the loaded plugin collection after enablement changes', function (): void {
    $plugins = app(Plugins::class);

    configureLifecyclePlugins($plugins, [
        'a-first' => [FirstLifecycleTestPlugin::class, true],
        'c-disabled' => [DisabledLifecycleTestPlugin::class, false],
    ]);

    $plugins->loadPlugins();
    $first = $plugins->getPlugin('a-first');

    $plugins->disablePlugin('a-first');
    $plugins->enablePlugin('c-disabled');

    expect($plugins->getPlugin('a-first'))->toBe($first)
        ->and($plugins->getPlugin('c-disabled'))->toBeNull();
});

it('treats a plugin enabled earlier in the same request as enabled', function (string $operation): void {
    $plugins = app(Plugins::class);

    configureLifecyclePlugins($plugins, [
        'c-disabled' => [DisabledLifecycleTestPlugin::class, false],
    ]);

    $plugins->loadPlugins();
    $plugins->enablePlugin('c-disabled');

    expect($plugins->getPluginInfo('c-disabled')['isEnabled'])->toBeTrue();

    $plugins->{$operation}('c-disabled');

    expect($plugins->isPluginEnabled('c-disabled'))->toBeFalse()
        ->and($plugins->isPluginInstalled('c-disabled'))->toBe($operation === 'disablePlugin');
})->with(['disablePlugin', 'uninstallPlugin']);

it('stores the same info for a plugin installed during the request as for a loaded one', function (): void {
    $plugins = app(Plugins::class);

    configureLifecyclePlugins($plugins, [
        'c-disabled' => [DisabledLifecycleTestPlugin::class, false],
    ]);

    $plugins->loadPlugins();
    $plugins->uninstallPlugin('c-disabled', true);
    $plugins->installPlugin('c-disabled');
    $plugin = $plugins->createPlugin('c-disabled');

    expect($plugins->getStoredPluginInfo('c-disabled'))
        ->toMatchArray(['handle' => 'c-disabled', 'version' => $plugin->version, 'schemaVersion' => $plugin->schemaVersion, 'enabled' => true])
        ->and($plugins->isPluginUpdatePending($plugin))->toBeFalse()
        ->and($plugins->hasPluginVersionNumberChanged($plugin))->toBeFalse();
});

it('doesn’t look for plugin migrations until Craft has converted a Craft 5 migrations table', function (): void {
    $plugins = app(Plugins::class);

    configureLifecyclePlugins($plugins, [
        'a-first' => [FirstLifecycleTestPlugin::class, true],
    ]);

    // Craft 5’s plugins and migrations tables, with a plugin update that didn’t raise its schema version
    Schema::table(Table::PLUGINS, fn (Blueprint $table) => $table->dropColumn('migrationsHash'));
    Schema::table(Table::MIGRATIONS, fn (Blueprint $table) => $table->renameColumn('migration', 'name'));
    DB::table(Table::PLUGINS)->where('handle', 'a-first')->update(['version' => '0.9.0']);

    $plugins->loadPlugins();

    expect($plugins->isPluginUpdatePending($plugins->getPlugin('a-first')))->toBeFalse()
        ->and($plugins->getStoredPluginInfo('a-first'))->not->toHaveKey('migrationsHash');
});

it('runs plugin migrations and records plugin migration hashes once Craft’s migrations add the hash column', function (): void {
    $plugins = app(Plugins::class);

    configureLifecyclePlugins($plugins, [
        'a-first' => [FirstLifecycleTestPlugin::class, true],
        'b-second' => [SecondLifecycleTestPlugin::class, true],
    ]);

    // Other parallel test processes would see a migration in the test plugin’s folder
    $basePath = sys_get_temp_dir().'/'.uniqid('craft-plugin-upgrade-migration-test-');
    File::ensureDirectoryExists("$basePath/src");
    File::ensureDirectoryExists("$basePath/database/migrations");
    File::put("$basePath/database/migrations/2026_01_01_000000_lifecycle_update.php", '<?php return new class extends CraftCms\Cms\Database\Migration {
        public function up(): void {}

        public function down(): void {}
    };');
    $composerPluginInfo = new ReflectionProperty($plugins, 'composerPluginInfo');
    $info = $composerPluginInfo->getValue($plugins);
    $info['a-first']['basePathOverride'] = "$basePath/src";
    $composerPluginInfo->setValue($plugins, $info);

    // Plugins load before Craft’s migrations add the column, like they do when updating from an earlier Craft version
    Schema::table(Table::PLUGINS, fn (Blueprint $table) => $table->dropColumn('migrationsHash'));
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->regenerateExternalConfig();
    $plugins->loadPlugins();
    app()->forgetInstance(Updates::class);
    $updates = app(Updates::class);
    $handles = $updates->pendingMigrationHandles();
    Schema::table(Table::PLUGINS, fn (Blueprint $table) => $table->string('migrationsHash')->nullable());

    try {
        // Craft’s own migrations would add the column, so its handle is in the list when updating
        $updates->runMigrations(['craft', ...$handles]);
        $hashes = array_map(
            fn (string $handle) => $plugins->getPlugin($handle)->getMigrator()->getMigrationsHash(),
            ['a-first' => 'a-first', 'b-second' => 'b-second'],
        );
    } finally {
        File::deleteDirectory($basePath);
    }

    expect($handles)->not->toContain('a-first')
        ->and(DB::table(Table::MIGRATIONS)->where('track', 'plugin:a-first')->pluck('migration')->all())
        ->toBe(['2026_01_01_000000_lifecycle_update'])
        ->and(DB::table(Table::PLUGINS)->orderBy('handle')->pluck('migrationsHash', 'handle')->only(['a-first', 'b-second'])->all())
        ->toBe($hashes)
        ->and($projectConfig->get(ProjectConfig::PATH_PLUGINS.'.b-second.migrationsHash'))->toBe($hashes['b-second']);
});

it('records a plugin update without changing a read-only project config', function (): void {
    $plugins = app(Plugins::class);

    configureLifecyclePlugins($plugins, [
        'a-first' => [FirstLifecycleTestPlugin::class, true],
    ]);

    $plugins->loadPlugins();
    $plugin = $plugins->getPlugin('a-first');
    $staleHash = sha1('older migrations');
    DB::table(Table::PLUGINS)->where('handle', 'a-first')->update(['migrationsHash' => $staleHash]);
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->set(ProjectConfig::PATH_PLUGINS.'.a-first.migrationsHash', $staleHash);
    $projectConfig->readOnly = true;

    $plugins->updatePluginVersionInfo($plugin);

    expect(DB::table(Table::PLUGINS)->where('handle', 'a-first')->value('migrationsHash'))
        ->toBe($plugin->getMigrator()->getMigrationsHash())
        ->and($projectConfig->get(ProjectConfig::PATH_PLUGINS.'.a-first.migrationsHash'))->toBe($staleHash);
});

it('records a plugin’s migrations hash after its migration files change without anything to migrate', function (): void {
    $plugins = app(Plugins::class);

    configureLifecyclePlugins($plugins, [
        'a-first' => [FirstLifecycleTestPlugin::class, true],
    ]);

    $staleHash = sha1('removed migrations');
    DB::table(Table::PLUGINS)->where('handle', 'a-first')->update(['migrationsHash' => $staleHash]);
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->set(ProjectConfig::PATH_PLUGINS.'.a-first.migrationsHash', $staleHash);
    $projectConfig->regenerateExternalConfig();

    $plugins->loadPlugins();
    $hash = $plugins->getPlugin('a-first')->getMigrator()->getMigrationsHash();

    expect(DB::table(Table::PLUGINS)->where('handle', 'a-first')->value('migrationsHash'))->toBe($hash)
        ->and($projectConfig->get(ProjectConfig::PATH_PLUGINS.'.a-first.migrationsHash'))->toBe($hash);
});

it('lets a plugin’s install migration change the project config once', function (): void {
    $plugins = app(Plugins::class);

    configureLifecyclePlugins($plugins, [
        'c-disabled' => [DisabledLifecycleTestPlugin::class, false],
    ]);

    // Other parallel test processes would see a migration in the test plugin’s folder
    $basePath = sys_get_temp_dir().'/'.uniqid('craft-plugin-install-migration-test-');
    File::ensureDirectoryExists("$basePath/src");
    File::ensureDirectoryExists("$basePath/database/migrations");
    File::put("$basePath/database/migrations/Install.php", '<?php return new class extends CraftCms\Cms\Database\Migration {
        public function up(): void
        {
            $this->changeProjectConfig(fn ($projectConfig) => $projectConfig->set("lifecycleInstallChange", true));
        }

        public function down(): void {}
    };');
    $composerPluginInfo = new ReflectionProperty($plugins, 'composerPluginInfo');
    $info = $composerPluginInfo->getValue($plugins);
    $info['c-disabled']['basePathOverride'] = "$basePath/src";
    $composerPluginInfo->setValue($plugins, $info);

    try {
        $plugins->loadPlugins();
        $plugins->uninstallPlugin('c-disabled', true);
        $plugins->installPlugin('c-disabled');
    } finally {
        File::deleteDirectory($basePath);
    }

    $projectConfig = app(ProjectConfig::class);

    expect($projectConfig->get('lifecycleInstallChange'))->toBeTrue()
        ->and($projectConfig->get(ProjectConfig::PATH_PLUGINS.'.c-disabled.configMigrations'))->toBe(['Install']);
});

it('checks the migrations of plugins the incoming project config would install or enable', function (bool $installed, bool $enabled, bool $sameMigrations, bool $compatible): void {
    $plugins = app(Plugins::class);
    $projectConfig = app(ProjectConfig::class);

    configureLifecyclePlugins($plugins, [
        'd-incoming' => [SecondLifecycleTestPlugin::class, false],
    ]);

    if (! $installed) {
        DB::table(Table::PLUGINS)->where('handle', 'd-incoming')->delete();
    }

    // Plugins load before the incoming project config installs or enables the plugin
    $plugins->loadPlugins();
    $hash = $plugins->createPlugin('d-incoming')->getMigrator()->getMigrationsHash();
    $projectConfig->muteEvents = true;
    $projectConfig->set(ProjectConfig::PATH_PLUGINS.'.d-incoming.enabled', $enabled);
    $projectConfig->set(ProjectConfig::PATH_PLUGINS.'.d-incoming.migrationsHash', $sameMigrations ? $hash : sha1('other migrations'));
    $projectConfig->muteEvents = false;
    $projectConfig->regenerateExternalConfig();

    $issues = [];

    expect($projectConfig->getIsConfigCompatible($issues))->toBe($compatible)
        ->and(array_column($issues, 'cause'))->toBe($compatible ? [] : ['D Incoming']);
})->with([
    'newly installed, same migrations' => [false, true, true, true],
    'newly installed, other migrations' => [false, true, false, false],
    'newly enabled, other migrations' => [true, true, false, false],
    'still disabled, other migrations' => [true, false, false, true],
]);

it('returns null for plugin classes that do not implement the plugin interface', function (): void {
    $plugins = app(Plugins::class);

    configureLifecyclePlugins($plugins, [
        'invalid' => [stdClass::class, true],
    ]);

    expect($plugins->createPlugin('invalid'))->toBeNull();
});

it('rejects plugin classes discovered as Laravel providers', function (): void {
    app()->forgetInstance(Plugins::class);

    $manifest = Mockery::mock(PackageManifest::class);
    $manifest->shouldReceive('providers')->andReturn([FirstLifecycleTestPlugin::class]);
    app()->instance(PackageManifest::class, $manifest);

    $plugins = app(Plugins::class);

    configureLifecyclePlugins($plugins, [
        'a-first' => [FirstLifecycleTestPlugin::class, true],
    ]);

    $plugins->loadPlugins();
})->throws(InvalidPluginException::class, 'must not be declared as a Laravel service provider');

function configureLifecyclePlugins(Plugins $plugins, array $definitions): void
{
    $composerPluginInfo = [];

    foreach ($definitions as $handle => [$class, $enabled]) {
        $packageName = "craftcms/{$handle}";

        $composerPluginInfo[$handle] = [
            'class' => $class,
            'handle' => $handle,
            'name' => str($handle)->headline()->value(),
            'packageName' => $packageName,
            'version' => '1.0.0',
            'basePath' => dirname(new ReflectionClass(TestPlugin::class)->getFileName()),
        ];

        DB::table(Table::PLUGINS)->insert([
            'handle' => $handle,
            'version' => '1.0.0',
            'schemaVersion' => '1.0.0',
            'installDate' => now(),
            'dateCreated' => now(),
            'dateUpdated' => now(),
            'uid' => Str::uuid(),
        ]);

        app(ProjectConfig::class)->set(
            path: ProjectConfig::PATH_PLUGINS.'.'.$handle,
            value: [
                'edition' => 'standard',
                'enabled' => $enabled,
                'schemaVersion' => '1.0.0',
            ],
            message: "Configure {$handle} for a plugin lifecycle test",
        );
    }

    new ReflectionProperty($plugins, 'composerPluginInfo')->setValue($plugins, $composerPluginInfo);
}

abstract class LifecycleTestPlugin extends TestPlugin
{
    public static array $registered = [];

    public static array $booted = [];

    public static array $registeredWhenBooted = [];

    public static array $bootedWith = [];

    #[Override]
    public function register(): void
    {
        self::$registered[] = $this->handle;
    }

    public function boot(Plugins $plugins): void
    {
        self::$booted[] = $this->handle;
        self::$registeredWhenBooted[$this->handle] = self::$registered;
        self::$bootedWith[$this->handle] = $plugins;
    }
}

class FirstLifecycleTestPlugin extends LifecycleTestPlugin {}

class SecondLifecycleTestPlugin extends LifecycleTestPlugin {}

class DisabledLifecycleTestPlugin extends LifecycleTestPlugin {}
