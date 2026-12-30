<?php

declare(strict_types=1);

use craft\config\GeneralConfig;
use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Cms;
use CraftCms\Yii2Adapter\Config\GeneralConfigCompatibility;
use CraftCms\Yii2Adapter\Config\MultiEnvironmentConfigCompatibility;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Context;

it('doesn’t change the Laravel config’s settings objects through the legacy config', function(): void {
    Craft::$app->getConfig()->getGeneral()->gql->maxDepth(3);

    expect(Cms::config()->gql->maxDepth)->not->toBe(3);
});

it('preserves callable config values', function(): void {
    $originalConfigPath = $this->app->configPath();
    $configPath = sys_get_temp_dir() . '/craft-config-' . bin2hex(random_bytes(8));
    $craftConfigPath = "$configPath/craft";
    mkdir($craftConfigPath, recursive: true);
    file_put_contents("$craftConfigPath/general.php", '<?php return [];');
    $this->app->useConfigPath($configPath);

    $config = fn(): GeneralConfig => GeneralConfig::create();
    Config::set('craft.general', $config);

    try {
        new MultiEnvironmentConfigCompatibility()->register($this->app);

        expect(Config::get('craft.general'))->toBe($config);
    } finally {
        $this->app->useConfigPath($originalConfigPath);
        unlink("$craftConfigPath/general.php");
        rmdir($craftConfigPath);
        rmdir($configPath);
    }
});

it('maps renamed general config settings in the adapter', function(): void {
    $config = GeneralConfig::create();

    $config->allowAutoUpdates = false;
    $config->environmentVariables = ['@uploads' => '/path/to/uploads'];
    $config->tempAssetUploadFs = 'asset-uploads';

    expect($config->allowUpdates)->toBeFalse()
        ->and($config->aliases)->toBe(['@uploads' => '/path/to/uploads'])
        ->and($config->tempAssetUploadDisk)->toBe('asset-uploads');
});

it('supports moved deprecated config settings', function(): void {
    $config = GeneralConfig::create();

    expect($config->generateTransformsBeforePageLoad)->toBeNull();

    $config
        ->defaultCookieDomain('.example.test')
        ->generateTransformsBeforePageLoad(true)
        ->rememberedUserSessionDuration(7200)
        ->verificationCodeDuration(1800);
    expect(Context::getHidden(AssetTransformers::IMMEDIATE_TRANSFORMS_CONTEXT))->toBeTrue();

    $config->generateTransformsBeforePageLoad = false;

    expect($config->defaultCookieDomain)->toBe('.example.test')
        ->and(config('session.domain'))->toBe('.example.test')
        ->and($config->generateTransformsBeforePageLoad)->toBeFalse()
        ->and(Context::getHidden(AssetTransformers::IMMEDIATE_TRANSFORMS_CONTEXT))->toBeFalse()
        ->and($config->rememberedUserSessionDuration)->toBe(7200)
        ->and($config->verificationCodeDuration)->toBe(1800);
});

it('accepts the deprecated system live setting without changing maintenance mode', function(): void {
    try {
        $config = GeneralConfig::create()->isSystemLive(false);

        expect($config->isSystemLive)->toBeFalse()
            ->and(app()->isDownForMaintenance())->toBeFalse();

        app()->maintenanceMode()->activate([]);
        $config->isSystemLive(true);

        expect($config->isSystemLive)->toBeTrue()
            ->and(app()->isDownForMaintenance())->toBeTrue();
    } finally {
        app()->maintenanceMode()->deactivate();
    }
});

it('accepts the removed maxCachedCloudImageSize setting from fluent and array configs', function(): void {
    $fluent = GeneralConfig::create()->maxCachedCloudImageSize(2000);
    $array = new GeneralConfigCompatibility()->convert(['maxCachedCloudImageSize' => 2000]);

    expect($fluent->getDeprecatedSettings())->toHaveKey('maxCachedCloudImageSize')
        ->and($array->maxCachedCloudImageSize)->toBe(2000);
});

it('supports the deprecated application live status', function(): void {
    try {
        expect(Craft::$app->getIsLive())->toBeTrue();

        app()->maintenanceMode()->activate([]);

        expect(Craft::$app->getIsLive())->toBeFalse();
    } finally {
        app()->maintenanceMode()->deactivate();
    }
});

