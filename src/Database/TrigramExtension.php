<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Manages PostgreSQL’s `pg_trgm` extension, which the search index’s trigram index needs.
 *
 * @internal
 *
 * @since 6.0.0
 */
readonly class TrigramExtension
{
    /**
     * Returns the schema that the `pg_trgm` extension is installed in, if it’s installed.
     */
    public static function schema(Connection $connection): ?string
    {
        $schema = $connection->scalar(
            'SELECT n.nspname FROM pg_catalog.pg_extension e '.
            'INNER JOIN pg_catalog.pg_namespace n ON n.oid = e.extnamespace '.
            'WHERE e.extname = ?',
            ['pg_trgm'],
        );

        return is_string($schema) ? $schema : null;
    }

    /**
     * Installs the `pg_trgm` extension if it isn’t installed yet and the database user is allowed to.
     *
     * `pg_trgm` is a trusted extension, so any user with the `CREATE` privilege on the database can install it.
     * If the installation fails, a warning is logged and `null` is returned.
     *
     * @return string|null The schema that the extension is installed in, or `null` if it isn’t available
     */
    public static function ensure(Connection $connection): ?string
    {
        // Use a transaction (or a savepoint within an outer transaction) so a failure doesn’t abort an outer transaction
        $connection->beginTransaction();

        try {
            $schema = self::schema($connection);

            if ($schema === null) {
                $connection->statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
                $schema = self::schema($connection);
            }

            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();

            if (! $e instanceof QueryException) {
                throw $e;
            }

            Log::warning('Couldn’t install the pg_trgm extension: '.$e->getMessage());

            return null;
        }

        return $schema;
    }
}
