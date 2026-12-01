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
        if (Schema::hasTable(Table::HEALTHCHECKS)) {
            return;
        }

        Schema::create(Table::HEALTHCHECKS, function (Blueprint $table) {
            $table->string('handle');
            $table->string('status');
            $table->text('message')->nullable();
            $table->text('actions')->nullable();
            $table->string('fingerprint')->nullable();
            $table->dateTime('dateChecked');
            $table->dateTime('dateNotified')->nullable();
            $table->primary('handle');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Table::HEALTHCHECKS);
    }
};
