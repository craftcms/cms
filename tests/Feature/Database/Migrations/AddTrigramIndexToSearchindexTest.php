<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Database\TrigramExtension;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function runAddTrigramIndexToSearchindexMigration(): void
{
    $migration = require dirname(__DIR__, 4).'/src/Database/Migrations/2026_12_09_000000_add_trigram_index_to_searchindex.php';
    $migration->up();
}

/**
 * Returns the names of the trigram GIN indexes on searchindex.keywords.
 *
 * @return list<string>
 */
function searchindexTrigramIndexes(): array
{
    return collect(DB::select(
        'SELECT ix.relname FROM pg_catalog.pg_index i '.
        'INNER JOIN pg_catalog.pg_class ix ON ix.oid = i.indexrelid '.
        'INNER JOIN pg_catalog.pg_am am ON am.oid = ix.relam '.
        'INNER JOIN pg_catalog.pg_opclass oc ON oc.oid = i.indclass[0] '.
        'INNER JOIN pg_catalog.pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[0] '.
        "WHERE i.indrelid = ?::regclass AND a.attname = 'keywords' AND am.amname = 'gin' AND oc.opcname = 'gin_trgm_ops'",
        [DB::getQueryGrammar()->wrapTable(Table::SEARCHINDEX)],
    ))->pluck('relname')->all();
}

it('installs pg_trgm and adds a trigram index to the search index on PostgreSQL', function () {
    // Dropping the extension drops the index the install migration added. The test transaction rolls this back.
    DB::statement('DROP EXTENSION IF EXISTS pg_trgm CASCADE');
    expect(TrigramExtension::schema(DB::connection()))->toBeNull()
        ->and(searchindexTrigramIndexes())->toBe([]);

    runAddTrigramIndexToSearchindexMigration();

    expect(TrigramExtension::schema(DB::connection()))->not->toBeNull()
        ->and(searchindexTrigramIndexes())->toHaveCount(1);

    // Wildcard searches can use the index
    DB::statement('SET LOCAL enable_seqscan = off');
    DB::statement('SET LOCAL enable_indexscan = off');
    DB::statement('SET LOCAL enable_indexonlyscan = off');
    $plan = collect(DB::select(sprintf(
        "EXPLAIN SELECT 1 FROM %s WHERE keywords LIKE '%%apple%%'",
        DB::getQueryGrammar()->wrapTable(Table::SEARCHINDEX),
    )))->map(fn (object $row): string => (string) array_first((array) $row))->implode("\n");
    expect($plan)->toContain(searchindexTrigramIndexes()[0]);
})->skip(fn (): bool => ! DB::isPgsql(), 'PostgreSQL only');

it('doesn’t add another trigram index when one already exists', function () {
    // Craft 5.13 adds the index under a random name
    DB::statement('DROP EXTENSION IF EXISTS pg_trgm CASCADE');
    DB::statement('CREATE EXTENSION pg_trgm');
    DB::statement(sprintf(
        'CREATE INDEX %s ON %s USING GIN(%s gin_trgm_ops)',
        DB::getQueryGrammar()->wrap('idx_craft5trigram'),
        DB::getQueryGrammar()->wrapTable(Table::SEARCHINDEX),
        DB::getQueryGrammar()->wrap('keywords'),
    ));

    runAddTrigramIndexToSearchindexMigration();

    expect(searchindexTrigramIndexes())->toBe(['idx_craft5trigram']);
})->skip(fn (): bool => ! DB::isPgsql(), 'PostgreSQL only');

it('skips the trigram index without breaking the transaction when pg_trgm can’t be installed', function () {
    DB::statement('DROP EXTENSION IF EXISTS pg_trgm CASCADE');

    // A role without the CREATE privilege on the database can’t install extensions.
    // Roles are cluster-wide, so the name is unique; the test transaction rolls this back.
    $role = 'craft_no_create_'.Str::lower(Str::random(8));
    DB::statement("CREATE ROLE $role");
    DB::statement('GRANT USAGE ON SCHEMA '.DB::getQueryGrammar()->wrap((string) (DB::connection()->getConfig('schema') ?? 'public'))." TO $role");
    DB::statement('GRANT SELECT ON '.DB::getQueryGrammar()->wrapTable(Table::SEARCHINDEX)." TO $role");
    DB::statement("SET LOCAL ROLE $role");

    runAddTrigramIndexToSearchindexMigration();

    expect(TrigramExtension::schema(DB::connection()))->toBeNull()
        ->and(DB::table(Table::SEARCHINDEX)->count())->toBeInt();

    DB::statement('RESET ROLE');

    expect(searchindexTrigramIndexes())->toBe([]);
})->skip(fn (): bool => ! DB::isPgsql(), 'PostgreSQL only');

it('leaves other databases alone', function () {
    $indexes = Schema::getIndexes(Table::SEARCHINDEX);

    runAddTrigramIndexToSearchindexMigration();

    expect(Schema::getIndexes(Table::SEARCHINDEX))->toBe($indexes);
})->skip(fn () => DB::isPgsql(), 'Not PostgreSQL');
