<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drops the trigram index that 6.0.0-beta.5 through beta.7 added to `searchindex.keywords` on PostgreSQL.
 *
 * The index made backups depend on the `pg_trgm` extension, which schema-only backups leave out, so they failed
 * to restore into databases without it. Only the index Craft named is dropped, so trigram indexes that sites
 * added themselves stay, and so does the extension, which other objects may use.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::isPgsql()) {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS '.DB::getQueryGrammar()->wrap(Schema::indexName(Table::SEARCHINDEX, ['keywords', 'trgm'])));
    }

    public function down(): void {}
};
