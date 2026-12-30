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
        if (! Schema::hasColumn(Table::WIDGETS, 'tab')) {
            Schema::table(Table::WIDGETS, function (Blueprint $table): void {
                $table->string('tab')->nullable()->after('inheritedKey');
            });
        }

        if (! Schema::hasTable(Table::DASHBOARD_TABS)) {
            Schema::create(Table::DASHBOARD_TABS, function (Blueprint $table): void {
                $table->integer('id', true);
                $table->integer('userId');
                $table->string('key');
                $table->string('name')->nullable();
                $table->unsignedSmallInteger('sortOrder')->nullable();
                $table->boolean('hidden')->default(false);
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');
                $table->unique(['userId', 'key']);
                $table->foreign('userId')->references('id')->on(Table::USERS)->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(Table::DASHBOARD_TABS);

        if (Schema::hasColumn(Table::WIDGETS, 'tab')) {
            Schema::table(Table::WIDGETS, function (Blueprint $table): void {
                $table->dropColumn('tab');
            });
        }
    }
};
