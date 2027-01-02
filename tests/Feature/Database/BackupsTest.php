<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\BackupCommands\PostgresBackupCommand;
use CraftCms\Cms\Database\Backups;
use CraftCms\Cms\Database\Events\BackupCreated;
use CraftCms\Cms\Database\Events\BackupCreating;
use CraftCms\Cms\Database\Events\BackupRestored;
use CraftCms\Cms\Database\Events\BackupRestoring;
use CraftCms\Cms\Database\Exceptions\CommandFailedException;
use CraftCms\Cms\Database\TrigramExtension;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Pdo\Mysql;

beforeEach(function (): void {
    Cms::config()->backups->command = null;
    Cms::config()->backups->restoreCommand = null;
    Cms::config()->backups->commandFormat = null;
    Cms::config()->backups->max = false;

    $this->tempDir = storage_path('runtime/backups-test-'.uniqid('', true));
    File::ensureDirectoryExists($this->tempDir);
})
    // These tests rely on POSIX shell semantics (single-quote escapeshellarg, inline `php -r`,
    // and bash-isms like `set -e` / `{ ... } > file`) which don't work under cmd.exe.
    ->skipOnWindows();

afterEach(function (): void {
    File::deleteDirectory($this->tempDir);
});

function backupsTestPhpCommand(string $script, array $args = []): string
{
    $command = escapeshellarg(PHP_BINARY).' -n -r '.escapeshellarg($script);

    foreach ($args as $arg) {
        $command .= ' '.$arg;
    }

    return $command;
}

function backupsTestMysqlConnection(array $overrides = []): MySqlConnection
{
    $config = array_merge([
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'port' => '3306',
        'database' => 'craft_test',
        'username' => 'root',
        'password' => 'secret',
        'charset' => 'utf8mb4',
        'prefix' => 'craft_',
    ], $overrides);

    return new MySqlConnection(
        pdo: new PDO('sqlite::memory:'),
        database: $config['database'],
        tablePrefix: $config['prefix'],
        config: $config,
    );
}

function backupsTestPgsqlConnection(array $overrides = []): PostgresConnection
{
    $config = array_merge([
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'port' => '5432',
        'database' => 'craft_test',
        'username' => 'postgres',
        'password' => 'secret',
        'schema' => 'public',
        'prefix' => 'craft_',
    ], $overrides);

    return new PostgresConnection(
        pdo: new PDO('sqlite::memory:'),
        database: $config['database'],
        tablePrefix: $config['prefix'],
        config: $config,
    );
}

function backupsTestSqliteConnection(string $databasePath, array $overrides = []): SQLiteConnection
{
    $config = array_merge([
        'driver' => 'sqlite',
        'database' => $databasePath,
        'prefix' => 'craft_',
    ], $overrides);

    File::ensureDirectoryExists(dirname($databasePath));
    File::delete($databasePath);
    File::put($databasePath, '');

    return new SQLiteConnection(
        pdo: new PDO("sqlite:$databasePath"),
        database: $config['database'],
        tablePrefix: $config['prefix'],
        config: $config,
    );
}

it('runs configured backup command and dispatches backup events', function (): void {
    $beforeEvent = null;
    $afterEvent = null;

    Event::listen(BackupCreating::class, function (BackupCreating $event) use (&$beforeEvent): void {
        $beforeEvent = $event;
    });

    Event::listen(BackupCreated::class, function (BackupCreated $event) use (&$afterEvent): void {
        $afterEvent = $event;
    });

    Cms::config()->backups->command = backupsTestPhpCommand(
        script: 'file_put_contents($argv[1], "backup-ok");',
        args: ['{file}'],
    );

    $backupPath = $this->tempDir.'/configured-backup.sql';
    app(Backups::class)->backupTo($backupPath);

    expect(is_file($backupPath))->toBeTrue();
    expect(file_get_contents($backupPath))->toBe('backup-ok');
    expect($beforeEvent?->file)->toBe($backupPath);
    expect($beforeEvent?->ignoreTables)->toBeArray();
    expect($afterEvent?->file)->toBe($backupPath);
});

