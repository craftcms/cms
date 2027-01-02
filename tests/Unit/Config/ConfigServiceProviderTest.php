<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Config\AnchorsConfig;
use CraftCms\Cms\Config\AssetsConfig;
use CraftCms\Cms\Config\ConfigServiceProvider;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Config\GqlConfig;
use CraftCms\Cms\Config\McpConfig;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Plugin\PluginSettings;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Tests\TestClasses\TestPlugin\src\SnapshotPluginSettings;
use CraftCms\Cms\Tests\TestClasses\TestPlugin\src\TestPlugin;
use CraftCms\Cms\View\TemplateManager;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

afterEach(function (): void {
    unset($_SERVER['CRAFT_CACHED_ENV_TEST']);
    putenv('CRAFT_CACHED_ENV_TEST');

    foreach (['CRAFT_ANCHORS', 'CRAFT_CP_TRIGGER', 'CRAFT_DEFAULT_COUNTRY_CODE', 'CRAFT_MCP', 'CRAFT_MCP_INSTRUCTIONS', 'CRAFT_ANCHORS_USE_ADDITIONAL_TAG_TO_ANCHOR_TO', 'CRAFT_GQL', 'CRAFT_GQL_MAX_DEPTH', 'CRAFT_GQL_MAX_COMPLEXITY', 'CRAFT_MAX_GRAPHQL_DEPTH', 'CRAFT_MAX_GRAPHQL_COMPLEXITY', 'CRAFT_DEFAULT_IMAGE_QUALITY', 'CRAFT_QUEUE_NAME', 'CRAFT_BACKUP_COMMAND', 'CRAFT_EXTRA_ALLOWED_FILE_EXTENSIONS', 'CRAFT_ASSETS_UPLOAD_CHUNK_SIZE', 'CRAFT_DEFAULT_TEMPLATE_EXTENSIONS', 'CRAFT_SLUG_WORD_SEPARATOR', 'CRAFT_DISABLE_2FA', 'CRAFT_MAX_INVALID_LOGINS', 'CRAFT_DISABLED_UTILITIES', 'CRAFT_USE_EMAIL_AS_USERNAME', 'CRAFT_SECURITY_COOLDOWN_DURATION', 'CRAFT_GARBAGE_COLLECTION_SOFT_DELETE_DURATION', 'CRAFT_ASSETS_MAX_UPLOAD_FILE_SIZE'] as $name) {
        unset($_SERVER[$name]);
        putenv($name);
    }
});

it('normalizes only direct settings before boot without resolving runtime services', function (): void {
    $input = new SnapshotPluginSettings()->title(' File ');
    $state = (array) $input;
    $general = GeneralConfig::create();
    $closure = fn () => throw new RuntimeException('Not invoked');
    $untouched = [
        'general' => $general,
        'sparse' => ['title' => 'File'],
        'nested' => ['object' => $input],
        'scalar' => 42,
        'null' => null,
        'closure' => $closure,
        'unrelated' => new stdClass,
    ];
    $repository = new Repository(['craft' => [
        ...$untouched,
        'unknown.plugin' => $input,
        'disabled' => new SnapshotPluginSettings,
        'empty' => new class extends PluginSettings {},
    ], 'other' => $input]);
    $app = new Application(sys_get_temp_dir().'/unused-plugin-config');
    $app->instance('config', $repository);
    foreach ([Plugins::class, TestPlugin::class, 'db', 'db.connection', 'session', 'session.store', 'view', 'validator'] as $service) {
        $app->bind($service, fn () => throw new RuntimeException("Unexpected resolution: $service"));
        app()->beforeResolving($service, fn () => throw new RuntimeException("Unexpected parent resolution: $service"));
    }

    new ConfigServiceProvider($app)->register();

    $normalized = $repository->get('craft');
    expect($app->isBooted())->toBeFalse()
        ->and($normalized['unknown.plugin'])->toBe($input->validationData())
        ->and($normalized['disabled']['title'])->toBe('Default')
        ->and($normalized['empty'])->toBe([])
        ->and($repository->get('other'))->toBe($input)
        ->and((array) $input)->toBe($state);
    foreach ($untouched as $key => $value) {
        expect($normalized[$key])->toBe($value);
    }

    new ConfigServiceProvider($app)->register();

    expect(Arr::except($repository->get('craft'), 'twig-sandbox'))->toBe(Arr::except($normalized, 'twig-sandbox'))
        ->and((array) $input)->toBe($state);
});

