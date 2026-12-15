<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Database\TrigramExtension;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Adds a trigram index on `searchindex.keywords` on PostgreSQL, which speeds up wildcard, exact, and excluded
 * search terms, if the `pg_trgm` extension is installed or can be installed.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Only PostgreSQL needs this; MySQL, MariaDB, and SQLite are left alone
        if (! DB::isPgsql()) {
            return;
        }

        $trigramSchema = TrigramExtension::ensure(DB::connection());

        if ($trigramSchema === null) {
            Log::warning('Skipped the trigram index on searchindex.keywords because the pg_trgm extension isn’t available.');

            return;
        }

        if ($this->hasTrigramIndex()) {
            return;
        }

        $grammar = DB::getQueryGrammar();
        DB::statement(sprintf(
            'CREATE INDEX %s ON %s USING GIN(%s %s)',
            $grammar->wrap(Schema::indexName(Table::SEARCHINDEX, ['keywords', 'trgm'])),
            $grammar->wrapTable(Table::SEARCHINDEX),
            $grammar->wrap('keywords'),
            $grammar->wrap($trigramSchema).'.'.$grammar->wrap('gin_trgm_ops'),
        ));
    }

    public function down(): void {}

    /**
     * Returns whether `searchindex.keywords` is a key column of a valid, full-table trigram GIN index,
     * such as the one Craft 5.13 adds.
     */
    private function hasTrigramIndex(): bool
    {
        return (bool) DB::scalar(
            'SELECT 1 FROM pg_catalog.pg_index i '.
            'INNER JOIN pg_catalog.pg_class ix ON ix.oid = i.indexrelid '.
            'INNER JOIN pg_catalog.pg_am am ON am.oid = ix.relam '.
            // Check every key column, since a multicolumn GIN index can serve searches on any of its columns
            'INNER JOIN generate_series(0, i.indnkeyatts - 1) k(pos) ON TRUE '.
            'INNER JOIN pg_catalog.pg_opclass oc ON oc.oid = i.indclass[k.pos] '.
            'INNER JOIN pg_catalog.pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[k.pos] '.
            'WHERE i.indrelid = ?::regclass AND a.attname = ? '.
            "AND am.amname = 'gin' AND oc.opcname = 'gin_trgm_ops' ".
            'AND i.indisvalid AND i.indisready AND i.indpred IS NULL '.
            'LIMIT 1',
            [DB::getQueryGrammar()->wrapTable(Table::SEARCHINDEX), 'keywords'],
        );
    }
};