it('supports adapter resource settings', function(): void {
    $config = GeneralConfig::create()
        ->resourceBasePath('@custom/cpresources')
        ->resourceBaseUrl('https://example.test/cpresources');

    expect($config->resourceBasePath)->toBe('@custom/cpresources')
        ->and($config->resourceBaseUrl)->toBe('https://example.test/cpresources');
});

it('converts callable general config and application type overlays', function(): void {
    $config = new GeneralConfigCompatibility()->convert(
        fn(GeneralConfig $config) => $config->cpTrigger('control'),
        ['cpTrigger' => 'console'],
    );

    expect($config)->toBeInstanceOf(GeneralConfig::class)
        ->and($config->cpTrigger)->toBe('console');
});

it('merges application type overlays loaded from config files into the base general config', function(string $general): void {
    $config = registerGeneralConfigFiles([
        'general' => $general,
        'general.console' => "['cpTrigger' => 'console']",
        'general.web' => "['pageTrigger' => 'web-page']",
    ]);

    expect($config)->toBeInstanceOf(GeneralConfig::class)
        ->and($config->cpTrigger)->toBe('console')
        ->and($config->pageTrigger)->toBe('base-page');
})->with([
    'array' => ["['cpTrigger' => 'base', 'pageTrigger' => 'base-page']"],
    'multi-environment array' => ["['*' => ['cpTrigger' => 'base'], 'testing' => ['pageTrigger' => 'base-page']]"],
    'fluent' => ['\craft\config\GeneralConfig::create()->cpTrigger("base")->pageTrigger("base-page")'],
    'callable' => ['fn(\craft\config\GeneralConfig $config) => $config->cpTrigger("base")->pageTrigger("base-page")'],
]);

it('applies fluent application type overlay settings after the base general config', function(string $general): void {
    $config = registerGeneralConfigFiles([
        'general' => $general,
        'general.console' => '\craft\config\GeneralConfig::create()->cpTrigger("console")->enableCsrfProtection(true)',
    ]);

    expect($config->cpTrigger)->toBe('console')
        ->and($config->enableCsrfProtection)->toBeTrue()
        ->and(app(PreventRequestForgery::class)->getExcludedPaths())->not->toContain('*');
})->with([
    'fluent' => ['\craft\config\GeneralConfig::create()->cpTrigger("base")->enableCsrfProtection(false)'],
    'callable' => ['fn(\craft\config\GeneralConfig $config) => $config->cpTrigger("base")->enableCsrfProtection(false)'],
]);

it('does not apply a callable general config that an application type overlay replaces', function(): void {
    registerGeneralConfigFiles([
        'general' => 'fn(\craft\config\GeneralConfig $config) => $config->enableCsrfProtection(false)',
        'general.console' => 'fn() => \craft\config\GeneralConfig::create()',
    ]);

    expect(app(PreventRequestForgery::class)->getExcludedPaths())->not->toContain('*');
});

it('applies multi-environment application type overlays to the base general config', function(string $general): void {
    $config = registerGeneralConfigFiles([
        'general' => $general,
        'general.console' => "['*' => ['pageTrigger' => 'console-page']]",
    ]);

    expect($config->cpTrigger)->toBe('base')
        ->and($config->pageTrigger)->toBe('console-page');
})->with([
    'fluent' => ['\craft\config\GeneralConfig::create()->cpTrigger("base")->pageTrigger("base-page")'],
    'multi-environment array' => ["['*' => ['cpTrigger' => 'base', 'pageTrigger' => 'base-page']]"],
]);

it('applies a deprecated anchors.php config file unless the general config sets anchors', function(array $general, string $expectedText): void {
    $config = new GeneralConfigCompatibility()->applyAnchorsConfig(
        new GeneralConfigCompatibility()->convert($general),
        ['anchorLinkText' => 'File'],
    );

    expect($config->anchors->anchorLinkText)->toBe($expectedText);
})->with([
    'without general.php anchors' => [[], 'File'],
    'with general.php anchors' => [['anchors' => ['anchorLinkText' => 'General']], 'General'],
]);

it('applies array general configs through the legacy settings', function(): void {
    $config = new GeneralConfigCompatibility()->convert([
        'cpTrigger' => 'control',
        'defaultCookieDomain' => '.example.test',
        'usePathInfo' => true,
    ]);

    expect($config)->toBeInstanceOf(GeneralConfig::class)
        ->and($config->cpTrigger)->toBe('control')
        ->and($config->defaultCookieDomain)->toBe('.example.test')
        ->and($config->usePathInfo)->toBeTrue();
});