it('returns a generated backup path and writes the backup file', function (): void {
    Cms::config()->backups->command = backupsTestPhpCommand(
        script: 'file_put_contents($argv[1], "generated-backup");',
        args: ['{file}'],
    );

    $backupPath = app(Backups::class)->backup();

    expect($backupPath)->toEndWith('.sql');
    expect(is_file($backupPath))->toBeTrue();
    expect(file_get_contents($backupPath))->toBe('generated-backup');

    File::delete($backupPath);
});

it('increments generated backup path names when a collision exists', function (): void {
    $this->freezeTime();

    $backups = app(Backups::class);

    $firstPath = $backups->getBackupFilePath();
    file_put_contents($firstPath, 'existing');

    $nextPath = $backups->getBackupFilePath();

    expect($nextPath)->not->toBe($firstPath);
    expect($nextPath)->toEndWith('--1.sql');

    File::delete($firstPath);
});

it('increments generated backup path names when a zipped backup has the name', function (): void {
    $this->freezeTime();

    $backups = app(Backups::class);

    $firstPath = $backups->getBackupFilePath();
    file_put_contents($backups->zipPath($firstPath), 'existing');

    $nextPath = $backups->getBackupFilePath();

    expect($nextPath)->toEndWith('--1.sql');

    File::delete($backups->zipPath($firstPath));
});

it('throws when backups are disabled in config', function (): void {
    Cms::config()->backups->command = false;

    expect(fn () => app(Backups::class)->backupTo($this->tempDir.'/disabled.sql'))
        ->toThrow(RuntimeException::class, 'backup command is false');
});

it('runs configured restore command and dispatches restore events', function (): void {
    $beforeEvent = null;
    $afterEvent = null;

    Event::listen(BackupRestoring::class, function (BackupRestoring $event) use (&$beforeEvent): void {
        $beforeEvent = $event;
    });

    Event::listen(BackupRestored::class, function (BackupRestored $event) use (&$afterEvent): void {
        $afterEvent = $event;
    });

    $sourcePath = $this->tempDir.'/source.sql';
    $targetPath = $this->tempDir.'/restore-result.txt';
    file_put_contents($sourcePath, 'restore-me');

    Cms::config()->backups->restoreCommand = backupsTestPhpCommand(
        script: 'file_put_contents($argv[2], file_get_contents($argv[1]));',
        args: ['{file}', escapeshellarg($targetPath)],
    );

    app(Backups::class)->restore($sourcePath);

    expect(is_file($targetPath))->toBeTrue();
    expect(file_get_contents($targetPath))->toBe('restore-me');
    expect($beforeEvent?->file)->toBe($sourcePath);
    expect($afterEvent?->file)->toBe($sourcePath);
});

it('only substitutes a PostgreSQL schema in custom backup and restore commands', function (string $driver, array $config, string $expected): void {
    $connection = match ($driver) {
        'mysql' => backupsTestMysqlConnection($config),
        'sqlite' => backupsTestSqliteConnection($this->tempDir.'/source.sqlite', $config),
        'pgsql' => backupsTestPgsqlConnection($config),
    };

    $command = backupsTestPhpCommand(
        script: 'file_put_contents($argv[1], $argv[2]."\n", FILE_APPEND);',
        args: ["'{file}'", "'{schema}'"],
    );
    Cms::config()->backups->command = $command;
    Cms::config()->backups->restoreCommand = $command;

    $file = $this->tempDir.'/schema-token.txt';
    $backups = app(Backups::class);
    $backups->backupTo($file, $connection);
    $backups->restore($file, $connection);

    expect(file($file, FILE_IGNORE_NEW_LINES))->toBe([$expected, $expected]);
})->with([
    'MySQL without a schema' => ['mysql', [], ''],
    'SQLite with a schema setting' => ['sqlite', ['schema' => 'unused'], ''],
    'PostgreSQL with the default schema' => ['pgsql', ['schema' => null], 'public'],
    'PostgreSQL with a configured schema' => ['pgsql', ['schema' => 'site_content'], 'site_content'],
]);

it('throws when restore is disabled in config', function (): void {
    Cms::config()->backups->restoreCommand = false;

    expect(fn () => app(Backups::class)->restore($this->tempDir.'/disabled.sql'))
        ->toThrow(RuntimeException::class, 'restore command is false');
});

