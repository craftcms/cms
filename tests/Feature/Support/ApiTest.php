<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Edition;
use CraftCms\Cms\License\License;
use CraftCms\Cms\Support\Api;
use CraftCms\Cms\Support\Str;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->api = app(Api::class);
    $this->license = app(License::class);
});

it('can get headers', function () {
    expect($this->api->headers())->not()->toBeEmpty();

    $headers = $this->api->headers();
    expect($headers['Accept'])->toBe('application/json');
    expect($headers['X-Craft-Env'])->toBe(config('app.env'));
    expect($headers['X-Craft-System'])->toBe(sprintf('craft:%s;%s', Cms::VERSION, Edition::get()->handle()));
    expect($headers['X-Craft-Platform'])->toContain('php:', 'ext-');
});

it('can process response headers', function () {
    expect(Cache::has('editionTestableDomain@localhost'))->toBeFalse();

    $key = Str::random(250);
    $directory = storage_path('runtime/license-'.Str::random());
    $previousPath = getenv('CRAFT_LICENSE_KEY_PATH');
    putenv("CRAFT_LICENSE_KEY_PATH=$directory/license.key");

    try {
        $this->api->processResponseHeaders([
            'X-Craft-Allow-Trials' => true,
            'X-Craft-License' => $key,
            'X-Craft-License-Domain' => 'foo.cloud',
        ]);

        expect(Cache::get('editionTestableDomain@localhost'))->toBe(1);
        expect(Cache::get('licensedDomain'))->toBe('foo.cloud');
        expect($this->license->key())->toBe($key);
        expect(File::get("$directory/license.key"))->toBe(chunk_split($key, 50));
    } finally {
        putenv($previousPath === false ? 'CRAFT_LICENSE_KEY_PATH' : "CRAFT_LICENSE_KEY_PATH=$previousPath");
        File::deleteDirectory($directory);
    }
});

it('reports a failed license write when filesystem warnings are suppressed', function () {
    $directory = storage_path('runtime/license-'.Str::random());
    $path = "$directory/license.key";
    $previousPath = getenv('CRAFT_LICENSE_KEY_PATH');
    $previousErrorReporting = error_reporting();
    File::ensureDirectoryExists($directory);
    File::put($path, '');
    chmod($path, 0444);
    putenv("CRAFT_LICENSE_KEY_PATH=$path");
    Exceptions::fake();

    try {
        error_reporting($previousErrorReporting & ~E_WARNING);

        $this->api->processResponseHeaders([
            'X-Craft-License' => Str::random(250),
            'X-Craft-License-Domain' => 'example.com',
        ]);

        Exceptions::assertReported(ErrorException::class);
        expect(File::get($path))->toBe('');
        expect(Cache::get('licensedDomain'))->toBe('example.com');
    } finally {
        error_reporting($previousErrorReporting);
        putenv($previousPath === false ? 'CRAFT_LICENSE_KEY_PATH' : "CRAFT_LICENSE_KEY_PATH=$previousPath");
        chmod($path, 0644);
        File::deleteDirectory($directory);
    }
});

it('can get license info', function () {
    Http::fake([
        Api::craftApiEndpoint().'/cms-licenses?include=' => Http::response([
            'license' => [
                'id' => 1234,
            ],
        ]),
    ]);

    app()->forgetInstance(Api::class);

    expect(app(Api::class)->getLicenseInfo())->toBe([
        'id' => 1234,
    ]);
});

it('processes response headers from failed API responses', function () {
    Cache::forget('licensedDomain');

    Http::fake([
        Api::craftApiEndpoint().'/updates' => Http::response([], 418, [
            'X-Craft-License-Domain' => 'failed.cloud',
        ]),
    ]);

    expect(fn () => $this->api->request('GET', 'updates'))->toThrow(RequestException::class);
    expect(Cache::get('licensedDomain'))->toBe('failed.cloud');
});

it('only caches valid licensed domains', function (string $domain, bool $expectCached) {
    $this->api->processResponseHeaders([
        'X-Craft-License-Domain' => $domain,
    ]);

    expect(Cache::get('licensedDomain'))->toBe($expectCached ? $domain : null);
})->with([
    'domain' => ['example.com', true],
    'subdomain' => ['www.example.co.uk', true],
    'localhost' => ['localhost', true],
    'html' => ['poison.test"><img src=x onerror=alert(document.domain)>', false],
    'space' => ['example .com', false],
    'empty' => ['', false],
]);

it('skips malformed license info entries', function () {
    $this->api->processResponseHeaders([
        'X-Craft-License-Info' => implode(',', [
            'craft:1;pro;mismatched',
            'plugin-foo-bar:2;standard;valid',
            'plugin-trial:;;trial',
            'plugin-invalid:invalid',
            'plugin-bad-id:1"><img src=x>;standard;valid',
            'plugin-bad-edition:3;<img src=x>;valid',
            'plugin-bad-status:4;standard;bogus',
            'plugin-missing-values:5;standard',
            'plugin-<img src=x>:6;standard;valid',
            'notaplugin:7;standard;valid',
            'nocolon',
        ]),
    ]);

    $licenseInfo = Cache::get(License::CACHE_KEY_LICENSE_INFO);

    expect(array_keys($licenseInfo))->toBe(['craft', 'plugin-foo-bar', 'plugin-trial', 'plugin-invalid'])
        ->and($licenseInfo['craft'])->toMatchArray(['id' => '1', 'edition' => 'pro', 'status' => 'mismatched'])
        ->and($licenseInfo['plugin-invalid'])->toMatchArray(['id' => null, 'status' => 'invalid']);
});

it('asks for security advisories along with updates', function (array $maxVersions, array $expectedQuery) {
    Http::fake([
        Api::craftApiEndpoint().'/updates*' => ['cms' => [], 'plugins' => []],
    ]);

    $this->api->getUpdates($maxVersions);

    Http::assertSent(function ($request) use ($expectedQuery) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

        return $query === $expectedQuery;
    });
})->with([
    'without max versions' => [[], ['includeSecurityAdvisories' => '1']],
    'with max versions' => [
        ['craft' => '6.1.0'],
        ['includeSecurityAdvisories' => '1', 'maxVersions' => 'craft:6.1.0'],
    ],
]);
