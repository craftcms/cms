<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('deletes only the stored OAuth provider activatesUsers deprecation warnings', function () {
    foreach (['oauthProviders.google.activatesUsers', 'oauthProviders.activatesUsers.controlsAccess', 'env:CRAFT_DEV_MODE'] as $key) {
        DB::table(Table::DEPRECATIONERRORS)->insert([
            'key' => $key,
            'fingerprint' => 'config/craft/general.php:10',
            'lastOccurrence' => now(),
            'file' => 'config/craft/general.php',
            'line' => 10,
            'message' => 'Deprecated.',
            'traces' => '[]',
            'dateCreated' => now(),
            'dateUpdated' => now(),
            'uid' => (string) Str::uuid(),
        ]);
    }

    $migration = require dirname(__DIR__, 4).'/src/Database/Migrations/2027_01_02_000002_delete_oauth_provider_deprecation_errors.php';
    $migration->up();

    expect(DB::table(Table::DEPRECATIONERRORS)->orderBy('key')->pluck('key')->all())
        ->toBe(['env:CRAFT_DEV_MODE', 'oauthProviders.activatesUsers.controlsAccess']);
});
