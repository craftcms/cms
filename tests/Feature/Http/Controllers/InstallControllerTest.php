<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\ConnectionConfig;
use CraftCms\Cms\Database\LaravelMigrations;
use CraftCms\Cms\Http\Controllers\InstallController;
use CraftCms\Cms\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function () {
    Cms::setIsInstalled(false);
});

afterEach(function () {
    if (! User::query()->exists()) {
        Cms::setIsInstalled(true);
        RefreshDatabaseState::$migrated = false;
    }

    putenv('INSTALL_TIMEZONE');
    putenv('INSTALL_BASE_URL');
});

it('503s if debug is disabled', function () {
    config()->set('app.debug', false);

    get(action([InstallController::class, 'index']))->assertServiceUnavailable();
});

it('503s if the configured database can’t be reached', function () {
    $default = config('database.default');
    config()->set('database.connections.unreachable', [
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'port' => 1,
        'database' => 'craft',
        'username' => 'craft',
        'password' => '',
    ]);
    DB::setDefaultConnection('unreachable');

    try {
        expect(fn () => app(InstallController::class))
            ->toThrow(fn (HttpException $e) => expect($e->getStatusCode())->toBe(503));
    } finally {
        DB::setDefaultConnection($default);
    }
});

it('only saves posted db settings once Craft is installed with them', function () {
    $default = config('database.default');
    $connections = config('database.connections');
    $envPath = app()->environmentPath();
    $envFile = app()->environmentFile();
    $dir = storage_path('runtime/install-env-'.uniqid());
    File::ensureDirectoryExists($dir);
    $dotEnv = "DB_HOST=original-host\n";
    File::put("$dir/.env", $dotEnv);
    app()->useEnvironmentPath($dir);
    app()->loadEnvironmentFrom('.env');

    try {
        postJson(action([InstallController::class, 'install']), [
            'db' => [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => 1,
                'database' => 'craft',
                'username' => 'attacker',
                'password' => 'secret',
                'prefix' => 'evil',
            ],
            'account' => [
                'email' => 'admin@example.com',
                'username' => 'admin',
                'password' => 'password123',
            ],
            'site' => [
                'name' => 'Test',
                'baseUrl' => '$APP_URL',
                'language' => 'en-US',
            ],
        ])->assertBadRequest();

        expect(File::get("$dir/.env"))->toBe($dotEnv);
    } finally {
        // The install action applies the posted settings to the `pgsql` and `db2` connections, which the tests
        // also use when they run on PostgreSQL
        config()->set('database.connections', $connections);
        DB::purge('pgsql');
        DB::purge('db2');
        DB::setDefaultConnection($default);
        config()->set('database.default', $default);
        app()->useEnvironmentPath($envPath);
        app()->loadEnvironmentFrom($envFile);
        File::deleteDirectory($dir);
    }
});

it('creates the sessions table for the database session driver on installer requests only', function () {
    config()->set('session.driver', 'database');
    app(SessionManager::class)->forgetDrivers();
    Schema::drop('sessions');

    try {
        get(cp_url('login'))->assertRedirect(action([InstallController::class, 'index']));

        expect(Schema::hasTable('sessions'))->toBeFalse();

        config()->set('app.debug', false);
        get(action([InstallController::class, 'index']))->assertServiceUnavailable();

        expect(Schema::hasTable('sessions'))->toBeFalse();

        config()->set('app.debug', true);
        get(action([InstallController::class, 'index']))->assertOk();

        expect(Schema::hasTable('sessions'))->toBeTrue();
    } finally {
        app(LaravelMigrations::class)->ensureSessionsTable();
    }
});

it('shows the install page', function () {
    Cms::setIsInstalled(false);

    get(action([InstallController::class, 'index']))
        ->assertInertia(function (AssertableInertia $page) {
            $page->component('install/Install')
                ->missing('licenseHtml')
                ->missing('localeOptions')
                ->missing('timezoneOptions')
                ->loadDeferredProps(function (AssertableInertia $reload) {
                    $reload->has('licenseHtml')
                        ->where('licenseHtml', fn ($html) => str_contains($html, 'Copyright © Pixel &amp; Tonic, Inc.'))
                        ->has('localeOptions')
                        ->has('timezoneOptions')
                        ->where('timezoneOptions', fn ($options) => collect($options)->contains(
                            fn ($option) => ($option['value'] ?? null) === 'America/New_York' && str_ends_with($option['label'], '– New York'),
                        ));
                });
        })
        ->assertOk();
});

it('shows the install page during Laravel maintenance', function () {
    app()->maintenanceMode()->activate([]);

    get(action([InstallController::class, 'index']))
        ->assertOk();
});

