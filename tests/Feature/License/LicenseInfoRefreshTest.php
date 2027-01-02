<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\License\LicenseInfoRefresh;
use CraftCms\Cms\Support\Api;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

it('skips the refresh while another request is sending one', function (): void {
    Http::fake([Api::craftApiEndpoint().'/updates*' => Http::response(['cms' => []])]);
    $lock = Cache::lock('license-info-refresh', 30);
    $lock->get();

    $refresh = app(LicenseInfoRefresh::class);
    $refresh->queue();
    $refresh->refreshIfPending();

    expect($refresh->isPending())->toBeFalse();
    Http::assertNothingSent();

    $lock->release();
    $refresh->queue();
    $refresh->refreshIfPending();

    Http::assertSentCount(1);
});

it('sends nothing when no refresh is pending', function (): void {
    Http::fake();

    app(LicenseInfoRefresh::class)->refreshIfPending();

    Http::assertNothingSent();
});

it('logs a failed refresh as a warning', function (): void {
    Http::fake(fn () => throw new ConnectionException('Connection refused'));
    Log::spy();

    app(LicenseInfoRefresh::class)->refresh();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_starts_with($message, "Couldn't get updates"))->once();
});

it('saves plugin license keys the refresh receives after a request', function (): void {
    Http::fake([Api::craftApiEndpoint().'/updates*' => Http::response(['cms' => []], 200, [
        'X-Craft-Plugin-Licenses' => 'refresh-probe:ABCDEFGHIJKLMNOPQRSTUVWX',
    ])]);
    Route::get('queue-license-refresh', function (): string {
        app(LicenseInfoRefresh::class)->queue();

        return 'ok';
    });

    $this->get('queue-license-refresh')->assertOk();

    Http::assertSentCount(1);
    expect(DB::table(Table::PROJECTCONFIG)->where('path', 'plugins.refresh-probe.licenseKey')->value('value'))
        ->toBe('"ABCDEFGHIJKLMNOPQRSTUVWX"');
});