it('uses custom configuration data without changing validation data', function (): void {
    $input = new class extends PluginSettings
    {
        private string $builderValue = 'derived';

        public string $title = 'Validation title';

        public function configData(): array
        {
            return ['title' => $this->builderValue];
        }
    };
    $app = new Application(sys_get_temp_dir().'/unused-plugin-config');
    $repository = new Repository(['craft' => ['custom' => $input]]);
    $app->instance('config', $repository);

    new ConfigServiceProvider($app)->register();

    expect($repository->get('craft.custom'))->toBe(['title' => 'derived'])
        ->and($input->validationData())->toBe(['title' => 'Validation title']);
});

it('does not rewrite the root without settings conversions', function (bool $missing): void {
    $repository = Mockery::mock(Repository::class)->makePartial();
    if (! $missing) {
        $repository->set('craft', ['sparse' => ['foo' => null]]);
    }
    $repository->shouldNotReceive('set')->with('craft', Mockery::any());
    $app = new Application(sys_get_temp_dir().'/unused-plugin-config');
    $app->instance('config', $repository);

    new ConfigServiceProvider($app)->register();

    expect($repository->get('craft.sparse'))->toBe($missing ? null : ['foo' => null]);
})->with([true, false]);

it('rejects malformed craft roots', function (mixed $root): void {
    $app = new Application(sys_get_temp_dir().'/unused-plugin-config');
    $app->instance('config', new Repository(['craft' => $root]));

    expect(fn () => new ConfigServiceProvider($app)->register())
        ->toThrow(InvalidArgumentException::class, 'Configuration [craft] must be an array; got '.get_debug_type($root).'.');
})->with([null, false, 42, 'invalid']);

it('loads environment variables when configuration is cached, keeping the last value of a repeated key', function (): void {
    $filesystem = new Filesystem;
    $basePath = sys_get_temp_dir().'/craft-cached-env-test-'.bin2hex(random_bytes(8));

    try {
        $filesystem->ensureDirectoryExists("$basePath/bootstrap/cache");
        $filesystem->put("$basePath/bootstrap/cache/config.php", '<?php return [];');
        $filesystem->put("$basePath/.env", 'CRAFT_CACHED_ENV_TEST=overridden'.PHP_EOL.'CRAFT_CACHED_ENV_TEST=loaded-from-dotenv'.PHP_EOL);

        $app = new Application($basePath);
        $app->useEnvironmentPath($basePath);

        expect($app->configurationIsCached())->toBeTrue();
        expect(Env::parse('$CRAFT_CACHED_ENV_TEST'))->toBeNull();

        new ConfigServiceProvider($app)->register();

        expect($app->configurationIsCached())->toBeTrue();
        expect(Env::parse('$CRAFT_CACHED_ENV_TEST'))->toBe('loaded-from-dotenv')
            ->and(defined('CRAFT_CACHED_ENV_TEST'))->toBeFalse();
    } finally {
        $filesystem->deleteDirectory($basePath);
    }
});

it('materializes array configuration through fluent setters', function (): void {
    app(ConfigRepository::class)->set('craft.general', [
        'extraAllowedFileExtensions' => ['CUSTOM'],
    ]);
    app()->forgetInstance(GeneralConfig::class);

    new ConfigServiceProvider(app())->register();

    $config = app(GeneralConfig::class);

    expect($config->assets->allowedFileExtensions)->toContain('custom')
        ->and($config->assets->extraAllowedFileExtensions)->toBeNull()
        ->and(app(ConfigRepository::class)->get('craft.general'))->toBe($config);
});