it('maps the Craft 5 GraphQL settings to the gql setting', function(): void {
    $config = new GeneralConfigCompatibility()->convert([
        'enableGraphQlCaching' => false,
        'gqlTypePrefix' => 'site_',
    ]);

    expect($config)->toBeInstanceOf(GeneralConfig::class)
        ->and($config->gql->enableCaching)->toBeFalse()
        ->and($config->gql->typePrefix)->toBe('site_');
});

it('passes the deprecated proxy settings to the Yii request', function(\CraftCms\Cms\Config\GeneralConfig $config): void {
    Config::set('craft.general', $config);
    app()->instance(\CraftCms\Cms\Config\GeneralConfig::class, $config);

    try {
        $request = Craft::createObject(\craft\helpers\App::webRequestConfig());

        expect($request->ipHeaders)->toBe(['CF-Connecting-IP'])
            ->and($request->secureHeaders)->toBe(['X-Forwarded-For'])
            ->and($request->secureProtocolHeaders)->toBe(['X-Forwarded-Proto' => ['https']])
            ->and($request->trustedHosts)->toBe(['10.0.0.1'])
            ->and(GeneralConfig::current()->getDeprecatedSettings())->toHaveKeys(['ipHeaders', 'secureHeaders', 'secureProtocolHeaders', 'trustedHosts']);
    } finally {
        foreach (['CRAFT_IP_HEADERS', 'CRAFT_SECURE_HEADERS', 'CRAFT_SECURE_PROTOCOL_HEADERS', 'CRAFT_TRUSTED_HOSTS'] as $name) {
            putenv($name);
        }
    }
})->with([
    'core config with environment overrides' => function(): \CraftCms\Cms\Config\GeneralConfig {
        putenv('CRAFT_IP_HEADERS=CF-Connecting-IP');
        putenv('CRAFT_SECURE_HEADERS=X-Forwarded-For');
        putenv('CRAFT_SECURE_PROTOCOL_HEADERS={"X-Forwarded-Proto":["https"]}');
        putenv('CRAFT_TRUSTED_HOSTS=10.0.0.1');

        return \CraftCms\Cms\Config\GeneralConfig::create();
    },
    'fluent config' => fn(): GeneralConfig => GeneralConfig::create()
        ->ipHeaders(['CF-Connecting-IP'])
        ->secureHeaders(['X-Forwarded-For'])
        ->secureProtocolHeaders(['X-Forwarded-Proto' => ['https']])
        ->trustedHosts(['10.0.0.1']),
    'array config' => fn(): \CraftCms\Cms\Config\GeneralConfig => new GeneralConfigCompatibility()->convert([
        'ipHeaders' => ['CF-Connecting-IP'],
        'secureHeaders' => ['X-Forwarded-For'],
        'secureProtocolHeaders' => ['X-Forwarded-Proto' => ['https']],
        'trustedHosts' => ['10.0.0.1'],
    ]),
]);

it('maps the renamed temp asset upload setting', function(): void {
    expect(GeneralConfig::create()->tempAssetUploadFs('uploads')->tempAssetUploadDisk)->toBe('uploads');
});

it('lets application type array overlays replace base settings before they are applied', function(mixed $overlay): void {
    $config = new GeneralConfigCompatibility()->convert(['extraAllowedFileExtensions' => ['foo']], $overlay);

    expect($config->allowedFileExtensions)->not->toContain('foo');
})->with([
    'array' => [['extraAllowedFileExtensions' => []]],
    'closure' => [fn(): Closure => fn(): array => ['extraAllowedFileExtensions' => []]],
    'callable array' => [fn(): array => [new class() {
        public function web(): array
        {
            return ['extraAllowedFileExtensions' => []];
        }
    }, 'web']],
]);

