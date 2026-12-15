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
        if (! Schema::hasTable(Table::ELEMENTS_RESAVES)) {
            Schema::create(Table::ELEMENTS_RESAVES, function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->char('key', 36);
                $table->integer('siteSettingsId')->nullable();
                $table->integer('ownerId')->nullable();
                $table->dateTime('timestamp');
                $table->index(['key', 'id']);
                $table->index(['key', 'siteSettingsId']);
                $table->index('timestamp');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(Table::ELEMENTS_RESAVES);
    }
};
