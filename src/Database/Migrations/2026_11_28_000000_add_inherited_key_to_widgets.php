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
            Schema::table(Table::WIDGETS, function (Blueprint $table): void {
                $table->string('inheritedKey')->nullable()->after('userId');
                $table->boolean('hidden')->default(false)->after('settings');
            });
        }

        // Each user has one row per inherited widget, even when two requests add it at once.
        if (! Schema::hasIndex(Table::WIDGETS, ['userId', 'inheritedKey'], 'unique')) {
            Schema::createIndex(Table::WIDGETS, ['userId', 'inheritedKey'], unique: true);
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex(Table::WIDGETS, ['userId', 'inheritedKey'], 'unique')) {
            Schema::table(Table::WIDGETS, function (Blueprint $table): void {
                $table->dropUnique(Schema::indexName(Table::WIDGETS, ['userId', 'inheritedKey']));
            });
        }

        if (Schema::hasColumn(Table::WIDGETS, 'inheritedKey')) {
            Schema::table(Table::WIDGETS, function (Blueprint $table): void {
                $table->dropColumn(['inheritedKey', 'hidden']);
            });
        }
    }
};