it('throws a command failed exception when backup shell command fails', function (): void {
    Cms::config()->backups->command = backupsTestPhpCommand(
        script: 'fwrite(STDERR, "backup-failed"); exit(17);',
    );

    $backupPath = $this->tempDir.'/failure.sql';

    try {
        app(Backups::class)->backupTo($backupPath);
        $this->fail('Expected backupTo() to throw CommandFailedException.');
    } catch (CommandFailedException $e) {
        expect($e->exitCode)->not->toBe(0);
        expect($e->error)->toContain('backup-failed');
    }
});

it('redacts the PostgreSQL password when a backup command fails', function (string $backupCommand, string $password, array $secrets): void {
    Cms::config()->backups->command = $backupCommand.' '.backupsTestPhpCommand('exit(1);');

    try {
        app(Backups::class)->backupTo(
            $this->tempDir.'/failure.sql',
            backupsTestPgsqlConnection(['password' => $password]),
        );
        $this->fail('Expected backupTo() to throw CommandFailedException.');
    } catch (CommandFailedException $e) {
        expect($e->command)->toContain('PGPASSWORD=');

        foreach ($secrets as $secret) {
            expect($e->command)->not->toContain($secret)
                ->and($e->getMessage())->not->toContain($secret);
        }
    }
})->with([
    'single quotes, password with a space' => ["PGPASSWORD='{password}'", 'hunter2 secret', ['hunter2', 'secret']],
    'single quotes, password with a single quote' => ["PGPASSWORD='{password}'", "before'after-secret", ['before', 'after-secret']],
    'double quotes, password with a space' => ['PGPASSWORD="{password}"', 'hunter2 secret', ['hunter2', 'secret']],
    'no quotes' => ['PGPASSWORD={password}', 'hunter2-secret', ['hunter2-secret']],
]);

it('uses mysql default command generation for closure commands and respects event-mutated ignore tables', function (): void {
    $capturedDefaultCommand = null;
    $connection = backupsTestMysqlConnection();

    Event::listen(BackupCreating::class, function (BackupCreating $event): void {
        $event->ignoreTables = ['cache'];
    });

    Cms::config()->backups->command = function (string $command) use (&$capturedDefaultCommand): string {
        $capturedDefaultCommand = $command;

        return backupsTestPhpCommand(
            script: 'file_put_contents($argv[1], "closure-backup");',
            args: ['{file}'],
        );
    };

    $backupPath = $this->tempDir.'/mysql-closure.sql';
    app(Backups::class)->backupTo(
        filePath: $backupPath,
        connection: $connection,
        ignoreTables: ['sessions'],
    );

    expect(is_file($backupPath))->toBeTrue();
    expect(file_get_contents($backupPath))->toBe('closure-backup');
    expect($capturedDefaultCommand)->toContain("--ignore-table='craft_test.craft_cache'");
    expect($capturedDefaultCommand)->not->toContain("--ignore-table='craft_test.craft_sessions'");
});

it('uses postgres backup file extensions based on backup format', function (): void {
    $connection = backupsTestPgsqlConnection();
    Cms::config()->backups->commandFormat = 'custom';

    $defaultFormatPath = app(Backups::class)->getBackupFilePath(connection: $connection);
    $overrideFormatPath = app(Backups::class)->getBackupFilePath(connection: $connection, backupFormat: 'tar');

    expect($defaultFormatPath)->toEndWith('.dump');
    expect($overrideFormatPath)->toEndWith('.tar');
});

it('uses postgres default restore command variants for closure commands', function (): void {
    $capturedPlainCommand = null;
    $capturedCustomFormatCommand = null;
    $connection = backupsTestPgsqlConnection();
    $backupPath = $this->tempDir.'/postgres-restore.dump';
    file_put_contents($backupPath, 'placeholder');

    Cms::config()->backups->restoreCommand = function (string $command) use (&$capturedPlainCommand): string {
        $capturedPlainCommand = $command;

        return backupsTestPhpCommand('exit(0);');
    };

    app(Backups::class)->restore(
        filePath: $backupPath,
        connection: $connection,
        restoreFormat: 'plain',
    );

    Cms::config()->backups->restoreCommand = function (string $command) use (&$capturedCustomFormatCommand): string {
        $capturedCustomFormatCommand = $command;

        return backupsTestPhpCommand('exit(0);');
    };

    app(Backups::class)->restore(
        filePath: $backupPath,
        connection: $connection,
        restoreFormat: 'custom',
    );

    expect($capturedPlainCommand)->toMatch('/^(?:\'[^\']*psql(?:\\.exe)?\'|psql(?:\\.exe)?)\\s/');
    expect($capturedCustomFormatCommand)->toMatch('/^(?:\'[^\']*pg_restore(?:\\.exe)?\'|pg_restore(?:\\.exe)?)\\s/');
    expect($capturedCustomFormatCommand)->toContain('--single-transaction');
});

