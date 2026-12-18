<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Sanitize;

use Closure;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;

/**
 * The database being sanitized, with helpers for common changes.
 *
 * Every helper skips tables and columns the database doesn't have, so a sanitizer can name
 * tables that only exist on some installs.
 *
 * @since 6.0.0
 */
readonly class SanitizeContext
{
    /**
     * @param  Connection  $connection  The connection to sanitize. It may not be the default connection.
     * @param  string  $unknownPasswordHash  A password hash for a random password nobody knows.
     * @param  string  $randomToken  A random string, generated once per run, for building unguessable values.
     */
    public function __construct(
        public Connection $connection,
        public string $unknownPasswordHash,
        public string $randomToken,
    ) {}

    public function hasTable(string $table): bool
    {
        return $this->connection->getSchemaBuilder()->hasTable($table);
    }

    /**
     * Returns the given tables that exist, in the same order.
     *
     * @return list<string>
     */
    public function existingTables(string ...$tables): array
    {
        return array_values(array_filter($tables, $this->hasTable(...)));
    }

    /**
     * Deletes every row from the given tables, in the order given.
     *
     * List tables that reference other tables first.
     */
    public function emptyTables(string ...$tables): void
    {
        foreach ($this->existingTables(...$tables) as $table) {
            $this->connection->table($table)->delete();
        }
    }

    /**
     * Sets each column to its value in every row where the column isn't null.
     *
     * Columns that are null stay null.
     *
     * @param  array<string, mixed>  $values  Column names and their new values or expressions
     * @param  (Closure(Builder): mixed)|null  $where  Narrows the rows to change
     */
    public function replaceValues(string $table, array $values, ?Closure $where = null): void
    {
        if (! $this->hasTable($table)) {
            return;
        }

        foreach ($values as $column => $value) {
            if (! $this->connection->getSchemaBuilder()->hasColumn($table, $column)) {
                continue;
            }

            $this->connection->table($table)
                ->whereNotNull($column)
                ->when($where !== null, fn (Builder $query) => $where($query))
                ->update([$column => $value]);
        }
    }

    /**
     * Sets the given columns to null in every row.
     */
    public function clearColumns(string $table, string ...$columns): void
    {
        if (! $this->hasTable($table)) {
            return;
        }

        $schema = $this->connection->getSchemaBuilder();
        $columns = array_filter($columns, fn (string $column) => $schema->hasColumn($table, $column));

        if ($columns === []) {
            return;
        }

        $this->connection->table($table)->update(array_fill_keys($columns, null));
    }

    /**
     * Returns an expression that joins `$prefix`, the row’s ID, and `$suffix`, such as `user42@example.test`.
     */
    public function withId(string $prefix, string $suffix = '', string $column = 'id'): ExpressionContract
    {
        $grammar = $this->connection->getQueryGrammar();
        $parts = array_filter([
            $prefix !== '' ? $grammar->quoteString($prefix) : null,
            $this->connection->isMysql() ? $grammar->wrap($column) : "CAST({$grammar->wrap($column)} AS TEXT)",
            $suffix !== '' ? $grammar->quoteString($suffix) : null,
        ]);

        return new Expression($this->connection->isMysql()
            ? sprintf('CONCAT(%s)', implode(', ', $parts))
            : implode(' || ', $parts));
    }
}
