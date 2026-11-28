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
        if (! Schema::hasColumn(Table::WIDGETS, 'inheritedKey')) {
            Schema::table(Table::WIDGETS, function (Blueprint $table) {
                $table->string('inheritedKey')->nullable()->after('userId');
                $table->boolean('hidden')->default(false)->after('settings');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn(Table::WIDGETS, 'inheritedKey')) {
            Schema::table(Table::WIDGETS, function (Blueprint $table) {
                $table->dropColumn(['inheritedKey', 'hidden']);
            });
        }
    }
};