it('uses sqlite default backup command generation for closure commands', function (): void {
    $capturedDefaultCommand = null;
    $connection = backupsTestSqliteConnection($this->tempDir.'/sqlite-closure.sqlite');
    $connection->statement('create table craft_cache (id integer primary key, value text)');
    $connection->statement('create table craft_entries (id integer primary key, title text)');

    Cms::config()->backups->command = function (string $command) use (&$capturedDefaultCommand): string {
        $capturedDefaultCommand = $command;

        return backupsTestPhpCommand(
            script: 'file_put_contents($argv[1], "sqlite-closure-backup");',
            args: ['{file}'],
        );
    };

    $backupPath = $this->tempDir.'/sqlite-closure.sql';
    app(Backups::class)->backupTo(
        filePath: $backupPath,
        connection: $connection,
        ignoreTables: ['cache'],
    );

    expect(is_file($backupPath))->toBeTrue();
    expect(file_get_contents($backupPath))->toBe('sqlite-closure-backup');
    expect($capturedDefaultCommand)->toContain('sqlite3');
    expect($capturedDefaultCommand)->toContain('.schema --nosys');
    expect($capturedDefaultCommand)->toContain('.dump --data-only --nosys');
    expect($capturedDefaultCommand)->toContain('"craft\\\\_entries"');
    expect($capturedDefaultCommand)->not->toContain('craft\\\\_cache');
});

it('creates sqlite backups without data from ignored tables', function (): void {
    $connection = backupsTestSqliteConnection($this->tempDir.'/sqlite-ignore.sqlite');
    $connection->statement('create table craft_cache (id integer primary key, value text)');
    $connection->statement('create table craft_entries (id integer primary key, title text)');
    $connection->insert('insert into craft_cache (value) values (?)', ['cached']);
    $connection->insert('insert into craft_entries (title) values (?)', ['Backed up']);

    $backupPath = $this->tempDir.'/sqlite-ignore.sql';
    app(Backups::class)->backupTo(
        filePath: $backupPath,
        connection: $connection,
        ignoreTables: ['cache'],
    );

    $sql = file_get_contents($backupPath);

    expect($sql)->toContain('CREATE TABLE craft_cache');
    expect($sql)->toContain('CREATE TABLE craft_entries');
    expect($sql)->toContain('INSERT INTO craft_entries');
    expect($sql)->not->toContain('INSERT INTO craft_cache');
});

it('includes data from every table in sqlite backups of databases with many tables', function (): void {
    $connection = backupsTestSqliteConnection($this->tempDir.'/sqlite-many-tables.sqlite');
    $tables = array_map(fn (int $i) => sprintf('craft_table%02d', $i), range(1, 60));

    foreach ($tables as $table) {
        $connection->statement("create table $table (id integer primary key)");
        $connection->insert("insert into $table (id) values (1)");
    }

    $backupPath = $this->tempDir.'/sqlite-many-tables.sql';
    app(Backups::class)->backupTo($backupPath, $connection);

    preg_match_all('/^INSERT INTO "?(\w+)/m', file_get_contents($backupPath), $matches);

    expect(array_values(array_unique($matches[1])))->toEqualCanonicalizing($tables);
});

it('restores sqlite backups of tables whose names match each other as LIKE patterns', function (): void {
    $source = backupsTestSqliteConnection($this->tempDir.'/sqlite-like-source.sqlite');
    $source->statement('create table craft_foo_bar (id integer primary key)');
    $source->statement('create table craft_fooXbar (id integer primary key)');
    $source->insert('insert into craft_foo_bar (id) values (1)');
    $source->insert('insert into craft_fooXbar (id) values (2)');

    $backupPath = $this->tempDir.'/sqlite-like.sql';
    app(Backups::class)->backupTo($backupPath, $source);

    $target = backupsTestSqliteConnection($this->tempDir.'/sqlite-like-target.sqlite');
    app(Backups::class)->restore($backupPath, $target);

    expect(collect($target->select('select id from craft_foo_bar'))->pluck('id')->all())->toBe([1]);
    expect(collect($target->select('select id from craft_fooXbar'))->pluck('id')->all())->toBe([2]);
});

