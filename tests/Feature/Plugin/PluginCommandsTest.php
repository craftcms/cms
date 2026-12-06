<?php

declare(strict_types=1);

use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Support\Api;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

it('updates the license info after changing a plugin', function () {
    loadTestPlugin();
    $plugins = app(Plugins::class);
    $plugins->enablePlugin('test-plugin');
    $plugins->uninstallPlugin('test-plugin');
    Http::fake([Api::craftApiEndpoint().'/updates*' => Http::response(['cms' => []])]);

    foreach (['install', 'disable', 'enable', 'uninstall'] as $i => $command) {
        expect(Artisan::call("craft:plugin:$command", ['handle' => 'test-plugin', '--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->toMatch('/Updating license info[^\n]*DONE/');

        Http::assertSentCount($i + 1);
    }

    expect($plugins->isPluginInstalled('test-plugin'))->toBeFalse();
});
