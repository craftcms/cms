<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\RequestedSite;
use CraftCms\Cms\Edition;
use CraftCms\Cms\License\License;
use CraftCms\Cms\Site\Models\Site as SiteModel;
use CraftCms\Cms\Support\Api;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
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
    // Craft CMS Canary identifies its build separately, so Craftnet can tell it apart from the base release
    expect($headers['X-Craft-Canary'])->toBe('craft:'.Cms::CANARY_VERSION);
    expect($headers['X-Craft-Platform'])->toContain('php:', 'ext-');
});

it('can process response headers', function () {
    expect(Cache::has('editionTestableDomain@localhost'))->toBeFalse();

    $key = Str::random(250);
    $directory = storage_path('runtime/license-'.Str::random());
    $previousPath = getenv('CRAFT_LICENSE_KEY_PATH');
    putenv("CRAFT_LICENSE_KEY_PATH=$directory/license.key");

    // Web requests cache the trial info under the request's host
    (fn () => $this->isRunningInConsole = false)->call(app());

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
        (fn () => $this->isRunningInConsole = true)->call(app());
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

it('identifies the install and reports its health', function () {
    Cms::config()->routing->baseCpUrl = 'https://cms.example.com/';

    $headers = $this->api->headers();

    expect($headers['X-Craft-System-Uid'])->toBe(Cms::systemUid())
        ->and($headers['X-Craft-Primary-Site-Url'])->toBe(Sites::getPrimarySite()->getBaseUrl())
        ->and($headers['X-Craft-Cp-Url'])->toBe('https://cms.example.com/'.Cms::config()->routing->cpTrigger)
        ->and($headers['X-Craft-Health'])->toBe('devMode:'.(int) app()->hasDebugModeEnabled().',allowAdminChanges:1,disallowRobots:0,enableTwigSandbox:1');
});

it('reports devMode, allowAdminChanges and disallowRobots in the health header', function () {
    config(['app.debug' => true]);
    Cms::config()->allowAdminChanges = false;
    Cms::config()->disallowRobots = true;

    expect($this->api->headers()['X-Craft-Health'])->toBe('devMode:1,allowAdminChanges:0,disallowRobots:1,enableTwigSandbox:1');

    config(['app.debug' => false]);
    Cms::config()->allowAdminChanges = true;
    Cms::config()->disallowRobots = false;

    expect($this->api->headers()['X-Craft-Health'])->toBe('devMode:0,allowAdminChanges:1,disallowRobots:0,enableTwigSandbox:1');
});

it('leaves off a primary site URL that isn’t an absolute HTTP(S) URL', function (string $baseUrl) {
    Sites::getPrimarySite()->setBaseUrl($baseUrl);

    expect($this->api->headers())->not->toHaveKey('X-Craft-Primary-Site-Url');
})->with([
    'unresolved environment variable' => ['$MISSING_SITE_URL'],
    'protocol-relative' => ['//example.com/'],
    'other scheme' => ['ftp://example.com/'],
    'space' => ['https://example.com/my site/'],
    'line break' => ["https://example.com/\r\nX-Injected: 1"],
]);

it('leaves the selected site off the control panel URL', function () {
    Cms::config()->routing->baseCpUrl = 'https://cms.example.com/';
    $site = Sites::getSiteById(SiteModel::factory()->create()->id);

    $cpUrl = app(RequestedSite::class)->using($site, function () use ($site) {
        // Make sure the control panel URL would otherwise include it
        expect(Url::cpUrl())->toContain("site=$site->handle");

        return $this->api->headers()['X-Craft-Cp-Url'];
    });

    expect($cpUrl)->toBe('https://cms.example.com/'.Cms::config()->routing->cpTrigger);
});

it('only sends the control panel URL to an HTTPS Craft API endpoint', function (string $endpoint, bool $sent) {
    Cms::config()->routing->baseCpUrl = 'https://cms.example.com/';
    $property = new ReflectionProperty(Api::class, 'craftApiEndpoint');
    $originalEndpoint = Api::craftApiEndpoint();
    $property->setValue(null, $endpoint);

    try {
        $headers = $this->api->headers();
    } finally {
        $property->setValue(null, $originalEndpoint);
    }

    expect($headers)->toHaveKey('X-Craft-System-Uid')
        ->and(isset($headers['X-Craft-Cp-Url']))->toBe($sent);
})->with([
    'https' => ['https://api.craftcms.com/v1', true],
    'uppercase scheme' => ['HTTPS://api.craftcms.com/v1', true],
    'http' => ['http://api.craftcms.test/v1', false],
]);

it('sends the control panel host on console requests when baseCpUrl is set', function () {
    $property = new ReflectionProperty(app(), 'isRunningInConsole');
    $runningInConsole = $property->getValue(app());
    $property->setValue(app(), true);

    try {
        expect($this->api->headers())->not->toHaveKey('X-Craft-Host');

        $this->api->processResponseHeaders(['X-Craft-Allow-Trials' => '0', 'X-Craft-License-Info' => 'craft:1;pro;mismatched']);
        expect(Cache::has(License::CACHE_KEY_LICENSE_INFO_HOST))->toBeFalse()
            ->and(Cache::has('editionTestableDomain@localhost'))->toBeFalse();

        Cms::config()->routing->baseCpUrl = 'https://CMS.example.com:8443/';

        expect($this->api->headers()['X-Craft-Host'])->toBe('cms.example.com');

        $this->api->processResponseHeaders(['X-Craft-Allow-Trials' => '0', 'X-Craft-License-Info' => 'craft:1;pro;mismatched']);
        expect(Cache::get(License::CACHE_KEY_LICENSE_INFO_HOST))->toBe('cms.example.com')
            ->and(Cache::get('editionTestableDomain@cms.example.com'))->toBe(0);
    } finally {
        $property->setValue(app(), $runningInConsole);
    }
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