it('applies application type overlays on top of the general config', function(string $config, string $overlay): void {
    $originalConfigPath = $this->app->configPath();
    $configPath = sys_get_temp_dir() . '/craft-config-' . bin2hex(random_bytes(8));
    mkdir("$configPath/craft", recursive: true);
    file_put_contents("$configPath/craft/general.php", "<?php return $config;");
    file_put_contents("$configPath/craft/general.console.php", "<?php return $overlay;");
    file_put_contents("$configPath/craft/general.web.php", "<?php return ['maxUploadFileSize' => 1234];");
    $this->app->useConfigPath($configPath);

    try {
        foreach (['general', 'general.console', 'general.web'] as $file) {
            Config::set("craft.$file", require "$configPath/craft/$file.php");
        }

        new GeneralConfigCompatibility()->register($this->app);

        expect(Config::get('craft.general'))->toBeInstanceOf(GeneralConfig::class)
            ->and(Config::get('craft.general')->cpTrigger)->toBe('control')
            ->and(Config::get('craft.general')->cacheDuration)->toBe(60)
            ->and(Config::get('craft.general')->maxUploadFileSize)->not->toBe(1234);
    } finally {
        $this->app->useConfigPath($originalConfigPath);
        array_map(unlink(...), glob("$configPath/craft/*.php"));
        rmdir("$configPath/craft");
        rmdir($configPath);
    }
})->with([
    'array' => "['cpTrigger' => 'control']",
    'object' => "craft\\config\\GeneralConfig::create()->cpTrigger('control')",
    'callable' => "fn(\$config) => \$config->cpTrigger('control')",
], [
    'array overlay' => "['cacheDuration' => 60]",
    'callable overlay' => "fn(\$config) => \$config->cacheDuration(60)",
]);

it('does not apply settings that an application type overlay replaces', function(array $files): void {
    new GeneralConfigCompatibility()->convert(...$files);

    expect(app(PreventRequestForgery::class)->getExcludedPaths())->not->toContain('*')
        ->and(proxiedClient())->toBe(['10.0.0.1', 'localhost']);
})->with([
    'object overlay on an array config' => [fn(): array => [
        ['enableCsrfProtection' => false, 'trustedHosts' => ['any']],
        GeneralConfig::create()->enableCsrfProtection(true),
    ]],
    'object overlay on a callable config' => [fn(): array => [
        fn(GeneralConfig $config): GeneralConfig => $config->enableCsrfProtection(false)->trustedHosts(['any']),
        GeneralConfig::create()->enableCsrfProtection(true),
    ]],
    'callable overlay returning settings on an array config' => [fn(): array => [
        ['enableCsrfProtection' => false, 'trustedHosts' => ['any']],
        fn(): array => ['enableCsrfProtection' => true, 'trustedHosts' => []],
    ]],
    'callable overlay emptying trusted hosts on an array config' => [fn(): array => [
        ['trustedHosts' => ['any']],
        fn(GeneralConfig $config): GeneralConfig => $config->trustedHosts([]),
    ]],
    'callable overlay returning a new config after changing the one it was given' => [fn(): array => [
        [],
        function(GeneralConfig $config): GeneralConfig {
            $config->enableCsrfProtection(false)->trustedHosts(['any']);

            return GeneralConfig::create();
        },
    ]],
]);

it('applies the settings a config keeps when it is cloned while it is converted', function(array $files): void {
    Config::set('app.debug', false);

    new GeneralConfigCompatibility()->convert(...$files);

    expect(config('app.debug'))->toBeTrue()
        ->and(proxiedClient())->toBe(['203.0.113.5', 'forwarded.test']);
})->with([
    'callable overlay returning a clone' => [fn(): array => [
        ['trustedHosts' => ['10.0.0.1']],
        fn(GeneralConfig $config): GeneralConfig => clone $config->devMode(true),
    ]],
    'callable config returning a clone' => [fn(): array => [
        fn(GeneralConfig $config): GeneralConfig => clone $config->devMode(true)->trustedHosts(['10.0.0.1']),
        ['cacheDuration' => 60],
    ]],
]);

it('trusts the proxies that trusted hosts list', function(array $trustedHosts, array $client): void {
    GeneralConfig::create()->trustedHosts($trustedHosts);

    expect(proxiedClient())->toBe($client);
})->with([
    'any' => [['any'], ['203.0.113.5', 'forwarded.test']],
    'wildcard' => [['*'], ['203.0.113.5', 'forwarded.test']],
    'network alias' => [['private'], ['203.0.113.5', 'forwarded.test']],
    'host with headers' => [['10.0.0.1' => ['X-Forwarded-For']], ['203.0.113.5', 'forwarded.test']],
    'other network alias' => [['localhost'], ['10.0.0.1', 'localhost']],
]);

it('does not restore unset deprecated settings as overrides', function(): void {
    $config = new GeneralConfigCompatibility()->convert([]);
    TrustProxies::at('*');

    eval('$restored = ' . var_export($config, true) . ';');

    expect($restored)->toBeInstanceOf(GeneralConfig::class)
        ->and(Context::hasHidden(AssetTransformers::IMMEDIATE_TRANSFORMS_CONTEXT))->toBeFalse()
        ->and(proxiedClient())->toBe(['203.0.113.5', 'forwarded.test']);
});

