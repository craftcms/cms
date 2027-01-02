<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Middleware\ResolveSite;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->middleware = app(ResolveSite::class);
    $this->sites = app(CraftCms\Cms\Site\Sites::class);
});

it('sets the current site from a path-based site url', function () {
    $site = Site::factory()->create([
        'language' => 'fr',
        'baseUrl' => 'https://localhost/fr',
    ]);

    $this->sites->refreshSites();

    $request = Request::create('https://localhost/fr/news');

    $this->middleware->handle($request, fn (): string => 'passed');

    expect(Sites::getCurrentSite()->id)->toBe($site->id);
});

it('prefers a site token over the request url', function () {
    $site = Site::factory()->create([
        'language' => 'fr',
        'baseUrl' => 'https://localhost/fr',
    ]);

    $this->sites->refreshSites();

    $request = Request::create('https://localhost/news', 'GET', [
        config('craft.general.routing.siteToken') => Crypt::encrypt($site->id.':'.time()),
    ]);

    $this->middleware->handle($request, fn (): string => 'passed');

    expect(Sites::getCurrentSite()->id)->toBe($site->id);
});

it('only accepts site tokens until the default token duration has passed', function (bool $valid, Closure $token) {
    $request = Request::create('https://localhost/news', 'GET', [
        config('craft.general.routing.siteToken') => $token(Sites::getPrimarySite()->id, Cms::config()->security->defaultTokenDuration),
    ]);

    try {
        $site = $this->middleware->requestedSite($request);
    } catch (HttpException $e) {
        expect($valid)->toBeFalse()
            ->and($e->getStatusCode())->toBe(400);

        return;
    }

    expect($valid)->toBeTrue()
        ->and($site->id)->toBe(Sites::getPrimarySite()->id);
})->with([
    'new token' => [true, fn (int $siteId) => Crypt::encrypt("$siteId:".time())],
    'token about to expire' => [true, fn (int $siteId, int $duration) => Crypt::encrypt("$siteId:".(time() - $duration + 60))],
    'expired token' => [false, fn (int $siteId, int $duration) => Crypt::encrypt("$siteId:".(time() - $duration - 60))],
    'token without a timestamp' => [false, fn (int $siteId) => Crypt::encrypt((string) $siteId)],
    'token without serialization' => [false, fn (int $siteId) => Crypt::encryptString("$siteId:".time())],
    'array token' => [false, fn (): array => ['invalid']],
    'unencrypted token' => [false, fn (int $siteId): string => "$siteId:".time()],
]);
