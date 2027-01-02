<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the `schema` column, which stores entry types’ JSON-LD settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn(Table::ENTRYTYPES, 'schema')) {
            Schema::table(Table::ENTRYTYPES, function (Blueprint $table): void {
                $table->json('schema')->nullable()->after('showExpiryDateField');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn(Table::ENTRYTYPES, 'schema')) {
            Schema::dropColumns(Table::ENTRYTYPES, 'schema');
        }
    }
};
