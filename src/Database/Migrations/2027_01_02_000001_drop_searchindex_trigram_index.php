<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drops the trigram index that 6.0.0-beta.4 through beta.7, and Craft 5.13 development builds, added to
 * `searchindex.keywords` on PostgreSQL.
 *
 * The index made backups depend on the `pg_trgm` extension, which schema-only backups leave out, so they failed
 * to restore into databases without it. The index is found by its definition: a full-table, single-column trigram
 * GIN index on `keywords`, under the name Craft 6 gave it or a random name like the ones Craft 5 gives indexes.
 * Trigram indexes that sites named themselves stay, and so does the extension, which other objects may use.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::isPgsql()) {
            return;
        }

        $prefix = DB::getTablePrefix();
        $indexes = DB::select(
            'SELECT ix.relname FROM pg_catalog.pg_index i '.
            'INNER JOIN pg_catalog.pg_class ix ON ix.oid = i.indexrelid '.
            'INNER JOIN pg_catalog.pg_am am ON am.oid = ix.relam '.
            'INNER JOIN pg_catalog.pg_opclass oc ON oc.oid = i.indclass[0] '.
            'INNER JOIN pg_catalog.pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[0] '.
            'WHERE i.indrelid = to_regclass(?) AND i.indnatts = 1 AND i.indpred IS NULL AND i.indexprs IS NULL '.
            "AND a.attname = 'keywords' AND am.amname = 'gin' AND oc.opcname = 'gin_trgm_ops' ".
            'AND (ix.relname = ? OR ix.relname ~ ?)',
            [
                DB::getQueryGrammar()->wrapTable(Table::SEARCHINDEX),
                Schema::indexName(Table::SEARCHINDEX, ['keywords', 'trgm']),
                '^'.preg_quote($prefix).'idx_[a-z]{36}$',
            ],
        );

        foreach ($indexes as $index) {
            DB::statement('DROP INDEX '.DB::getQueryGrammar()->wrap($index->relname));
        }
    }

    public function down(): void {}
};
