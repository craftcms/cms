<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\BackupCommands;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\TrigramExtension;
use Generator;
use Illuminate\Database\Connection;
use RuntimeException;

/**
 * @since 6.0.0
 */
class PostgresBackupCommand extends BackupCommand
{
    /** @param string[] $ignoreTables */
    public function __construct(
        Connection $connection,
        string $filePath,
        array $ignoreTables = [],
        private readonly ?string $backupFormat = null,
        private readonly ?string $restoreFormat = null,
    ) {
        parent::__construct($connection, $filePath, $ignoreTables);
    }

    public function backup(): string
    {
        $config = $this->getConnectionConfig();

        $parts = [
            $this->resolveExecutable('pg_dump'),
            '--dbname='.escapeshellarg((string) $config['database']),
            '--host='.escapeshellarg((string) $config['host']),
            '--port='.escapeshellarg((string) $config['port']),
            '--username='.escapeshellarg((string) $config['username']),
            '--if-exists',
            '--clean',
            '--no-owner',
            '--no-privileges',
            '--no-acl',
            '--file='.escapeshellarg($this->filePath),
            '--schema='.escapeshellarg((string) $config['schema']),
        ];

        // Schema-only dumps leave out extensions, so include pg_trgm for the search index’s trigram index.
        // (`--extension` requires pg_dump 14+, which is guaranteed for PostgreSQL 14+ servers.)
        if ((int) $this->connection->getServerVersion() >= 14 && TrigramExtension::schema($this->connection) !== null) {
            $parts[] = '--extension='.escapeshellarg('pg_trgm');
        }

        foreach ($this->ignoreTables as $table) {
            $table = $this->tableName($table);
            $parts[] = '--exclude-table-data='.escapeshellarg("{$config['schema']}.$table");
        }

        $format = $this->backupFormat ?? Cms::config()->backups->commandFormat;

        if ($format) {
            $parts[] = '--format='.escapeshellarg($format);
        }

        return implode(' ', $parts);
    }

    public function restore(): string
    {
        $config = $this->getConnectionConfig();
        $usePgRestore = $this->usesPgRestore();

        $parts = [
            $this->resolveExecutable($usePgRestore ? 'pg_restore' : 'psql'),
            '--dbname='.escapeshellarg((string) $config['database']),
            '--host='.escapeshellarg((string) $config['host']),
            '--port='.escapeshellarg((string) $config['port']),
            '--username='.escapeshellarg((string) $config['username']),
            '--no-password',
        ];

        if ($usePgRestore) {
            $parts = array_merge($parts, [
                '--clean',
                '--if-exists',
                '--no-owner',
                '--no-acl',
                '--schema='.escapeshellarg((string) $config['schema']),
                '--single-transaction',
                escapeshellarg($this->filePath),
            ]);
        } else {
            // Stop at the first error, and roll back so a failed restore leaves the database as it was.
            // psql reads the backup from restoreInput().
            $parts = array_merge($parts, [
                '--set=ON_ERROR_STOP=1',
                '--single-transaction',
                '--file=-',
            ]);
        }

        return implode(' ', $parts);
    }

    /**
     * Returns the plain-format backup for psql to read, or `null` when pg_restore reads the backup itself.
     *
     * The backup is passed on without the statements that drop, create, or comment on its schema and extensions,
     * since the restore goes into the connection’s existing schema. They fail when the schema holds objects that
     * aren’t in the backup, such as tables added by a migration that’s being rolled back, or when the user doesn’t
     * own the schema or extension. Backups::restore() installs pg_trgm first.
     *
     * @return Generator<int, string>|null
     */
    public function restoreInput(): ?Generator
    {
        if ($this->usesPgRestore()) {
            return null;
        }

        $handle = fopen($this->filePath, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Unable to open the backup file: $this->filePath");
        }

        return $this->readPlainBackup($handle);
    }

    /**
     * @param  resource  $handle
     * @return Generator<int, string>
     */
    private function readPlainBackup($handle): Generator
    {
        // The backup’s CREATE SCHEMA is skipped, so create the schema first when it doesn’t exist, such as in a
        // fresh database. (CREATE SCHEMA IF NOT EXISTS needs the CREATE privilege on the database even when it does.)
        // psql’s \gexec runs the CREATE SCHEMA statement that the query returns, if any.
        $schema = "'".str_replace("'", "''", $this->getConnectionConfig()['schema'])."'";
        $chunk = "SELECT format('CREATE SCHEMA %I', $schema) WHERE NOT EXISTS (SELECT FROM pg_namespace WHERE nspname = $schema) \\gexec\n";
        // pg_dump writes these statements before it creates any other object, so no function body or table data
        // is checked against them.
        $inSchemaStatements = true;
        $skippedStatement = null;
        // pg_dump 17+ sets transaction_timeout, which older servers don’t recognize.
        $skipTransactionTimeout = (int) $this->connection->getServerVersion() < 17;

        try {
            while (($line = fgets($handle)) !== false) {
                if ($inSchemaStatements) {
                    if ($skippedStatement !== null) {
                        $skippedStatement .= $line;
                    } elseif (preg_match('/^(?:(?:DROP|CREATE) SCHEMA |COMMENT ON SCHEMA |DROP EXTENSION |COMMENT ON EXTENSION )/', $line)) {
                        $skippedStatement = $line;
                    } elseif ($skipTransactionTimeout && str_starts_with($line, 'SET transaction_timeout ')) {
                        continue;
                    } elseif (preg_match('/^(?:CREATE (?!EXTENSION )|COPY )/', $line)) {
                        $inSchemaStatements = false;
                    }

                    if ($skippedStatement !== null) {
                        if ($this->statementEnds($skippedStatement)) {
                            $skippedStatement = null;
                        }

                        continue;
                    }
                }

                $chunk .= $line;

                if (strlen($chunk) >= 1024 * 1024) {
                    yield $chunk;
                    $chunk = '';
                }
            }

            // A truncated backup can end inside a skipped statement. psql rejects it, so the restore fails.
            $chunk .= $skippedStatement ?? '';

            if ($chunk !== '') {
                yield $chunk;
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Returns whether a statement ends with a semicolon outside its string literals and quoted identifiers,
     * either of which can span lines or contain a semicolon.
     */
    private function statementEnds(string $statement): bool
    {
        $quote = null;
        $length = strlen($statement);
        $lastEnd = null;

        for ($i = 0; $i < $length; $i++) {
            $char = $statement[$i];

            if ($quote !== null) {
                // A doubled quote is an escaped quote, which reads as closing and reopening the literal.
                if ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === "'" || $char === '"') {
                $quote = $char;
            } elseif ($char === ';') {
                $lastEnd = $i;
            }
        }

        return $quote === null && $lastEnd !== null && trim(substr($statement, $lastEnd + 1)) === '';
    }

    private function usesPgRestore(): bool
    {
        return $this->restoreFormat !== null && $this->restoreFormat !== 'plain';
    }
}