it('restores sqlite backups into a file-backed database', function (): void {
    $source = backupsTestSqliteConnection($this->tempDir.'/sqlite-source.sqlite');
    $source->statement('create table craft_cache (id integer primary key, value text)');
    $source->statement('create table craft_entries (id integer primary key, title text)');
    $source->insert('insert into craft_cache (value) values (?)', ['cached']);
    $source->insert('insert into craft_entries (title) values (?)', ['Restored']);

    $backupPath = $this->tempDir.'/sqlite-restore.sql';
    app(Backups::class)->backupTo(
        filePath: $backupPath,
        connection: $source,
        ignoreTables: ['cache'],
    );

    $target = backupsTestSqliteConnection($this->tempDir.'/sqlite-target.sqlite');
    $target->statement('create table craft_entries (id integer primary key, title text)');
    $target->insert('insert into craft_entries (title) values (?)', ['Stale']);

    app(Backups::class)->restore($backupPath, $target);

    expect(collect($target->select('select title from craft_entries'))->pluck('title')->all())->toBe(['Restored']);
    expect((int) $target->selectOne('select count(*) as count from craft_cache')->count)->toBe(0);
});

it('rejects sqlite in-memory databases', function (): void {
    $connection = backupsTestSqliteConnection($this->tempDir.'/unused.sqlite', [
        'database' => ':memory:',
    ]);
    $backupPath = $this->tempDir.'/memory.sql';
    file_put_contents($backupPath, '');

    expect(fn () => app(Backups::class)->backupTo($backupPath, $connection))
        ->toThrow(RuntimeException::class, 'file-backed database connection');
    expect(fn () => app(Backups::class)->restore($backupPath, $connection))
        ->toThrow(RuntimeException::class, 'file-backed database connection');
});

it('writes the connection’s SSL options to the mysql defaults file', function (): void {
    $connection = backupsTestMysqlConnection([
        'options' => [
            Mysql::ATTR_SSL_CA => '/etc/ssl/ca.pem',
            Mysql::ATTR_SSL_CERT => '/etc/ssl/cert.pem',
            Mysql::ATTR_SSL_KEY => '/etc/ssl/key.pem',
        ],
    ]);

    $path = new ReflectionMethod(Backups::class, 'createMysqlDefaultsFile')
        ->invoke(app(Backups::class), $connection, 'mysqldump');

    try {
        expect(file($path, FILE_IGNORE_NEW_LINES))->toContain(
            'ssl_ca=/etc/ssl/ca.pem',
            'ssl_cert=/etc/ssl/cert.pem',
            'ssl_key=/etc/ssl/key.pem',
        );
    } finally {
        File::delete($path);
    }
});

