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
        if (Schema::hasTable(Table::VERIFICATIONCODES)) {
            return;
        }

        Schema::create(Table::VERIFICATIONCODES, function (Blueprint $table) {
            $table->integer('id', true);
            $table->integer('userId');
            $table->string('purpose', 20);
            $table->char('codeHash', 64);
            $table->string('email')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->dateTime('dateExpires');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->unique(['userId', 'purpose']);
            $table->index('dateExpires');
            $table->foreign('userId')->references('id')->on(Table::USERS)->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Table::VERIFICATIONCODES);
    }
};