it('applies configured aliases and removes aliases with null paths', function (bool $fluent): void {
    Aliases::set('@configExisting', '/previous');
    Aliases::set('@configReplaced', '/previous');

    $aliases = [
        '@configMissing' => null,
        '@configExisting' => null,
        '@configReplaced' => '/replacement',
        '@configEmpty' => '',
    ];
    app(ConfigRepository::class)->set('craft.general', $fluent
        ? GeneralConfig::create()->aliases($aliases)
        : ['aliases' => $aliases]);
    app()->forgetInstance(GeneralConfig::class);

    new ConfigServiceProvider(app())->register();
    app(GeneralConfig::class);

    expect(Aliases::get('@configMissing', false))->toBeFalse()
        ->and(Aliases::get('@configExisting', false))->toBeFalse()
        ->and(Aliases::get('@configReplaced'))->toBe('/replacement')
        ->and(Aliases::get('@configEmpty'))->toBe('');
})->with(['array' => false, 'fluent' => true]);

it('applies environment overrides when resolved', function (): void {
    app(ConfigRepository::class)->set('craft.general', [
        'cpTrigger' => 'control',
    ]);
    app()->forgetInstance(GeneralConfig::class);
    putenv('CRAFT_CP_TRIGGER=adminus');

    new ConfigServiceProvider(app())->register();

    expect(app(GeneralConfig::class)->routing->cpTrigger)->toBe('adminus');
});

it('logs a deprecation warning for each environment override', function (): void {
    app(ConfigRepository::class)->set('craft.general', []);
    app()->forgetInstance(GeneralConfig::class);
    putenv('CRAFT_CP_TRIGGER=adminus');
    putenv('CRAFT_DISABLE_2FA=true');
    putenv('CRAFT_HTTP_PROXY=http://user:hunter2@proxy.test');
    $_SERVER['CRAFT_MCP_INSTRUCTIONS'] = 'Be brief.';

    try {
        new ConfigServiceProvider(app())->register();
        app(GeneralConfig::class);
    } finally {
        putenv('CRAFT_DISABLE_2FA');
        putenv('CRAFT_HTTP_PROXY');
    }

    $logs = collect(Deprecator::getRequestLogs());
    $messages = $logs->mapWithKeys(fn ($log) => [$log->key => $log->message]);

    expect($messages->keys()->filter(fn (string $key) => str_starts_with($key, 'env:'))->sort()->values()->all())->toBe(['env:CRAFT_CP_TRIGGER', 'env:CRAFT_DISABLE_2FA', 'env:CRAFT_HTTP_PROXY', 'env:CRAFT_MCP_INSTRUCTIONS'])
        ->and(Json::encode($logs->pluck('traces')))->not->toContain('hunter2')
        ->and($messages['env:CRAFT_MCP_INSTRUCTIONS'])->toStartWith('Setting `mcp.instructions` with the `CRAFT_MCP_INSTRUCTIONS` environment variable is deprecated.')
        ->and($messages['env:CRAFT_DISABLE_2FA'])->toStartWith('Setting `disable2fa` with the `CRAFT_DISABLE_2FA` environment variable is deprecated.');
});

it('materializes typed MCP configuration from JSON environment overrides', function (): void {
    app(ConfigRepository::class)->set('craft.general', []);
    app()->forgetInstance(GeneralConfig::class);
    $_SERVER['CRAFT_MCP'] = '{"instructions":"Be brief.","middleware":["throttle:mcp"]}';

    new ConfigServiceProvider(app())->register();

    $config = app(GeneralConfig::class);

    expect($config->mcp)->toBeInstanceOf(McpConfig::class)
        ->and($config->mcp->instructions)->toBe('Be brief.')
        ->and($config->mcp->middleware)->toBe(['throttle:mcp']);
});