it('accepts null deprecated settings in array general configs', function(): void {
    $config = new GeneralConfigCompatibility()->convert([
        'generateTransformsBeforePageLoad' => null,
        'trustedHosts' => null,
    ]);

    expect($config->generateTransformsBeforePageLoad)->toBeNull()
        ->and($config->trustedHosts)->toBeNull();
});

it('stops trusting proxies when a later setting empties trusted hosts or secure headers', function(): void {
    $config = GeneralConfig::create()
        ->trustedHosts(['any'])
        ->trustedHosts([])
        ->trustedHosts(['10.0.0.1'])
        ->secureHeaders(['X-Forwarded-For'])
        ->secureHeaders([]);

    expect(proxiedClient())->toBe(['203.0.113.5', 'forwarded.test']);

    $config->trustedHosts(null);
    $state = var_export($config, true);

    expect(proxiedClient())->toBe(['10.0.0.1', 'localhost']);

    TrustProxies::flushState();
    eval('$restored = ' . $state . ';');

    expect(proxiedClient())->toBe(['10.0.0.1', 'localhost']);
});

it('turns CSRF protection back on when a later setting enables it', function(): void {
    PreventRequestForgery::except('webhooks/*');

    $config = GeneralConfig::create()->enableCsrfProtection(false);

    expect(app(PreventRequestForgery::class)->getExcludedPaths())->toContain('*');

    $config->enableCsrfProtection(true);

    expect(app(PreventRequestForgery::class)->getExcludedPaths())->toContain('webhooks/*')->not->toContain('*');
});

it('applies middleware settings again when a cached config is restored', function(GeneralConfig $config): void {
    $state = var_export($config, true);

    PreventRequestForgery::flushState();
    TrustProxies::flushState();

    eval('$restored = ' . $state . ';');

    expect(app(PreventRequestForgery::class)->getExcludedPaths())->toContain('*')
        ->and(proxiedClient())->toBe(['203.0.113.5', 'localhost']);
})->with([
    'array config' => fn(): \CraftCms\Cms\Config\GeneralConfig => new GeneralConfigCompatibility()->convert([
        'enableCsrfProtection' => false,
        'trustedHosts' => ['10.0.0.1'],
        'secureHeaders' => ['X-Forwarded-For'],
    ]),
    'config subclass' => fn(): GeneralConfig => GeneralConfigSubclass::create()
        ->enableCsrfProtection(false)
        ->trustedHosts(['10.0.0.1'])
        ->secureHeaders(['X-Forwarded-For']),
]);

class GeneralConfigSubclass extends GeneralConfig
{
}

/**
 * @return array{string|null, string} The client IP and host of a request forwarded by 10.0.0.1, as Laravel’s trusted
 * proxies middleware sees them
 */
function proxiedClient(): array
{
    $request = Request::create('http://localhost/', server: [
        'REMOTE_ADDR' => '10.0.0.1',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.5',
        'HTTP_X_FORWARDED_HOST' => 'forwarded.test',
    ]);

    try {
        app(TrustProxies::class)->handle($request, fn(): null => null);

        return [$request->getClientIp(), $request->getHost()];
    } finally {
        Request::setTrustedProxies([], -1);
    }
}

/**
 * Loads `config/craft` files with Laravel's config loader, then registers the general config as the adapter does.
 *
 * @param array<string, string> $files PHP expressions returned by each file, keyed by file name
 */
function registerGeneralConfigFiles(array $files): object
{
    $app = app();
    $originalConfigPath = $app->configPath();
    $configPath = sys_get_temp_dir() . '/craft-config-' . bin2hex(random_bytes(8));
    mkdir("$configPath/craft", recursive: true);

    foreach ($files as $name => $expression) {
        file_put_contents("$configPath/craft/$name.php", "<?php return $expression;");
    }

    try {
        $loaded = new Application($configPath)->useConfigPath($configPath);
        new LoadConfiguration()->bootstrap($loaded);
        Container::setInstance($app);
        Config::set('craft.general', $loaded['config']->get('craft.general'));
        $app->useConfigPath($configPath);

        new MultiEnvironmentConfigCompatibility()->register($app);
        new GeneralConfigCompatibility()->register($app);

        return Config::get('craft.general');
    } finally {
        $app->useConfigPath($originalConfigPath);
        array_map(unlink(...), glob("$configPath/craft/*.php"));
        rmdir("$configPath/craft");
        rmdir($configPath);
    }
}