it('provides driver-specific db defaults to the install page', function () {
    get(action([InstallController::class, 'index']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('dbDefaults.sqlite.database', 'database.sqlite')
            ->where('dbDefaults.mysql.port', '3306')
            ->where('dbDefaults.pgsql.port', '5432')
            ->missing('dbConfig.database'))
        ->assertOk();
});

it('rejects submitted database config when environment edits are unavailable', function (string $environment) {
    $directory = storage_path('runtime/install-env-'.uniqid());
    File::ensureDirectoryExists($directory);
    app()->useEnvironmentPath($directory)->loadEnvironmentFrom('.env');

    if ($environment !== 'missing') {
        File::put("$directory/.env", 'APP_NAME=Unchanged');
    }

    if ($environment === 'cached') {
        app()->instance('config_loaded_from_cache', true);
    } elseif ($environment === 'read-only') {
        chmod("$directory/.env", 0444);
    }

    try {
        postJson(action([InstallController::class, 'install']), [
            'db' => ['driver' => 'sqlite', 'database' => "$directory/database.sqlite"],
        ])->assertBadRequest()
            ->assertJsonPath('message', 'The database connection settings can’t be changed.');

        expect(File::exists("$directory/database.sqlite"))->toBeFalse();

        if ($environment !== 'missing') {
            expect(File::get("$directory/.env"))->toBe('APP_NAME=Unchanged');
        } else {
            expect(File::exists("$directory/.env"))->toBeFalse();
        }
    } finally {
        File::deleteDirectory($directory);
    }
})->with(['missing', 'cached', 'read-only']);

it('can validate the db', function () {
    $connection = config('database.default');
    $driver = Config::get("database.connections.{$connection}.driver");

    $response = postJson(action([InstallController::class, 'validateDb']), [
        'driver' => $driver,
        'host' => Config::get("database.connections.{$connection}.host"),
        'database' => $driver === 'sqlite' ? storage_path('runtime') : 'a non existing database',
        'port' => Config::get("database.connections.{$connection}.port"),
        'username' => Config::get("database.connections.{$connection}.username"),
        'password' => Config::get("database.connections.{$connection}.password"),
        'prefix' => Config::get("database.connections.{$connection}.prefix"),
        'schema' => Config::get("database.connections.{$connection}.schema"),
    ])->assertUnprocessable();

    $response->assertSee($driver === 'sqlite' ? 'is a directory' : 'PDO exception: ');

    $database = $driver === 'sqlite'
        ? storage_path('runtime/validate-sqlite-'.uniqid().'.sqlite')
        : Config::get("database.connections.{$connection}.database");

    try {
        postJson(action([InstallController::class, 'validateDb']), [
            'driver' => Config::get("database.connections.{$connection}.driver"),
            'host' => Config::get("database.connections.{$connection}.host"),
            'database' => $database,
            'port' => Config::get("database.connections.{$connection}.port"),
            'username' => Config::get("database.connections.{$connection}.username"),
            'password' => Config::get("database.connections.{$connection}.password"),
            'prefix' => Config::get("database.connections.{$connection}.prefix"),
            'schema' => Config::get("database.connections.{$connection}.schema"),
        ])->assertOk();
    } finally {
        if ($driver === 'sqlite') {
            File::delete($database);
        }
    }
});

it('can validate and create a sqlite database file', function () {
    $databasePath = storage_path('runtime/install-sqlite-'.uniqid().'.sqlite');

    File::delete($databasePath);

    postJson(action([InstallController::class, 'validateDb']), [
        'driver' => 'sqlite',
        'database' => $databasePath,
        'host' => '127.0.0.1',
        'port' => 3306,
        'username' => 'root',
        'password' => 'secret',
        'schema' => 'public',
    ])->assertOk();

    expect(File::isFile($databasePath))->toBeTrue();

    File::delete($databasePath);
});

it('defaults a blank sqlite database to the sqlite install database path', function () {
    $data = app(InstallController::class)->validateDbData([
        'driver' => 'sqlite',
    ]);

    expect($data)
        ->toMatchArray([
            'driver' => 'sqlite',
            'database' => ConnectionConfig::normalizeSqliteDatabasePath('database.sqlite'),
        ]);
});

it('defaults missing database ports to integers for server-backed drivers', function (string $driver, int $port) {
    $data = app(InstallController::class)->validateDbData([
        'driver' => $driver,
    ]);

    expect($data['port'])->toBe($port);
})->with([
    'mysql' => ['mysql', 3306],
    'mariadb' => ['mariadb', 3306],
    'pgsql' => ['pgsql', 5432],
]);

it('suffixes the table prefix with an underscore', function (?string $prefix, string $expected) {
    $data = app(InstallController::class)->validateDbData([
        'driver' => 'mysql',
        'prefix' => $prefix,
    ]);

    expect($data['prefix'])->toBe($expected);
})->with([
    'without underscore' => ['craft', 'craft_'],
    'with underscore' => ['cft_', 'cft_'],
    'empty' => [null, ''],
]);

it('normalizes sqlite install db config without server credentials', function () {
    $data = app(InstallController::class)->validateDbData([
        'driver' => 'sqlite',
        'database' => 'database/install.sqlite',
        'host' => '127.0.0.1',
        'port' => 3306,
        'username' => 'root',
        'password' => 'secret',
        'schema' => 'public',
    ]);

    expect($data)
        ->toMatchArray([
            'driver' => 'sqlite',
            'database' => ConnectionConfig::normalizeSqliteDatabasePath('database/install.sqlite'),
            'foreign_key_constraints' => true,
            'busy_timeout' => 5000,
            'journal_mode' => 'wal',
            'pragmas' => [
                'cache_size' => -20000,
                'mmap_size' => 2147483648,
                'temp_store' => 'MEMORY',
            ],
            'synchronous' => 'normal',
        ])
        ->and(array_key_exists('host', $data))->toBeFalse()
        ->and(array_key_exists('port', $data))->toBeFalse()
        ->and(array_key_exists('username', $data))->toBeFalse()
        ->and(array_key_exists('password', $data))->toBeFalse()
        ->and(array_key_exists('schema', $data))->toBeFalse();
});

it('can validate account', function (array $data, array $errors) {
    postJson(action([InstallController::class, 'validateAccount']), $data)
        ->assertJsonValidationErrors($errors);
})->with([
    [
        'data' => [],
        'errors' => ['email', 'username', 'password'],
    ],
    [
        'data' => [
            'email' => 'not-an-email',
            'username' => 'admin',
            'password' => 'asupersecretpassword',
        ],
        'errors' => ['email'],
    ],
    [
        'data' => [
            'email' => 'support@pixelandtonic.com',
            'username' => 'invalid username',
            'password' => 'asupersecretpassword',
        ],
        'errors' => ['username'],
    ],
    [
        'data' => [
            'email' => 'support@pixelandtonic.com',
            'username' => 'admin',
            'password' => 'short',
        ],
        'errors' => ['password'],
    ],
]);

test('username is not required when useEmailAsUsername is enabled', function () {
    Cms::config()->users->useEmailAsUsername();

    postJson(action([InstallController::class, 'validateAccount']), [])
        ->assertJsonValidationErrors([
            'email',
            'password',
        ]);
});

it('can validate site', function (array $data, array $errors) {
    postJson(action([InstallController::class, 'validateSite']), $data)
        ->when(
            empty($errors),
            fn (TestResponse $response) => $response->assertOk(),
            fn (TestResponse $response) => $response->assertJsonValidationErrors($errors),
        );
})->with([
    [
        'data' => [
            'name' => 'Craft',
            'baseUrl' => 'http://localhost',
            'language' => 'en',
        ],
        'errors' => [],
    ],
    [
        'data' => [],
        'errors' => ['name', 'language'],
    ],
    [
        'data' => [
            'name' => [],
            'baseUrl' => 'http://localhost',
            'language' => 'en',
        ],
        'errors' => ['name'],
    ],
    [
        'data' => [
            'name' => 'Craft',
            'baseUrl' => 'not-an-url',
            'language' => 'en',
        ],
        'errors' => ['baseUrl'],
    ],
    [
        'data' => [
            'name' => 'Craft',
            'baseUrl' => 'http://localhost',
            'language' => 'not-a-language',
        ],
        'errors' => ['language'],
    ],
    'valid timezone' => [
        'data' => [
            'name' => 'Craft',
            'baseUrl' => 'http://localhost',
            'language' => 'en',
            'timezone' => 'America/New_York',
        ],
        'errors' => [],
    ],
    'invalid timezone' => [
        'data' => [
            'name' => 'Craft',
            'baseUrl' => 'http://localhost',
            'language' => 'en',
            'timezone' => 'Not/A_Timezone',
        ],
        'errors' => ['timezone'],
    ],
]);

it('accepts environment variables for the timezone and baseUrl when validating site', function () {
    putenv('INSTALL_TIMEZONE=America/New_York');
    putenv('INSTALL_BASE_URL=https://example.test');

    postJson(action([InstallController::class, 'validateSite']), [
        'name' => 'Craft',
        'baseUrl' => '$INSTALL_BASE_URL',
        'language' => 'en',
        'timezone' => '$INSTALL_TIMEZONE',
    ])->assertOk();
});

it('validates resolved environment variable timezone values when validating site', function () {
    putenv('INSTALL_TIMEZONE=super-secret-not-a-timezone');

    $response = postJson(action([InstallController::class, 'validateSite']), [
        'name' => 'Craft',
        'baseUrl' => 'http://localhost',
        'language' => 'en',
        'timezone' => '$INSTALL_TIMEZONE',
    ])->assertJsonValidationErrors('timezone');

    $response->assertDontSee('super-secret-not-a-timezone');
});

it('validates resolved environment variable baseUrl values when validating site', function () {
    putenv('INSTALL_BASE_URL=not-an-url');

    postJson(action([InstallController::class, 'validateSite']), [
        'name' => 'Craft',
        'baseUrl' => '$INSTALL_BASE_URL',
        'language' => 'en',
    ])->assertJsonValidationErrors('baseUrl');
});

test('Laravel migration installer can recreate the sessions table', function () {
    expect(Schema::hasTable('sessions'))->toBeTrue();

    Schema::drop('sessions');

    expect(Schema::hasTable('sessions'))->toBeFalse();

    app(LaravelMigrations::class)->ensureSessionsTable();

    expect(Schema::hasTable('sessions'))->toBeTrue();
});
