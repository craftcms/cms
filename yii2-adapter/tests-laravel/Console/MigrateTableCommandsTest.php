<?php

declare(strict_types=1);

use CraftCms\Yii2Adapter\Tests\TestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

uses(TestCase::class);

beforeEach(function(): void {
    $this->database = storage_path('migrate-table-commands-test.sqlite');
    File::delete($this->database);
});

afterEach(function(): void {
    File::delete($this->database);
});

it('runs the table migration commands through `php craft` when admin changes are disallowed', function(string $command, string $migrationsTable, string $table, string $column, string $prefix): void {
    $pdo = new PDO("sqlite:{$this->database}");
    $pdo->exec($migrationsTable);
    $pdo->exec('CREATE TABLE sessions (id integer PRIMARY KEY, userId integer NOT NULL, token char(100) NOT NULL)');

    $result = Process::path(dirname(__DIR__, 2))
        ->env([
            'APP_ENV' => 'production',
            'CRAFT_ALLOW_ADMIN_CHANGES' => 'false',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $this->database,
        ])
        ->run([PHP_BINARY, 'tests-laravel/Console/craft', $prefix . $command, '--force', '--no-interaction']);

    $columns = array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name');

    expect($result->exitCode())->toBe(0, $result->output() . $result->errorOutput())
        ->and($columns)->toContain($column);
})->with([
    'migration table' => [
        'migrate:migration-table',
        'CREATE TABLE migrations (id integer PRIMARY KEY, track varchar(255) NOT NULL, name varchar(255) NOT NULL)',
        'migrations',
        'migration',
    ],
    'sessions table' => [
        'migrate:sessions-table',
        'CREATE TABLE migrations (id integer PRIMARY KEY, migration varchar(255) NOT NULL, batch integer NOT NULL, track varchar(255))',
        'sessions',
        'payload',
    ],
])->with(['craft:', '']);