it('carries over SSL/TLS options from the mysql option file chain', function (array $expected, string $output): void {
    expect(new ReflectionMethod(Backups::class, 'sslDirectivesFromPrintDefaults')->invoke(app(Backups::class), $output))
        ->toBe($expected);
})->with(function (): array {
    $header = 'mysqldump would have been started with the following arguments:'.PHP_EOL;

    return [
        'empty' => [[], ''],
        'header only' => [[], $header],
        'no ssl options' => [[], $header.'--host=localhost --user=root --password=***** --quick'],
        'basic' => [
            ['ssl-ca=/etc/ssl/ca.pem', 'ssl-cert=/etc/ssl/cert.pem', 'ssl-key=/etc/ssl/key.pem'],
            $header.'--host=db --ssl-ca=/etc/ssl/ca.pem --ssl-cert=/etc/ssl/cert.pem --ssl-key=/etc/ssl/key.pem --quick',
        ],
        'flags and prefixes' => [
            ['skip-ssl', 'disable-ssl-verify-server-cert', 'loose-ssl-mode=REQUIRED', 'ssl=0'],
            $header.'--skip-ssl --disable-ssl-verify-server-cert --loose-ssl-mode=REQUIRED --ssl=0',
        ],
        'verification and tls' => [
            ['skip-ssl=true', 'ssl-verify-server-cert=0', 'tls-version=TLSv1.2,TLSv1.3'],
            $header.'--skip-ssl=true --ssl-verify-server-cert=0 --tls-version=TLSv1.2,TLSv1.3',
        ],
        'underscores' => [['ssl-ca=/etc/ssl/ca.pem'], $header.'--ssl_ca=/etc/ssl/ca.pem'],
        'spaces in values' => [
            ['ssl-ca=/path/with spaces/ca.pem', 'ssl-key=/other path/key.pem'],
            $header.'--ssl-ca=/path/with spaces/ca.pem --quick --ssl-key=/other path/key.pem',
        ],
        'windows paths' => [['ssl-ca=C:\\\\Program Files\\\\MySQL\\\\ca.pem'], $header.'--ssl-ca=C:\\Program Files\\MySQL\\ca.pem'],
        'quoted values' => [['ssl-cipher=AES256-SHA'], $header.'--ssl-cipher="AES256-SHA"'],
        'redacted values' => [[], $header.'--ssl-key=*****'],
        'not ssl' => [[], $header.'--sslx=1 --skip-sslx --tlsfoo=bar'],
    ];
});

it('installs pg_trgm before restoring PostgreSQL backups', function (): void {
    // pg_restore’s --schema option leaves pg_trgm out of the restore, and the search index’s trigram index needs it.
    // The test transaction rolls this back.
    DB::statement('DROP EXTENSION IF EXISTS pg_trgm CASCADE');
    expect(TrigramExtension::schema(DB::connection()))->toBeNull();

    // A no-op restore command, so only the extension handling touches the database
    Cms::config()->backups->restoreCommand = backupsTestPhpCommand('exit(0);');
    app(Backups::class)->restore($this->tempDir.'/nonexistent.dump');

    expect(TrigramExtension::schema(DB::connection()))->not->toBeNull();
})->skip(fn () => ! DB::isPgsql(), 'PostgreSQL only');

it('leaves the connection usable when it’s lost while installing pg_trgm before a restore', function (): void {
    // A connection outside the test transaction, so installing pg_trgm commits a real transaction
    $connection = DB::build([...DB::connection()->getConfig(), 'name' => 'backups_test_restore']);
    $pid = $connection->scalar('SELECT pg_backend_pid()');

    Event::listen(TransactionCommitting::class, function (TransactionCommitting $event) use ($connection, $pid): void {
        if ($event->connection === $connection) {
            DB::scalar('SELECT pg_terminate_backend(?, 5000)', [$pid]);
        }
    });

    try {
        expect(fn () => app(Backups::class)->restore($this->tempDir.'/nonexistent.dump', $connection))
            ->toThrow(PDOException::class);

        // The connection isn’t left in a transaction, so it can reconnect
        expect($connection->transactionLevel())->toBe(0)
            ->and($connection->scalar('SELECT 1'))->toBe(1);
    } finally {
        DB::purge('backups_test_restore');
    }
})->skip(fn () => ! DB::isPgsql() || (int) DB::getServerVersion() < 14, 'PostgreSQL 14+ only');

it('includes pg_trgm in PostgreSQL backups when it’s installed', function (): void {
    $commands = [];
    Cms::config()->backups->command = function (string $command) use (&$commands): string {
        $commands[] = $command;

        return backupsTestPhpCommand('exit(0);');
    };

    DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
    app(Backups::class)->backupTo($this->tempDir.'/with-trgm.sql');

    DB::statement('DROP EXTENSION pg_trgm CASCADE');
    app(Backups::class)->backupTo($this->tempDir.'/without-trgm.sql');

    expect($commands[0])->toContain("--extension='pg_trgm'")
        ->and($commands[1])->not->toContain('--extension');
})->skip(fn () => ! DB::isPgsql() || (int) DB::getServerVersion() < 14, 'PostgreSQL 14+ only');

