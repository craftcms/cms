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
        if (! Schema::hasColumn(Table::FIELDS, 'sensitive')) {
            Schema::table(Table::FIELDS, function (Blueprint $table): void {
                $table->boolean('sensitive')->default(false)->after('searchable');
            });
        }

        if (! Schema::hasColumn(Table::FIELDS, 'exportMask')) {
            Schema::table(Table::FIELDS, function (Blueprint $table): void {
                $table->string('exportMask', 32)->default('remove')->after('sensitive');
            });
        }
    }

    public function down(): void {}
};
