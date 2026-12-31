<?php

declare(strict_types=1);

namespace CraftCms\Cms\Tests;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Dashboard\Widgets\Widget;
use CraftCms\Cms\Database\ConnectionConfig;
use CraftCms\Cms\Database\Migrations\Install;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\Field\LinkTypes\BaseElementLinkType;
use CraftCms\Cms\FieldLayout\FieldLayoutComponent;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Http\Middleware\PreventRequestsDuringMaintenance as CraftMaintenanceMiddleware;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Search\Search;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\PHP;
use CraftCms\Cms\Tests\Support\DatabaseLock;
use CraftCms\Cms\Tests\Support\GuardsUtcDateBindings;
use CraftCms\Cms\Tests\Support\IsolatesParallelFiles;
use CraftCms\Cms\Tests\Support\RegistersPackageAliases;
use CraftCms\Cms\Tests\Support\SkipsRepeatedDstHour;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Foundation\Testing\CachedState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\WithCachedRoutes;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Mcp\Server\Capability\Discovery\CachedDiscoverer;
use Mcp\Server\Capability\Discovery\Discoverer;
use Mcp\Server\Capability\Discovery\DiscovererInterface;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase as Orchestra;
use Override;
use Pdo\Pgsql;
use Psr\Log\NullLogger;
use ReflectionProperty;

class TestCase extends Orchestra
{
    use IsolatesParallelFiles;
    use RefreshDatabase;
    use RegistersPackageAliases;
    use WithCachedRoutes;
    use WithWorkbench;

    private static bool $parallelDatabaseCreated = false;

    #[Override]
    protected function resolveApplicationResolvingCallback($app): void
    {
        parent::resolveApplicationResolvingCallback($app);

        if (CachedState::$cachedRoutes !== null) {
            $app->booting(fn () => $this->markRoutesCached($app));
            $app->booted(fn () => $this->restoreCachedMaintenanceRouteExceptions());
        }
    }

    protected function restoreCachedMaintenanceRouteExceptions(): void
    {
        CraftMaintenanceMiddleware::registerRouteExceptions(
            CachedState::$cachedRoutes['craftMaintenanceExceptions'] ??= CraftMaintenanceMiddleware::routeExceptionTemplates(app(Router::class)->getRoutes()->getRoutes()),
        );
    }

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (getenv('TEST_TOKEN') !== false) {
            return;
        }

