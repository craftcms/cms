<?php

declare(strict_types=1);

use CraftCms\Cms\License\LicenseInfoRefresh;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Support\Api;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

it('updates the license info after changing a plugin', function (): void {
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

it('doesn’t update the license info when a command changes nothing', function (string $command): void {
    loadTestPlugin();
    $plugins = app(Plugins::class);

    // Leave the plugin in the state the command would put it in
    $command === 'enable' ? $plugins->enablePlugin('test-plugin') : $plugins->disablePlugin('test-plugin');
    app(LicenseInfoRefresh::class)->cancel();
    Http::fake();

    expect(Artisan::call("craft:plugin:$command", ['handle' => 'test-plugin', '--no-interaction' => true]))->toBe(0)
        ->and(Artisan::output())->not->toContain('Updating license info');

    Http::assertNothingSent();
})->with(['enable', 'disable']);
