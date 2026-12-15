<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn(Table::INFO, 'schedulerLastRanAt')) {
            Schema::table(Table::INFO, function (Blueprint $table): void {
                $table->dateTime('schedulerLastRanAt')->nullable()->after('configVersion');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn(Table::INFO, 'schedulerLastRanAt')) {
            Schema::table(Table::INFO, function (Blueprint $table): void {
                $table->dropColumn('schedulerLastRanAt');
            });
        }
    }
};
