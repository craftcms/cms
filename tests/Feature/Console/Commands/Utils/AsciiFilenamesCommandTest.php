<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Asset;

it('finds assets with non-ASCII filenames', function (): void {
    Asset::factory()->create(['filename' => 'plain-file.jpg']);
    Asset::factory()->create(['filename' => 'café.jpg']);

    $this->artisan('craft:utils:ascii-filenames')
        ->expectsOutputToContain('1 assets found with non-ASCII filenames')
        ->expectsOutputToContain('café.jpg')
        ->doesntExpectOutputToContain('plain-file.jpg')
        ->expectsConfirmation('Ready to rename these filenames as ASCII?', 'no')
        ->assertSuccessful();
});
