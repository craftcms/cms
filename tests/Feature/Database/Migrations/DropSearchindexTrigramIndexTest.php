<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('drops the trigram index that betas added to the search index, and leaves other indexes', function () {
    // The test transaction rolls all of this back
    $grammar = DB::getQueryGrammar();
    $table = $grammar->wrapTable(Table::SEARCHINDEX);
    $craftIndex = Schema::indexName(Table::SEARCHINDEX, ['keywords', 'trgm']);

    DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
    DB::statement(sprintf('CREATE INDEX %s ON %s USING GIN(keywords gin_trgm_ops)', $grammar->wrap($craftIndex), $table));
    DB::statement(sprintf('CREATE INDEX site_keywords_trgm ON %s USING GIN(keywords gin_trgm_ops)', $table));

    $indexes = fn () => collect(DB::select('SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND indexname IN (?, ?)', [$craftIndex, 'site_keywords_trgm']))
        ->pluck('indexname')->sort()->values()->all();
    expect($indexes())->toBe(collect([$craftIndex, 'site_keywords_trgm'])->sort()->values()->all());

    $migration = require dirname(__DIR__, 4).'/src/Database/Migrations/2027_01_02_000001_drop_searchindex_trigram_index.php';
    $migration->up();

    expect($indexes())->toBe(['site_keywords_trgm'])
        ->and(DB::scalar("SELECT count(*) FROM pg_extension WHERE extname = 'pg_trgm'"))->toBe(1);
})->skip(fn () => ! DB::isPgsql(), 'PostgreSQL only');
