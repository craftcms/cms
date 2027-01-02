<?php

declare(strict_types=1);

use CraftCms\Cms\Database\ConnectionConfig;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\BulkOp\BulkOps;
use CraftCms\Cms\Support\File;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

it('normalizes file-backed sqlite connection config for production use', function (): void {
    $config = ConnectionConfig::normalize([
        'driver' => 'sqlite',
        'database' => 'database/craft.sqlite',
        'host' => '127.0.0.1',
        'port' => 3306,
        'username' => 'root',
        'password' => 'secret',
        'schema' => 'public',
    ]);

    expect($config)
        ->toMatchArray([
            'driver' => 'sqlite',
            'database' => ConnectionConfig::normalizeSqliteDatabasePath('database/craft.sqlite'),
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
        ->and(array_key_exists('host', $config))->toBeFalse()
        ->and(array_key_exists('port', $config))->toBeFalse()
        ->and(array_key_exists('username', $config))->toBeFalse()
        ->and(array_key_exists('password', $config))->toBeFalse()
        ->and(array_key_exists('schema', $config))->toBeFalse();
});

it('preserves custom sqlite runtime pragmas', function (): void {
    $config = ConnectionConfig::normalize([
        'driver' => 'sqlite',
        'database' => 'database/craft.sqlite',
        'pragmas' => [
            'cache_size' => -10000,
            'temp_store' => 'FILE',
        ],
        'synchronous' => 'full',
    ]);

    expect($config)
        ->toMatchArray([
            'busy_timeout' => 5000,
            'journal_mode' => 'wal',
            'pragmas' => [
                'cache_size' => -10000,
                'mmap_size' => 2147483648,
                'temp_store' => 'FILE',
            ],
            'synchronous' => 'full',
        ]);
});

it('leaves in-memory sqlite connections without file-backed pragmas', function (): void {
    expect(ConnectionConfig::normalize([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]))->toMatchArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
        'foreign_key_constraints' => true,
    ])->not->toHaveKeys(['busy_timeout', 'journal_mode', 'pragmas', 'synchronous']);

    expect(ConnectionConfig::normalize([
        'driver' => 'sqlite',
        'database' => 'file:craft?mode=memory&cache=shared',
    ]))->toMatchArray([
        'driver' => 'sqlite',
        'database' => 'file:craft?mode=memory&cache=shared',
        'foreign_key_constraints' => true,
    ])->not->toHaveKeys(['busy_timeout', 'journal_mode', 'pragmas', 'synchronous']);
});

it('normalizes relative sqlite database paths from the project base path', function (): void {
    expect(ConnectionConfig::normalizeSqliteDatabasePath('database.sqlite'))
        ->toBe(base_path('database.sqlite'));
});

it('preserves absolute sqlite database paths', function (string $path): void {
    expect(ConnectionConfig::normalizeSqliteDatabasePath($path))->toBe(File::normalizePath($path));
})->with([
    'unix path' => ['/foo/database.sqlite'],
    'windows drive path' => ['C:\foo\database.sqlite'],
    'lowercase windows drive path' => ['c:\foo\database.sqlite'],
    'windows unc path' => ['\\\\server\\share\\database.sqlite'],
]);

it('builds sqlite requirement checker dsn values from the connection config', function (): void {
    config()->set('database.connections.sqlite_dsn_test', [
        'driver' => 'sqlite',
        'database' => base_path('database/craft.sqlite'),
    ]);

    $connection = DB::connection('sqlite_dsn_test');

    expect(ConnectionConfig::dsn($connection))->toBe('sqlite:'.ConnectionConfig::normalizeSqliteDatabasePath('database/craft.sqlite'));

    DB::purge('sqlite_dsn_test');
});

it('builds requirement checker dsn values from read/write connection config', function (): void {
    config()->set('database.connections.pgsql_dsn_test', [
        'driver' => 'pgsql',
        'read' => ['host' => ['10.0.0.2', '10.0.0.3'], 'port' => 5434],
        'write' => ['host' => ['10.0.0.1'], 'port' => 5433],
        'database' => 'craft',
        'username' => 'craft',
        'password' => 'secret',
    ]);

    $connection = DB::connection('pgsql_dsn_test');

    expect(ConnectionConfig::dsn($connection))->toBe('pgsql:host=10.0.0.1;port=5433;dbname=craft;user=craft;password=secret');

    DB::purge('pgsql_dsn_test');
});

it('builds requirement checker dsn values with the PDO MySQL driver for MariaDB connections', function (): void {
    config()->set('database.connections.mariadb_dsn_test', [
        'driver' => 'mariadb',
        'host' => '10.0.0.1',
        'port' => 3307,
        'database' => 'craft',
        'username' => 'craft',
        'password' => 'secret',
    ]);

    $connection = DB::connection('mariadb_dsn_test');

    expect(ConnectionConfig::dsn($connection))->toBe('mysql:host=10.0.0.1;port=3307;dbname=craft;user=craft;password=secret');

    DB::purge('mariadb_dsn_test');
});

it('uses the current sqlite connection for bulk operations after boot', function (bool $explicitConnection): void {
    $original = DB::getDefaultConnection();
    config()->set('database.connections.bulk_ops_after_boot', ['driver' => 'sqlite', 'database' => ':memory:']);
    $connection = DB::connection('bulk_ops_after_boot');
    $connection->getSchemaBuilder()->create(Table::BULKOPEVENTS, function (Blueprint $table): void {
        $table->string('key');
        $table->string('senderClass');
        $table->string('eventName');
    });
    $connection->getSchemaBuilder()->create(Table::ELEMENTS_BULKOPS, function (Blueprint $table): void {
        $table->string('key');
    });

    try {
        if ($explicitConnection) {
            config()->set('database.bulk_ops_connection', 'bulk_ops_after_boot');
        } else {
            DB::setDefaultConnection('bulk_ops_after_boot');
        }

        $replayed = 0;
        $bulkOps = app(BulkOps::class);
        $bulkOps->defer(stdClass::class, function () use (&$replayed): void {
            $replayed++;
        });
        $bulkOps->ensure(fn () => event(new stdClass));

        expect($replayed)->toBe(1)
            ->and($connection->table(Table::BULKOPEVENTS)->count())->toBe(0);
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('bulk_ops_after_boot');
    }
})->with(['default connection switched' => false, 'explicit bulk ops connection' => true]);
