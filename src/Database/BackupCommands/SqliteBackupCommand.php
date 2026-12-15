<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\BackupCommands;

use RuntimeException;

/**
 * @since 6.0.0
 */
class SqliteBackupCommand extends BackupCommand
{
    public function backup(): string
    {
        $config = $this->getConnectionConfig();
        $schemaBuilder = $this->connection->getSchemaBuilder();

        $this->ensureFileBackedSqliteDatabase($config['database'], 'backed up');
        $dataTables = collect($schemaBuilder->getTables())
            ->pluck('name')
            ->diff(collect($this->ignoreTables)->map(fn (string $table): string => $this->tableName($table)))
            ->values()
            ->all();

        $parts = [
            'set -e; {',
            'printf %s\\\\n '.implode(' ', array_map(escapeshellarg(...), [
                'PRAGMA foreign_keys=OFF;',
                'BEGIN TRANSACTION;',
            ])).';',
            $this->resolveExecutable('sqlite3').' '.escapeshellarg((string) $config['database']).' '.escapeshellarg('.schema --nosys').';',
        ];

        if (! empty($dataTables)) {
            // Run one `.dump` per table, because older sqlite3 shells (such as 3.40) silently drop
            // dot-command arguments past the 51st. The transaction keeps every dump in one snapshot.
            $parts[] = $this->resolveExecutable('sqlite3').' '.escapeshellarg((string) $config['database']).' '.implode(' ', array_map(escapeshellarg(...), [
                'BEGIN;',
                ...array_map(
                    fn (string $table): string => '.dump --data-only --nosys '.$this->sqliteDotCommandArgument($this->escapeLikePattern($table)),
                    $dataTables,
                ),
                'COMMIT;',
            ])).';';
        }

        $parts[] = 'printf %s\\\\n '.implode(' ', array_map(escapeshellarg(...), [
            'COMMIT;',
            'PRAGMA foreign_keys=ON;',
        ])).';';
        $parts[] = '} > '.escapeshellarg($this->filePath);

        return implode(' ', $parts);
    }

    public function restore(): string
    {
        $config = $this->getConnectionConfig();
        $schemaBuilder = $this->connection->getSchemaBuilder();
        $queryGrammar = $this->connection->getQueryGrammar();

        $this->ensureFileBackedSqliteDatabase($config['database'], 'restored');
        $dropStatements = collect($schemaBuilder->getViews())
            ->pluck('name')
            ->map(fn (string $name): string => 'DROP VIEW IF EXISTS '.$queryGrammar->wrap($name).';')
            ->merge(collect($schemaBuilder->getTables())
                ->pluck('name')
                ->map(fn (string $name): string => 'DROP TABLE IF EXISTS '.$queryGrammar->wrap($name).';'))
            ->all();

        $dropSql = implode(PHP_EOL, [
            'PRAGMA foreign_keys=OFF;',
            ...$dropStatements,
        ]);

        return implode(' && ', [
            $this->resolveExecutable('sqlite3').' '.escapeshellarg((string) $config['database']).' '.escapeshellarg($dropSql),
            $this->resolveExecutable('sqlite3').' '.escapeshellarg((string) $config['database']).' < '.escapeshellarg($this->filePath),
        ]);
    }

    private function sqliteDotCommandArgument(string $value): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    /**
     * Escapes a table name for `.dump`, which matches its arguments with `LIKE … ESCAPE '\'`.
     */
    private function escapeLikePattern(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function ensureFileBackedSqliteDatabase(string $database, string $operation): void
    {
        if ($database !== '' && $database !== ':memory:' && ! str_starts_with($database, 'file::memory:')) {
            return;
        }

        throw new RuntimeException("SQLite databases can only be $operation when using a file-backed database connection.");
    }
}
