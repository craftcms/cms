<?php

declare(strict_types=1);

use CraftCms\Cms\License\LicenseInfoRefresh;
use CraftCms\Cms\Support\Api;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

it('skips the refresh while another request is sending one', function () {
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

it('sends nothing when no refresh is pending', function () {
    Http::fake();

    app(LicenseInfoRefresh::class)->refreshIfPending();

    Http::assertNothingSent();
});

it('logs a failed refresh as a warning', function () {
    Http::fake(fn () => throw new ConnectionException('Connection refused'));
    Log::spy();

    app(LicenseInfoRefresh::class)->refresh();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_starts_with($message, "Couldn't get updates"))->once();
});