function backupsTestPgsqlSchemaConnection(): PostgresConnection
{
    $schema = 'backups_test_'.bin2hex(random_bytes(4));
    $connection = DB::build([...DB::connection()->getConfig(), 'name' => 'backups_test_schema', 'prefix' => '', 'schema' => $schema, 'search_path' => $schema]);
    $connection->statement("CREATE SCHEMA $schema");
    $connection->statement('CREATE TABLE items (id int PRIMARY KEY, name text)');
    $connection->insert("INSERT INTO items VALUES (1, 'Backed up')");

    return $connection;
}

function backupsTestDropPgsqlSchema(PostgresConnection $connection): void
{
    $connection->statement('DROP SCHEMA IF EXISTS '.$connection->getConfig('schema').' CASCADE');
    DB::purge('backups_test_schema');
}

it('rolls back plain-format PostgreSQL restores when a statement fails', function (): void {
    $connection = backupsTestPgsqlSchemaConnection();

    try {
        $backupPath = $this->tempDir.'/plain.sql';
        app(Backups::class)->backupTo($backupPath, $connection);

        $connection->update("UPDATE items SET name = 'Changed'");
        $connection->statement('CREATE VIEW item_names AS SELECT name FROM items');

        expect(fn () => app(Backups::class)->restore($backupPath, $connection))
            ->toThrow(CommandFailedException::class, 'cannot drop table');

        expect($connection->table('items')->pluck('name')->all())->toBe(['Changed'])
            ->and($connection->scalar("SELECT count(*) FROM pg_indexes WHERE schemaname = current_schema() AND indexname = 'items_pkey'"))->toBe(1);
    } finally {
        backupsTestDropPgsqlSchema($connection);
    }
})->skip(fn () => ! DB::isPgsql(), 'PostgreSQL only');

it('restores plain-format PostgreSQL backups over tables they don’t include', function (): void {
    $connection = backupsTestPgsqlSchemaConnection();

    try {
        $connection->statement('COMMENT ON SCHEMA '.$connection->getConfig('schema')." IS 'Line one;\nLine two'");
        $backupPath = $this->tempDir.'/plain.sql';
        app(Backups::class)->backupTo($backupPath, $connection);

        $connection->update("UPDATE items SET name = 'Changed'");
        $connection->statement('CREATE TABLE added_after_backup (id int)');

        app(Backups::class)->restore($backupPath, $connection);

        expect($connection->table('items')->pluck('name')->all())->toBe(['Backed up']);
    } finally {
        backupsTestDropPgsqlSchema($connection);
    }
})->skip(fn () => ! DB::isPgsql(), 'PostgreSQL only');

it('passes plain-format PostgreSQL backups to psql without their schema statements', function (string $backup, string $expected): void {
    $backupPath = $this->tempDir.'/plain.sql';
    file_put_contents($backupPath, $backup);

    $input = new PostgresBackupCommand(backupsTestPgsqlConnection(), $backupPath)->restoreInput();

    expect(implode('', iterator_to_array($input, false)))->toEndWith("\n".$expected);
})->with([
    'quoted schema name with an apostrophe' => [
        "DROP TABLE IF EXISTS \"tenant's\".items;\nCOMMENT ON SCHEMA \"tenant's\" IS 'Line one;\nLine two';\nCREATE TABLE \"tenant's\".items (id int);\n",
        "DROP TABLE IF EXISTS \"tenant's\".items;\nCREATE TABLE \"tenant's\".items (id int);\n",
    ],
    'backup that ends inside a schema comment' => [
        "DROP TABLE IF EXISTS public.items;\nCOMMENT ON SCHEMA public IS 'Line one;\n",
        "DROP TABLE IF EXISTS public.items;\nCOMMENT ON SCHEMA public IS 'Line one;\n",
    ],
]);

it('restores plain-format PostgreSQL backups when the schema doesn’t exist', function (): void {
    $connection = backupsTestPgsqlSchemaConnection();

    try {
        $backupPath = $this->tempDir.'/plain.sql';
        app(Backups::class)->backupTo($backupPath, $connection);
        $connection->statement('DROP SCHEMA '.$connection->getConfig('schema').' CASCADE');

        app(Backups::class)->restore($backupPath, $connection);

        expect($connection->table('items')->pluck('name')->all())->toBe(['Backed up']);
    } finally {
        backupsTestDropPgsqlSchema($connection);
    }
})->skip(fn () => ! DB::isPgsql(), 'PostgreSQL only');
