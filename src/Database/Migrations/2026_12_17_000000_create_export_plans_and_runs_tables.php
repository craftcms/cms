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
        if (! Schema::hasTable(Table::EXPORT_PLANS)) {
            Schema::create(Table::EXPORT_PLANS, function (Blueprint $table): void {
                $table->integer('id', true);
                $table->string('name');
                $table->string('handle');
                $table->text('description')->nullable();
                $table->string('format', 20);
                $table->text('formatSettings')->nullable();
                $table->mediumText('steps');
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->dateTime('dateDeleted')->nullable()->default(null);
                $table->char('uid', 36)->default('0');
            });
        }

        if (! Schema::hasTable(Table::EXPORT_RUNS)) {
            Schema::create(Table::EXPORT_RUNS, function (Blueprint $table): void {
                $table->integer('id', true);
                $table->char('planUid', 36)->nullable();
                $table->string('planHandle')->nullable();
                $table->string('name');
                $table->string('status', 20);
                $table->unsignedTinyInteger('progress')->default(0);
                $table->unsignedInteger('total')->nullable();
                $table->unsignedInteger('exported')->default(0);
                $table->integer('userId')->nullable();
                $table->string('trigger', 20)->nullable();
                $table->string('format', 20);
                $table->string('filename');
                $table->string('path')->nullable();
                $table->unsignedBigInteger('size')->nullable();
                $table->text('error')->nullable();
                $table->text('warnings')->nullable();
                $table->boolean('sensitive')->default(false);
                $table->dateTime('dateStarted')->nullable();
                $table->dateTime('dateFinished')->nullable();
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->unique();
            });
            Schema::createIndex(Table::EXPORT_RUNS, ['planUid', 'planHandle', 'dateCreated']);
            Schema::table(Table::EXPORT_RUNS, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->nullOnDelete());
        }
    }

    public function down(): void {}
};
