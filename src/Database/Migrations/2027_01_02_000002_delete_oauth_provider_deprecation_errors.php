<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Deletes stored `activatesUsers` deprecation warnings for OAuth providers.
 * Their stack traces could hold the provider's client secret.
 * Craft logs the warning again, without the secret, if the setting is still in use.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table(Table::DEPRECATIONERRORS)
            ->where('key', 'like', 'oauthProviders.%.activatesUsers')
            ->delete();
    }

    public function down(): void {}
};
