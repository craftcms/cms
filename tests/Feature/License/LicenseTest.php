<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Edition;
use CraftCms\Cms\License\License;
use CraftCms\Cms\Shared\Enums\LicenseKeyStatus;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Update\Updates;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->license = app(License::class);
});

it('can get the key path', function (): void {
    expect($this->license->keyPath())->toBe(config_path('craft/license.key'));
});

it('gets the key path from the CRAFT_LICENSE_KEY_PATH environment variable', function (): void {
    putenv('CRAFT_LICENSE_KEY_PATH=/var/craft/license.key');

    try {
        expect($this->license->keyPath())->toBe('/var/craft/license.key');
    } finally {
        putenv('CRAFT_LICENSE_KEY_PATH');
    }
});

it('can get key from file', function (): void {
    File::delete($this->license->keyPath());
    expect($this->license->key())->toBeNull();

    File::ensureDirectoryExists(dirname($this->license->keyPath()));
    File::put(
        $this->license->keyPath(),
        $key = Str::random(250),
    );

    expect($this->license->key())->toBe($key);
    File::delete($this->license->keyPath());
    expect($this->license->key())->toBeNull();
});

it('can get key from the CRAFT_LICENSE_KEY environment variable', function (): void {
    File::delete($this->license->keyPath());
    putenv('CRAFT_LICENSE_KEY='.($key = Str::random(250)));

    try {
        expect($this->license->key())->toBe($key);
    } finally {
        putenv('CRAFT_LICENSE_KEY');
    }
});

it('can get key from constant', function (): void {
    $key = Str::random(250);

    $process = new Process([
        PHP_BINARY,
        '-r',
        sprintf(
            'require %s; define("CRAFT_LICENSE_KEY", %s); $license = (new ReflectionClass(%s))->newInstanceWithoutConstructor(); echo $license->key();',
            var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true),
            var_export($key, true),
            var_export(License::class, true),
        ),
    ]);

    $process->mustRun();

    expect($process->getOutput())->toBe($key);
});

it('can get the shun cookie name', function (): void {
    expect($this->license->shunCookieName())->toEndWith('_license_shun');
});

it('can create a hash of issues', function (): void {
    expect($this->license->issuesHash([
        'foo',
    ]))->toBe('c4f909c8a202d8596fa19bccaa608956');
});

test('issues is empty when not logged in', function (): void {
    expect($this->license->issues())->toBe([]);
});

it('can get invalid license issues for craft', function (): void {
    actingAs(User::find()->one());

    Cache::put(Updates::class, []);

    Cache::put(License::CACHE_KEY_LICENSE_INFO, [
        'craft' => [
            'id' => 'craft',
            'edition' => 'pro',
            'status' => LicenseKeyStatus::Invalid->value,
        ],
    ]);

    expect($this->license->issues())->toBe([
        [
            'Craft',
            'The Craft license is invalid.',
            null,
        ],
    ]);
});

it('can get trial license issues for craft', function (): void {
    Edition::set(Edition::Solo);

    actingAs(User::find()->one());

    Cache::put(Updates::class, []);

    Cache::put(License::CACHE_KEY_LICENSE_INFO, [
        'craft' => [
            'id' => 'craft',
            'edition' => 'pro',
            'status' => LicenseKeyStatus::Trial->value,
        ],
    ]);

    expect($this->license->issues())->toBe([
        [
            'Craft Solo',
            'Craft requires purchase.',
            [
                'type' => 'cms-edition',
                'licenseId' => 'craft',
                'edition' => 'solo',
            ],
        ],
    ]);
});

it('can get mismatched license issues for craft', function (): void {
    actingAs(User::find()->one());

    Cache::put(Updates::class, []);

    Cache::put(License::CACHE_KEY_LICENSE_INFO_HOST, 'localhost');
    Cache::put('licensedDomain', 'craftcms.com');

    Cache::put(License::CACHE_KEY_LICENSE_INFO, [
        'craft' => [
            'id' => 'craft',
            'edition' => 'pro',
            'status' => LicenseKeyStatus::Mismatched->value,
        ],
    ]);

    expect($this->license->issues())->toBe([]);

    /**
     * Make sure it doesn't detect the console
     */
    $reflection = new ReflectionClass(Application::class);
    $property = $reflection->getProperty('isRunningInConsole');
    $property->setValue(app(), false);

    $keyPath = str_replace('\\', '/', substr(config_path('craft/license.key'), strlen(base_path()) + 1));

    expect($this->license->issues())->toBe([
        [
            'Craft',
            'The Craft CMS license located at '.$keyPath.' belongs to <a rel="noopener" target="_blank" href="http://craftcms.com">craftcms.com</a>.',
            null,
            [['label' => 'Learn more', 'url' => 'https://craftcms.com/support/resolving-mismatched-licenses']],
        ],
    ]);
});

it('encodes the licensed domain in mismatched license issues', function (): void {
    actingAs(User::find()->one());

    Cache::put(Updates::class, []);
    Cache::put(License::CACHE_KEY_LICENSE_INFO_HOST, 'localhost');
    Cache::put('licensedDomain', 'poison.test"><img src=x onerror=alert(document.domain)>');
    Cache::put(License::CACHE_KEY_LICENSE_INFO, [
        'craft' => [
            'id' => 'craft',
            'edition' => 'pro',
            'status' => LicenseKeyStatus::Mismatched->value,
        ],
    ]);

    $property = new ReflectionClass(Application::class)->getProperty('isRunningInConsole');
    $property->setValue(app(), false);

    $message = $this->license->issues()[0][1];

    expect($message)->not->toContain('<img')
        ->and($message)->toContain('&lt;img src=x onerror=alert(document.domain)&gt;');
});

it('can get astray license issues for craft', function (): void {
    actingAs(User::find()->one());

    Cache::put(Updates::class, []);

    Cache::put(License::CACHE_KEY_LICENSE_INFO, [
        'craft' => [
            'id' => 'craft',
            'edition' => 'pro',
            'status' => LicenseKeyStatus::Astray->value,
        ],
    ]);

    $version = Cms::VERSION;

    expect($this->license->issues())->toBe([
        [
            "Craft $version",
            "Craft isn’t licensed to run version $version.",
            [
                'type' => 'cms-renewal',
                'licenseId' => 'craft',
            ],
        ],
    ]);
});

it('can get wrong edition license issues for craft', function (): void {
    actingAs(User::find()->one());

    Cache::put(Updates::class, []);

    Cache::put(License::CACHE_KEY_LICENSE_INFO, [
        'craft' => [
            'id' => 'craft',
            'edition' => 'solo',
            'status' => LicenseKeyStatus::Unknown->value,
        ],
    ]);

    $edition = Edition::get();
    Edition::set(Edition::Pro);

    expect($this->license->issues())->toBe([
        [
            'Craft Pro',
            'Craft is licensed for the Solo edition, but the Pro edition is installed.',
            [
                'type' => 'cms-edition',
                'edition' => 'pro',
                'licenseId' => 'craft',
            ],
        ],
    ]);

    Edition::set($edition);
});