it('materializes anchors configuration from general.php and JSON environment overrides', function (): void {
    app(ConfigRepository::class)->set('craft.general', ['anchors' => ['anchorLinkText' => '¶']]);
    app()->forgetInstance(GeneralConfig::class);
    $_SERVER['CRAFT_ANCHORS'] = '{"anchorLinkPosition":"before","useAdditionalTagToAnchorTo":"false"}';

    new ConfigServiceProvider(app())->register();

    $anchors = app(GeneralConfig::class)->anchors;

    expect($anchors)->toBeInstanceOf(AnchorsConfig::class)
        ->and($anchors->anchorLinkText)->toBe('¶')
        ->and($anchors->anchorLinkPosition)->toBe(AnchorsConfig::POS_BEFORE)
        ->and($anchors->useAdditionalTagToAnchorTo)->toBeFalse();
});

it('merges per-setting environment overrides into nested config objects', function (): void {
    app(ConfigRepository::class)->set('craft.general', ['mcp' => ['instructions' => 'From general.php.']]);
    app()->forgetInstance(GeneralConfig::class);
    $_SERVER['CRAFT_MCP'] = '{"instructions":"From JSON.","middleware":["throttle:mcp"]}';
    $_SERVER['CRAFT_MCP_INSTRUCTIONS'] = 'From a single variable.';
    $_SERVER['CRAFT_ANCHORS_USE_ADDITIONAL_TAG_TO_ANCHOR_TO'] = 'false';

    new ConfigServiceProvider(app())->register();

    $config = app(GeneralConfig::class);

    expect($config->mcp)->toBeInstanceOf(McpConfig::class)
        ->and($config->mcp->instructions)->toBe('From a single variable.')
        ->and($config->mcp->middleware)->toBe(['throttle:mcp'])
        ->and($config->anchors->useAdditionalTagToAnchorTo)->toBeFalse();
});

it('materializes GraphQL configuration from general.php and environment overrides', function (): void {
    app(ConfigRepository::class)->set('craft.general', ['gql' => ['typePrefix' => 'site_', 'maxDepth' => 5]]);
    app()->forgetInstance(GeneralConfig::class);
    $_SERVER['CRAFT_GQL'] = '{"enableIntrospection":false,"maxComplexity":500}';
    $_SERVER['CRAFT_GQL_MAX_DEPTH'] = '12';
    $_SERVER['CRAFT_MAX_GRAPHQL_COMPLEXITY'] = '300';

    new ConfigServiceProvider(app())->register();

    $gql = app(GeneralConfig::class)->gql;

    expect($gql)->toBeInstanceOf(GqlConfig::class)
        ->and($gql->typePrefix)->toBe('site_')
        ->and($gql->enableIntrospection)->toBeFalse()
        ->and($gql->maxComplexity)->toBe(500)
        ->and($gql->maxDepth)->toBe(12)
        ->and($gql->enabled)->toBeTrue();
});

it('forwards the renamed GraphQL settings to the gql setting', function (): void {
    app(ConfigRepository::class)->set('craft.general', ['enableGql' => false, 'gqlTypePrefix' => 'site_']);
    app()->forgetInstance(GeneralConfig::class);
    $_SERVER['CRAFT_MAX_GRAPHQL_DEPTH'] = '7';
    $_SERVER['CRAFT_MAX_GRAPHQL_COMPLEXITY'] = '300';
    $_SERVER['CRAFT_GQL_MAX_COMPLEXITY'] = '500';

    new ConfigServiceProvider(app())->register();

    $config = app(GeneralConfig::class)
        ->enableGraphqlIntrospection(false)
        ->setGraphqlDatesToSystemTimeZone()
        ->maxGraphqlBatchSize('3');
    $config->maxGraphqlResults = 20;

    expect($config->gql->enabled)->toBeFalse()
        ->and($config->gql->typePrefix)->toBe('site_')
        ->and($config->gql->maxDepth)->toBe(7)
        ->and($config->gql->maxComplexity)->toBe(500)
        ->and($config->gql->enableIntrospection)->toBeFalse()
        ->and($config->gql->setDatesToSystemTimeZone)->toBeTrue()
        ->and($config->gql->maxResults)->toBe(20)
        ->and($config->gql->maxBatchSize)->toBe(3)
        ->and($config->enableGql)->toBeFalse()
        ->and($config['maxGraphqlDepth'])->toBe(7)
        ->and($config->gql->enableCaching)->toBeTrue()
        ->and($config->toArray())->not->toHaveKey('enableGql')
        ->and(GeneralConfig::fromConfig(['enableGql' => false])->gql->enabled)->toBeFalse()
        ->and(collect(Deprecator::getRequestLogs())->firstWhere('key', GeneralConfig::class.'::enableGraphqlIntrospection')?->file)->toBe(__FILE__);
});

