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
        if (! Schema::hasTable(Table::EXPERIMENTS)) {
            Schema::create(Table::EXPERIMENTS, function (Blueprint $table): void {
                $table->string('handle')->primary();
                $table->dateTime('dateInstalled');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(Table::EXPERIMENTS);
    }
};
