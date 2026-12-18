<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\Str;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives a UUID to each `elements_sites` row that Craft 6 pre-releases saved with the column’s `'0'` default.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table(Table::ELEMENTS_SITES)
            ->select('id')
            ->where('uid', '0')
            ->chunkById(1000, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table(Table::ELEMENTS_SITES)
                        ->where('id', $row->id)
                        ->update(['uid' => Str::uuid7()->toString()]);
                }
            });
    }

    public function down(): void {}
};