it('forwards the renamed image, backup, and queue settings', function (): void {
    app(ConfigRepository::class)->set('craft.general', ['upscaleImages' => false, 'maxBackups' => false]);
    app()->forgetInstance(GeneralConfig::class);
    $_SERVER['CRAFT_DEFAULT_IMAGE_QUALITY'] = '90';
    $_SERVER['CRAFT_QUEUE_NAME'] = 'craft';
    $_SERVER['CRAFT_BACKUP_COMMAND'] = 'false';

    new ConfigServiceProvider(app())->register();

    $config = app(GeneralConfig::class)->runQueueAutomatically(false);

    expect($config->images->upscale)->toBeFalse()
        ->and($config->images->defaultQuality)->toBe(90)
        ->and($config->backups->max)->toBeFalse()
        ->and($config->backups->command)->toBeFalse()
        ->and($config->getBackupOnUpdate())->toBeFalse()
        ->and($config->queue->name)->toBe('craft')
        ->and($config->queue->runAutomatically)->toBeFalse()
        ->and(collect(Deprecator::getRequestLogs())->pluck('key')->all())->not->toContain(GeneralConfig::class.'::queueName');
});

it('forwards the renamed asset settings through their fluent methods', function (): void {
    app(ConfigRepository::class)->set('craft.general', ['maxUploadFileSize' => '2M', 'revAssetUrls' => true]);
    app()->forgetInstance(GeneralConfig::class);
    $_SERVER['CRAFT_EXTRA_ALLOWED_FILE_EXTENSIONS'] = 'MBOX,xml';
    $_SERVER['CRAFT_ASSETS_UPLOAD_CHUNK_SIZE'] = '1024';

    new ConfigServiceProvider(app())->register();

    $config = app(GeneralConfig::class);
    $config->tempAssetUploadDisk = 'temp-uploads';
    $config->allowedFileExtensions[] = 'zzz';

    expect($config->assets->maxUploadFileSize)->toBe(2097152)
        ->and($config->assets->revUrls)->toBeTrue()
        ->and($config->assets->allowedFileExtensions)->toContain('mbox', 'xml', 'jpg', 'zzz')
        ->and($config->assets->uploadChunkSize)->toBe(1024)
        ->and($config->assets->getTempUploadDisk())->toBe('temp-uploads');
});

it('rejects maximum upload file size environment overrides it can’t read', function (string $value): void {
    app()->forgetInstance(GeneralConfig::class);
    $_SERVER['CRAFT_ASSETS_MAX_UPLOAD_FILE_SIZE'] = $value;

    new ConfigServiceProvider(app())->register();

    expect(fn () => app(GeneralConfig::class))->toThrow(InvalidArgumentException::class, "got [$value]");
})->with(['1.5M', '2 MB']);

it('forwards the renamed template and slug settings', function (): void {
    app(ConfigRepository::class)->set('craft.general', ['privateTemplateTrigger' => '', 'maxSlugIncrement' => 5]);
    app()->forgetInstance(GeneralConfig::class);
    $_SERVER['CRAFT_DEFAULT_TEMPLATE_EXTENSIONS'] = 'blade.php,twig';
    $_SERVER['CRAFT_SLUG_WORD_SEPARATOR'] = '.';

    new ConfigServiceProvider(app())->register();

    $config = app(GeneralConfig::class)->enableTemplateCaching(false);

    expect($config->templates->privateTrigger)->toBe('')
        ->and($config->templates->defaultExtensions)->toBe(['blade.php', 'twig'])
        ->and($config->templates->enableCaching)->toBeFalse()
        ->and($config->slugs->maxIncrement)->toBe(5)
        ->and($config->slugs->wordSeparator)->toBe('.');
});