        DatabaseLock::acquire();
    }

    #[Override]
    protected function setUp(): void
    {
        // This is so route registration in tests work
        $_SERVER['CRAFT_EDITION'] = Edition::Pro->handle();

        $databaseNeedsMigration = ! RefreshDatabaseState::$migrated;

        if ($databaseNeedsMigration) {
            CachedState::$cachedRoutes = null;
        }

        parent::setUp();

        if ($databaseNeedsMigration) {
            CachedState::$cachedRoutes = null;
        }

        config()->set('app.debug', true);

        app()->setLocale('en-US');
        app()->maintenanceMode()->deactivate();

        // Reset timezone to a consistent value for tests
        // This is needed because AppServiceProvider::setTimezone() runs during boot,
        // before RefreshDatabase has prepared the database, potentially reading stale data
        Cms::config()->timezone('America/Los_Angeles');
        Cms::setDefaultTimezone();

        SkipsRepeatedDstHour::register();
        GuardsUtcDateBindings::register();

        // Tests run in Cp by default
        TemplateMode::set(TemplateMode::Cp);

        // MySQL InnoDB fulltext indexes are not transactional — data inserted
        // within a transaction is invisible to MATCH...AGAINST queries. Since
        // RefreshDatabase wraps each test in a transaction, disable fulltext
        // so searches fall back to LIKE and can see the test's own rows.
        if (DB::isMysql()) {
            app(Search::class)->useFullText = false;
        }

        Factory::guessFactoryNamesUsing(
            fn (string $modelName) => 'CraftCms\\Cms\\Database\\Factories\\'.class_basename($modelName).'Factory'
        );

        Http::preventStrayRequests();

        $this->withoutVite();
    }

    protected function connectionsToTransact(): array
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return [config('database.default')];
        }

        return [config('database.default'), 'db2'];
    }

    #[Override]
    protected function tearDown(): void
    {
        app()->maintenanceMode()->deactivate();
        Gate::clearResolvedInstances();
        PreventRequestsDuringMaintenance::flushState();

        app(ProjectConfig::class)->reset();

        self::resetStaticCaches();

        unset($_SERVER['CRAFT_SITE']);
        unset($_SERVER['CRAFT_SITE_UPPER']);

        parent::tearDown();
    }

    /**
     * Reset static caches that accumulate across tests, preventing memory leaks.
     */
    private static function resetStaticCaches(): void
    {
        // Flush Macroable macros from base classes
        Element::flushMacros();
        Field::flushMacros();
        FieldLayoutComponent::flushMacros();
        Widget::flushMacros();

        // GraphQL types are built from the schema of the test that first asks for them
        GqlEntityRegistry::flush();

        // ElementQuery has its own $macros property (not via Macroable trait)
        new ReflectionProperty(ElementQuery::class, 'macros')->setValue(null, []);

        // Reset static array caches that grow unboundedly across tests
        $resets = [
            [Element::class, 'sources', []],
            [BaseElementLinkType::class, 'fetchedElements', []],
            [PHP::class, 'basePaths', []],
            [FieldLayoutComponent::class, 'defaultElementConditions', []],
            [CustomField::class, 'defaultElementEditConditions', []],
        ];

        foreach ($resets as [$class, $property, $default]) {
            new ReflectionProperty($class, $property)->setValue(null, $default);
        }
    }

    protected function refreshTestDatabase(): void
    {
        if (! RefreshDatabaseState::$migrated) {
            // Clear any stale cached info from previous test runs
            // This must happen before db:wipe to ensure fresh state
            Context::forgetHidden('craft.info');
            Context::forgetHidden('craft.isInstalled');

            $this->artisan('db:wipe');

            app(ProjectConfig::class)->reset();

            $site = new Site([
                'name' => 'Craft test site',
                'handle' => 'defaultSite',
                'language' => 'en-US',
                'baseUrl' => 'https://localhost/',
                'primary' => true,
                'hasUrls' => true,
            ]);

            $migration = new Install(
                username: 'craftcms',
                password: 'craftcms2018!!',
                email: 'support@craftcms.com',
                site: $site,
            )->silent();

            Cache::lock(ProjectConfig::MUTEX_NAME)->forceRelease();

            $migrator = app(Migrator::class)->track('craft');
            $migrator->runMigration($migration, 'up');
            $migrator->getRepository()->log('Install', 1);

            // Mark all existing Craft migrations as applied
            foreach ($migrator->getPendingMigrations() as $file) {
                $migrator->getRepository()->log($migrator->getMigrationName($file), 1);
            }

            // So their tests see the features as admins who install them do
            foreach (array_keys(app(Experiments::class)->all()) as $handle) {
                app(Experiments::class)->install($handle);
            }

            RefreshDatabaseState::$migrated = true;
        }

        $this->beginDatabaseTransaction();
    }

    #[Override]
    protected function defineEnvironment($app): void
    {
        // Cache only file discovery across applications, not per-user filtering or plugin registrations.
        static $discoverer = new CachedDiscoverer(
            new Discoverer,
            new CacheRepository(new ArrayStore(serializesValues: true)),
            new NullLogger,
        );
        $app->instance(DiscovererInterface::class, $discoverer);

        $projectConfigFolder = 'project';

        if (($token = getenv('TEST_TOKEN')) !== false) {
            $projectConfigFolder .= "_$token";
            $storagePath = $app->storagePath("parallel_$token");
            $app->useStoragePath($storagePath);
            File::ensureDirectoryExists($storagePath);
            File::ensureDirectoryExists($app->storagePath('framework'));
            File::ensureDirectoryExists($app->storagePath('framework/testing'));

            $compiledViewsPath = $app->storagePath('framework/views');
            File::ensureDirectoryExists($compiledViewsPath);
            $app->make(ConfigRepository::class)->set('view.compiled', $compiledViewsPath);

            $app->afterResolving(ProjectConfig::class, function (ProjectConfig $projectConfig) use ($projectConfigFolder) {
                $projectConfig->folderName = $projectConfigFolder;
                $projectConfig->writeYamlAutomatically = false;
            });
        }

        File::cleanDirectory(config_path("craft/$projectConfigFolder"));

        File::cleanDirectory(storage_path('runtime/compiled_classes'));
        File::cleanDirectory(storage_path('logs'));

        $this->loadEnvironmentVariables($app);

        tap($app->make(ConfigRepository::class), function (ConfigRepository $config) {
            $config->set('inertia.pages.paths', [__DIR__.'/../resources/js/pages']);

            $connection = env('DB_CONNECTION', 'testing');
            $driver = $config->get("database.connections.{$connection}.driver");

            $config->set('database.default', $connection);
            $config->set('queue.failed.database', $connection);
            $config->set("database.connections.{$connection}.database", env('DB_DATABASE', database_path('craft_tests.sqlite')));
            $config->set("database.connections.{$connection}.host", env('DB_HOST', '127.0.0.1'));
            $config->set("database.connections.{$connection}.username", env('DB_USERNAME', 'root'));
            $config->set("database.connections.{$connection}.password", env('DB_PASSWORD', ''));
            $config->set("database.connections.{$connection}.charset", env('DB_CHARSET', in_array($driver, ['mysql', 'mariadb']) ? 'utf8mb4' : 'utf8'));
            $config->set("database.connections.{$connection}.collation", env('DB_COLLATION', in_array($driver, ['mysql', 'mariadb']) ? 'utf8mb4_unicode_ci' : 'utf8'));
            $config->set("database.connections.{$connection}.prefix", env('DB_PREFIX'));

            $connectionConfig = $config->get("database.connections.{$connection}");

            if (is_array($connectionConfig)) {
                $connectionConfig = ConnectionConfig::normalize($connectionConfig);

                if (($connectionConfig['driver'] ?? null) === 'sqlite') {
                    $connectionConfig['foreign_key_constraints'] = true;

                    unset(
                        $connectionConfig['busy_timeout'],
                        $connectionConfig['journal_mode'],
                        $connectionConfig['pragmas'],
                        $connectionConfig['synchronous'],
                    );

                    // Disposable databases need rollback, not durability after a process or machine crash.
                    $connectionConfig['journal_mode'] = 'MEMORY';
                    $connectionConfig['synchronous'] = 'OFF';

                    ConnectionConfig::ensureSqliteDatabaseFile((string) ($connectionConfig['database'] ?? ''));
                }

                if (($token = getenv('TEST_TOKEN')) !== false && ($database = $connectionConfig['database'] ?? null) !== ':memory:') {
                    $config->set("database.connections.{$connection}", $connectionConfig);
                    DB::setDefaultConnection($connection);

                    $parallelDatabase = "{$database}_test_{$token}";

                    if (! self::$parallelDatabaseCreated) {
                        DB::getSchemaBuilder()->dropDatabaseIfExists($parallelDatabase);
                        DB::getSchemaBuilder()->createDatabase($parallelDatabase);
                        self::$parallelDatabaseCreated = true;
                    }

                    $connectionConfig['database'] = $parallelDatabase;
                }

                $config->set("database.connections.{$connection}", $connectionConfig);
                DB::purge($connection);
            }

            if ($connection === 'pgsql') {
                $config->set("database.connections.{$connection}.options", [
                    Pgsql::ATTR_EMULATE_PREPARES => false,
                ]);
            }

            DB::setDefaultConnection($connection);
        });
    }

    /**
     * Loads `tests/.env`, which configures the test database connection.
     *
     * The variables stay in the process environment for the rest of the run.
     */
    protected function loadEnvironmentVariables(Application $app): void
    {
        $app->useEnvironmentPath(__DIR__);
        $app->bootstrapWith([LoadEnvironmentVariables::class]);
    }
}
