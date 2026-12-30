<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shares its name with a Craft migration, which Install marks as applied on the `craft` track.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_notes', function (Blueprint $table): void {
            $table->id();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_notes');
    }
};