it('forwards the renamed routing, security, user, and garbage collection settings', function (): void {
    app(ConfigRepository::class)->set('craft.general', ['softDeleteDuration' => 'P1D', 'loginPath' => '/login/']);
    app()->forgetInstance(GeneralConfig::class);
    $_SERVER['CRAFT_DISABLE_2FA'] = 'true';
    $_SERVER['CRAFT_MAX_INVALID_LOGINS'] = 'false';

    new ConfigServiceProvider(app())->register();

    $config = app(GeneralConfig::class)->pageTrigger('?p=');

    expect($config->garbageCollection->softDeleteDuration)->toBe(86400)
        ->and($config->routing->getLoginPath())->toBe('login')
        ->and($config->getLoginPath())->toBe('login')
        ->and($config->routing->getPageTriggerParam())->toBe('p')
        ->and($config->security->disable2fa)->toBeTrue()
        ->and($config->security->maxInvalidLogins)->toBeFalse()
        ->and($config->storeUserIps)->toBeFalse()
        ->and(collect(Deprecator::getRequestLogs())->pluck('key')->all())->toContain('env:CRAFT_DISABLE_2FA', 'env:CRAFT_MAX_INVALID_LOGINS', GeneralConfig::class.'::storeUserIps');
});

it('reads numeric duration environment overrides as seconds', function (): void {
    app()->forgetInstance(GeneralConfig::class);
    $_SERVER['CRAFT_SECURITY_COOLDOWN_DURATION'] = '60';
    $_SERVER['CRAFT_GARBAGE_COLLECTION_SOFT_DELETE_DURATION'] = '90';

    new ConfigServiceProvider(app())->register();

    $config = app(GeneralConfig::class);

    expect($config->security->cooldownDuration)->toBe(60)
        ->and($config->garbageCollection->softDeleteDuration)->toBe(90);
});

it('forwards a renamed setting’s fluent method called in another case, as PHP allows', function (): void {
    $config = app(GeneralConfig::class)->setPasswordpath('reset-password');

    expect($config->routing->getSetPasswordPath())->toBe('reset-password')
        ->and(collect(Deprecator::getRequestLogs())->pluck('key')->all())->toContain(GeneralConfig::class.'::setPasswordPath');
});

it('forwards the renamed control panel and user settings', function (): void {
    app(ConfigRepository::class)->set('craft.general', ['cpIconPath' => '@root/icon.svg']);
    app()->forgetInstance(GeneralConfig::class);
    $_SERVER['CRAFT_DISABLED_UTILITIES'] = 'updates,find-replace';
    $_SERVER['CRAFT_USE_EMAIL_AS_USERNAME'] = 'true';

    new ConfigServiceProvider(app())->register();

    $config = app(GeneralConfig::class);

    expect($config->cp->iconPath)->toBe('@root/icon.svg')
        ->and($config->cp->disabledUtilities)->toBe(['updates', 'find-replace'])
        ->and($config->users->useEmailAsUsername)->toBeTrue()
        ->and(collect(Deprecator::getRequestLogs())->pluck('key')->all())->toContain(GeneralConfig::class.'::cpIconPath', 'env:CRAFT_USE_EMAIL_AS_USERNAME');
});

it('does not change a cached config’s nested objects when applying environment overrides', function (): void {
    $cached = GeneralConfig::create();
    app(ConfigRepository::class)->set('craft.general', $cached);
    app()->forgetInstance(GeneralConfig::class);
    $_SERVER['CRAFT_MCP_INSTRUCTIONS'] = 'Be brief.';
    $_SERVER['CRAFT_EXTRA_ALLOWED_FILE_EXTENSIONS'] = 'zzz';

    new ConfigServiceProvider(app())->register();

    expect(app(GeneralConfig::class)->mcp->instructions)->toBe('Be brief.')
        ->and($cached->mcp->instructions)->toBe('')
        ->and(app(GeneralConfig::class)->assets->allowedFileExtensions)->toContain('zzz')
        ->and($cached->assets->allowedFileExtensions)->not->toContain('zzz');
});

