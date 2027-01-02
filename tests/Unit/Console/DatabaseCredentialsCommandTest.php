<?php

declare(strict_types=1);

use CraftCms\Cms\Database\ConnectionConfig;
use Dotenv\Dotenv;
use Illuminate\Database\Connectors\ConnectorInterface;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->basePath = storage_path('runtime/setup-db-creds-'.uniqid());
    $this->envPath = "$this->basePath/.env";
    $this->originalEnvironmentPath = app()->environmentPath();
    $this->originalDefaultConnection = config('database.default');
    $this->originalConnections = config('database.connections');

    File::ensureDirectoryExists($this->basePath);
    app()->useEnvironmentPath($this->basePath);
});

afterEach(function (): void {
    DB::setDefaultConnection($this->originalDefaultConnection);
    config()->set('database.default', $this->originalDefaultConnection);
    config()->set('database.connections', $this->originalConnections);
    app()->forgetInstance('db.connector.pgsql');
    DB::purge('pgsql');
    DB::purge('sqlite');
    DB::purge('db2');
    unset($_SERVER['DB_URL']);
    app()->useEnvironmentPath($this->originalEnvironmentPath);
    File::deleteDirectory($this->basePath);
});

it('stores sqlite credentials without server environment variables', function (): void {
    $databasePath = "$this->basePath/craft.sqlite";
    $normalizedDatabasePath = ConnectionConfig::normalizeSqliteDatabasePath($databasePath);
    $envDatabasePath = addslashes($normalizedDatabasePath);

    File::put($this->envPath, implode(PHP_EOL, [
        'DB_CONNECTION=mysql',
        'DB_HOST=127.0.0.1',
        'DB_PORT=3306',
        'DB_DATABASE=old_database',
        'DB_USERNAME=root',
        'DB_PASSWORD=secret',
        'DB_SCHEMA=public',
    ]));

    $this->artisan('craft:setup:db-creds', [
        '--driver' => 'sqlite',
        '--database' => $databasePath,
        '--prefix' => '',
        '--no-interaction' => true,
    ])->assertExitCode(0);

    expect(File::isFile($databasePath))->toBeTrue()
        ->and(File::get($this->envPath))
        ->toContain('DB_CONNECTION=sqlite')
        ->toContain(sprintf('DB_DATABASE="%s"', $envDatabasePath))
        ->toContain('DB_FOREIGN_KEYS=true')
        ->not->toContain('DB_HOST=')
        ->not->toContain('DB_PORT=')
        ->not->toContain('DB_USERNAME=')
        ->not->toContain('DB_PASSWORD=')
        ->not->toContain('DB_SCHEMA=');
});

it('stores a DB_URL that parses back to the given credentials, with the prefix and schema beside it', function (array $options, array $expectedUrlConfig, array $expectedEnv): void {
    $_SERVER['DB_URL'] = 'mysql://root:secret@127.0.0.1:3306/old_database';
    File::put($this->envPath, "DB_URL={$_SERVER['DB_URL']}".PHP_EOL.'DB_PREFIX=old_'.PHP_EOL);

    app()->instance('db.connector.pgsql', new class implements ConnectorInterface
    {
        public function connect(array $config): PDO
        {
            return new PDO('sqlite::memory:');
        }
    });

    $withBasePath = fn (mixed $value) => is_string($value) && str_contains($value, '{basePath}')
        ? str_replace(['{basePath}', '/'], [$this->basePath, DIRECTORY_SEPARATOR], $value)
        : $value;
    $options = array_map($withBasePath, $options);

    $this->artisan('craft:setup:db-creds', [
        ...$options,
        '--no-interaction' => true,
    ])->assertExitCode(0);

    $env = Dotenv::parse(File::get($this->envPath));
    $expectedUrlConfig = array_map($withBasePath, $expectedUrlConfig);

    expect((new ConfigurationUrlParser)->parseConfiguration($env['DB_URL']))->toBe($expectedUrlConfig)
        ->and(array_diff_key($env, ['DB_URL' => true]))->toBe($expectedEnv);
})->with([
    'pgsql' => [
        [
            '--driver' => 'pgsql',
            '--host' => 'db.example.com',
            '--port' => '5433',
            '--username' => 'craft user@example',
            '--password' => 'p@ss/w:rd #1?%41+',
            '--database' => 'craft db#1?%41',
            '--schema' => 'craft_schema',
            '--prefix' => 'craft_',
        ],
        [
            'driver' => 'pgsql',
            'database' => 'craft db#1?%41',
            'host' => 'db.example.com',
            'port' => 5433,
            'username' => 'craft user@example',
            'password' => 'p@ss/w:rd #1?%41+',
        ],
        ['DB_PREFIX' => 'craft_', 'DB_SCHEMA' => 'craft_schema'],
    ],
    'sqlite' => [
        [
            '--driver' => 'sqlite',
            '--database' => '{basePath}/my db #1 %41.sqlite',
            '--prefix' => '',
        ],
        [
            'driver' => 'sqlite',
            'database' => '{basePath}/my db #1 %41.sqlite',
        ],
        ['DB_PREFIX' => ''],
    ],
]);
