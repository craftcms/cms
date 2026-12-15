<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn(Table::INFO, 'fieldVersion')) {
            return;
        }

        Schema::table(Table::INFO, function (Blueprint $table): void {
            $table->dropColumn('fieldVersion');
        });
    }

    public function down(): void
    {
        Schema::table(Table::INFO, function (Blueprint $table): void {
            $table->char('fieldVersion', 12)->default('000000000000')->after('configVersion');
        });
    }
};