it('extends the default Twig sandbox allowlist with project entries', function (): void {
    app(ConfigRepository::class)->set('craft.twig-sandbox', [
        'allowedTags' => [],
        'allowedFilters' => ['projectFilter'],
        'allowedFunctions' => [],
        'allowedMethods' => [
            Collection::class => ['toJson'],
            ArrayObject::class => ['count'],
        ],
        'allowedProperties' => [],
    ]);

    new ConfigServiceProvider(app())->register();
    app()->forgetScopedInstances();

    $config = app(ConfigRepository::class)->get('craft.twig-sandbox');

    expect(app(TemplateManager::class)->renderSandboxedString('{% if true %}{{ "a&b"|e }}{% endif %}'))->toBe('a&amp;b')
        ->and($config['allowedFilters'])->toContain('e', 'projectFilter')
        ->and($config['allowedMethods'][Collection::class])->toContain('render', 'toJson')
        ->and($config['allowedMethods'][ArrayObject::class])->toBe(['count']);
});

it('overrides the default asset transformer with an environment variable and keeps named transformers', function (): void {
    app(ConfigRepository::class)->set('craft.general', GeneralConfig::create()->assets(
        AssetsConfig::create()
            ->addTransformer('craft', ['outputDisk' => 'transforms', 'generateTransformsBeforePageLoad' => true])
            ->addTransformer('imgix', ['driver' => 'imgix', 'domain' => 'example.imgix.net']),
    ));
    app()->forgetInstance(GeneralConfig::class);
    $_SERVER['CRAFT_ASSETS_DEFAULT_TRANSFORMER'] = 'imgix';

    try {
        new ConfigServiceProvider(app())->register();
        $config = app(GeneralConfig::class)->assets;
    } finally {
        unset($_SERVER['CRAFT_ASSETS_DEFAULT_TRANSFORMER']);
    }

    expect($config->defaultTransformer)->toBe('imgix')
        ->and($config->transformerConfig('craft'))->toEqual([
            'driver' => 'craft',
            'outputDisk' => 'transforms',
            'generateTransformsBeforePageLoad' => true,
        ])
        ->and($config->transformerConfig('imgix'))->toBe(['driver' => 'imgix', 'domain' => 'example.imgix.net']);
});

it('rejects asset transformer names that would resolve to the default or a disk', function (string $name): void {
    AssetsConfig::create()->addTransformer($name, ['driver' => 'imgix']);
})->throws(InvalidArgumentException::class)->with(['empty' => '', 'zero' => '0', 'integer' => '123', 'negative integer' => '-1', 'disk prefix' => 'disk:photos']);

it('rejects another driver for the craft asset transformer', function (): void {
    AssetsConfig::create()->addTransformer('craft', ['driver' => 'imgix']);
})->throws(InvalidArgumentException::class);

it('keeps the craft asset transformer’s driver when its config sets it to null', function (): void {
    expect(AssetsConfig::create()->addTransformer('craft', ['driver' => null])->transformerConfig('craft'))
        ->toBe(['driver' => 'craft']);
});

it('fails when an environment override cannot be normalized', function (): void {
    app(ConfigRepository::class)->set('craft.general', [
        'defaultCountryCode' => 'US',
    ]);
    app()->forgetInstance(GeneralConfig::class);
    putenv('CRAFT_DEFAULT_COUNTRY_CODE=');

    new ConfigServiceProvider(app())->register();

    expect(fn () => app(GeneralConfig::class))
        ->toThrow(RuntimeException::class);

    expect(app(ConfigRepository::class)->get('craft.general'))->toBe([
        'defaultCountryCode' => 'US',
    ]);
});
