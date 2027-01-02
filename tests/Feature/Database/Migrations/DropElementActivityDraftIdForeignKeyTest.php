<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

it('drops the draftId foreign key and keeps the others', function (): void {
    Schema::table(Table::ELEMENTACTIVITY, fn (Blueprint $table) => $table->foreign('draftId')->references('id')->on(Table::DRAFTS)->cascadeOnDelete());

    $migration = require dirname(__DIR__, 4).'/src/Database/Migrations/2026_08_12_143000_drop_elementactivity_draftid_fk.php';
    $migration->up();
    $migration->up();

    expect(collect(Schema::getForeignKeys(Table::ELEMENTACTIVITY))->pluck('columns')->sort()->values()->all())
        ->toBe([['elementId'], ['siteId'], ['userId']]);
});
