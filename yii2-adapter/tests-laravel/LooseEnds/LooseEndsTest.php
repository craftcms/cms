<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use craft\config\GeneralConfig as LegacyGeneralConfig;
use craft\mail\transportadapters\Smtp;
use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Asset\Contracts\AssetTransformDriver;
use CraftCms\Cms\Asset\Data\AssetTransformDriverDefinition;
use CraftCms\Cms\Asset\Data\AssetTransformRequest;
use CraftCms\Cms\Asset\Data\AssetTransformResult;
use CraftCms\Cms\Asset\Exceptions\InvalidAssetTransformException;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\User\Models\User;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Yii2Adapter\Database\DeprecatedTable;
use CraftCms\Yii2Adapter\LooseEnds\LegacyUsage;
use CraftCms\Yii2Adapter\LooseEnds\LooseEndsChecks;
use CraftCms\Yii2Adapter\LooseEnds\LooseEndsStore;
use CraftCms\Yii2Adapter\LooseEnds\LooseEndsUtility;
use CraftCms\Yii2Adapter\Mail\LegacyTransportCompatibility;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

use function CraftCms\Cms\template;

uses(DatabaseTestCase::class);

it('records legacy usage in project templates at the template’s path and line', function(): void {
    $file = base_path('templates/_loose-ends-test.twig');
    @mkdir(dirname($file), recursive: true);
    file_put_contents($file, "<p>\n{{ craft.app.id }}\n</p>");

    try {
        template('_loose-ends-test', templateMode: TemplateMode::Site);
    } finally {
        unlink($file);
    }

    expect(collect(app(LegacyUsage::class)->pending())->firstWhere('key', 'craft-variable.app'))
        ->toMatchArray(['file' => 'templates/_loose-ends-test.twig', 'line' => 2]);
});

it('ignores legacy usage from installed packages', function(): void {
    $usage = app(LegacyUsage::class);

    $usage->add('vendor', 'Used by a package.', InstalledVersions::getInstallPath('guzzlehttp/guzzle') . '/src/Client.php', 10);
    $usage->add('project', 'Used by the project.', base_path('modules/Module.php'), 10);

    expect(array_column($usage->pending(), 'key'))->toBe(['project']);
});

it('tracks usage from plugins installed from a local path apart from the project’s', function(): void {
    // `craftcms/cms-assets` is installed from a `path` repository here, and `guzzlehttp/guzzle` from Packagist.
    app()->instance(Plugins::class, app()->make(Plugins::class, ['composerPlugins' => [
        'craftcms/cms-assets' => ['handle' => 'local-plugin', 'name' => 'Local Plugin', 'class' => 'Local\\Plugin'],
        'guzzlehttp/guzzle' => ['handle' => 'vendor-plugin', 'name' => 'Vendor Plugin', 'class' => 'Vendor\\Plugin'],
    ]]));
    $this->actingAs(User::factory()->admin()->create());
    $usage = app(LegacyUsage::class);
    $files = [
        // The same path relative to the project root and to the plugin, which must still be tracked apart.
        base_path('composer.json'),
        InstalledVersions::getInstallPath('craftcms/cms-assets') . '/composer.json',
        InstalledVersions::getInstallPath('guzzlehttp/guzzle') . '/src/Client.php',
    ];

    foreach ($files as $file) {
        $usage->add('craft-variable.app', '`craft.app` is used.', $file, 3);
    }

    $usage->flush();

    expect(app(LooseEndsStore::class)->usages()->map(fn($row): array => [$row->plugin, $row->file])->sortBy(0)->values()->all())
        ->toBe([[null, 'composer.json'], ['local-plugin', 'composer.json']])
        // The plugin leads the path it's relative to, outside the monospaced path.
        ->and(LooseEndsUtility::contentHtml())->toMatch('#Local Plugin\s*</span>.*?<code>composer\.json:3</code>#s');

    $plugins = fn(string $source) => collect(LooseEndsUtility::report($source)['sections'])
        ->flatMap(fn(array $section): array => $section['items'])
        ->map(fn(array $item) => $item['plugin']['handle'] ?? null)
        ->unique()->values()->all();
    $filters = fn(string $source) => collect(collect(LooseEndsUtility::report($source)['sections'])->firstWhere('key', 'code')['filters'])
        ->map(fn(array $filter): array => [$filter['label'], $filter['count'], $filter['current']])->all();

    expect($plugins(''))->toEqualCanonicalizing([null, 'local-plugin'])
        ->and($plugins('project'))->toBe([null])
        ->and($plugins('plugin:local-plugin'))->toBe(['local-plugin'])
        // An unknown source shows everything, rather than an empty report.
        ->and($plugins('plugin:vendor-plugin'))->toEqualCanonicalizing([null, 'local-plugin'])
        ->and($filters('plugin:local-plugin'))->toBe([['All issues', 2, false], ['Project only', 1, false], ['Local Plugin', 1, true]])
        ->and($filters('nope')[0][2])->toBeTrue();
});

it('adds the plugin column to a table created without it', function(): void {
    Schema::create(LooseEndsStore::TABLE, function(Blueprint $table): void {
        $table->increments('id');
        $table->string('key');
        $table->char('fingerprint', 40);
        $table->string('section', 20);
        $table->string('severity', 20);
        $table->text('message');
        $table->text('file')->nullable();
        $table->unsignedInteger('line')->nullable();
        $table->dateTime('lastSeen');
        $table->unique(['key', 'fingerprint']);
    });

    LegacyUsage::record('project', 'Used by the project.', base_path('modules/Module.php'), 10);
    app(LegacyUsage::class)->flush();

    expect(app(LooseEndsStore::class)->usages()->pluck('key')->all())->toBe(['project'])
        // Without plugin usage, there's nothing to filter by.
        ->and(collect(LooseEndsUtility::report()['sections'])->pluck('filters')->flatten()->all())->toBe([]);
});

it('saves usage after each queue job, not only when the worker exits', function(): void {
    LegacyUsage::record('project', 'Used by the project.', base_path('modules/Module.php'), 10);

    Event::dispatch(new JobAttempted('sync', Mockery::mock(Job::class)));

    expect(Schema::hasTable(LooseEndsStore::TABLE))->toBeFalse();

    Event::dispatch(new JobAttempted('database', Mockery::mock(Job::class)));

    expect(app(LegacyUsage::class)->pending())->toBe([])
        ->and(app(LooseEndsStore::class)->usages()->pluck('key')->all())->toBe(['project']);
});

it('deletes usage marked resolved, and records it again if it’s seen again', function(): void {
    $this->actingAs(User::factory()->admin()->create());
    $usage = app(LegacyUsage::class);
    $store = app(LooseEndsStore::class);
    $record = function() use ($usage): void {
        $usage->add('craft-variable.app', '`craft.app` is used.', base_path('templates/index.twig'), 3);
        $usage->flush();
    };

    $record();
    $id = $store->usages()->sole()->id;

    $this->post(route('craft.cp.utilities.yii2-loose-ends.resolve', ['id' => $id]))->assertRedirect();

    expect(DB::table(LooseEndsStore::TABLE)->count())->toBe(0);

    $record();

    expect($store->usages())->toHaveCount(1);
});

it('drops unused category support with “Fix this” only where admin changes are allowed', function(): void {
    foreach ([DeprecatedTable::CATEGORIES, DeprecatedTable::CATEGORYGROUPS, DeprecatedTable::CATEGORYGROUPS_SITES] as $table) {
        Schema::create($table, fn(Blueprint $blueprint) => $blueprint->increments('id'));
    }

    $this->actingAs(User::factory()->admin()->create());
    $fix = fn() => $this->post(route('craft.cp.utilities.yii2-loose-ends.fix'), ['key' => 'content.categories']);

    Cms::config()->allowAdminChanges = false;
    $fix()->assertForbidden();

    expect(Schema::hasTable(DeprecatedTable::CATEGORIES))->toBeTrue();

    Cms::config()->allowAdminChanges = true;
    $fix()->assertRedirect();

    expect(Schema::hasTable(DeprecatedTable::CATEGORIES))->toBeFalse()
        ->and(Schema::hasTable(DeprecatedTable::CATEGORYGROUPS))->toBeFalse();
});

it('reports each removed general config setting that is set', function(string $method, mixed $value): void {
    app()->instance(GeneralConfig::class, LegacyGeneralConfig::create()->{$method}($value));

    expect(app(LooseEndsChecks::class)->generalConfigSettings()[0]->detail ?? '')
        ->toContain("`$method`:");
})->with(function(): iterable {
    $samples = [
        'bool' => true,
        'int' => 7,
        'string' => 'value',
        'array' => ['value'],
        'mixed' => 1234,
    ];

    foreach (new ReflectionClass(LegacyGeneralConfig::class)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->getAttributes(Deprecated::class) === [] || $method->name === 'tempAssetUploadFs') {
            continue;
        }

        $type = $method->getParameters()[0]->getType();
        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        $name = collect($types)->map(fn(ReflectionNamedType $type): string => $type->getName())->first(fn(string $name): bool => isset($samples[$name]));

        yield $method->name => [$method->name, $samples[$name]];
    }
});

it('still reports removed settings once the config is cached', function(): void {
    $state = var_export(LegacyGeneralConfig::create()->enableCsrfProtection(true), true);
    eval('$restored = ' . $state . ';');
    app()->instance(GeneralConfig::class, $restored);

    expect(app(LooseEndsChecks::class)->generalConfigSettings()[0]->detail ?? '')
        ->toContain('`enableCsrfProtection`:');
});

it('reports removed settings set by environment overrides on a core config', function(): void {
    $config = GeneralConfig::create();
    Config::set('craft.general', $config);
    app()->instance(GeneralConfig::class, $config);
    putenv('CRAFT_BUILD_ID=abc123');

    try {
        expect(app(LooseEndsChecks::class)->generalConfigSettings()[0]->detail ?? '')
            ->toContain('`buildId`:');
    } finally {
        putenv('CRAFT_BUILD_ID');
    }
});

it('reads config files without running them', function(): void {
    $configPath = sys_get_temp_dir() . '/loose-ends-config-' . uniqid();
    mkdir("$configPath/craft", recursive: true);
    file_put_contents("$configPath/craft/general.php", <<<'PHP'
        <?php
        use craft\config\GeneralConfig;
        $GLOBALS['looseEndsConfigRan'] = true;
        return GeneralConfig::create()->devMode(\Craft::$app !== null);
        PHP);
    file_put_contents("$configPath/craft/custom.php", "<?php\nreturn ['*' => ['foo' => fn() => ['bar' => 1]], 'dev' => []];");
    app()->useConfigPath($configPath);

    try {
        $findings = collect(app(LooseEndsChecks::class)->configFiles())->keyBy('key');
    } finally {
        File::deleteDirectory($configPath);
    }

    expect($GLOBALS)->not->toHaveKey('looseEndsConfigRan')
        ->and($findings->get('config.legacy-classes:general.php')?->detail)->toBe('`craft\config\GeneralConfig`, `Craft`')
        ->and($findings)->toHaveKey('config.multi-environment:custom.php')
        ->not->toHaveKey('config.legacy-classes:custom.php');
});

it('reports a Yii cache component until a Laravel cache store is configured', function(): void {
    $configPath = sys_get_temp_dir() . '/loose-ends-config-' . uniqid();
    mkdir("$configPath/craft", recursive: true);
    app()->useConfigPath($configPath);
    Config::set('craft.app', ['components' => ['cache' => ['class' => 'yii\\redis\\Cache']]]);
    Config::set('cache.default', 'file');
    $cacheStore = getenv('CACHE_STORE');
    $setCacheStore = function(string|false $value): void {
        putenv($value === false ? 'CACHE_STORE' : "CACHE_STORE=$value");

        if ($value === false) {
            unset($_ENV['CACHE_STORE'], $_SERVER['CACHE_STORE']);
        } else {
            $_ENV['CACHE_STORE'] = $_SERVER['CACHE_STORE'] = $value;
        }
    };
    $finding = fn() => collect(app(LooseEndsChecks::class)->configFiles())->firstWhere('key', 'config.yii-cache');

    try {
        $setCacheStore(false);
        $withoutStore = $finding();

        $setCacheStore('redis');
        $withEnvVar = $finding();

        $setCacheStore(false);
        Config::set('cache.default', 'redis');
        $withProviderStore = $finding();

        Config::set('cache.default', 'file');
        Config::set('craft.app', ['components' => ['cache' => ['class' => 'yii\\caching\\FileCache']]]);
        $withYiiFileCache = $finding();

        Config::set('craft.app', [
            'components' => ['cache' => ['class' => 'yii\\caching\\FileCache']],
            'web' => ['components' => ['cache' => ['class' => 'yii\\caching\\MemCache']]],
        ]);
        $withWebCache = $finding();

        Config::set('craft.app', ['components' => ['cache' => ['class' => 'yii\\caching\\FileCache', 'cachePath' => '/mnt/shared/cache']]]);
        $withSharedFileCache = $finding();

        Config::set('craft.app', ['components' => ['cache' => ['class' => 'yii\\caching\\FileCache', 'cachePath' => '@runtime/cache']]]);
        $withDefaultPathFileCache = $finding();

        Config::set('craft.app', [
            'components' => ['cache' => ['class' => 'yii\\caching\\FileCache']],
            'web' => ['components' => ['cache' => ['keyPrefix' => 'web']]],
        ]);
        $withWebKeyPrefix = $finding();

        Config::set('craft.app', [
            'runtimePath' => '/mnt/shared/runtime',
            'components' => ['cache' => ['class' => 'yii\\caching\\FileCache']],
        ]);
        $withSharedRuntimePath = $finding();

        Config::set('craft.app', ['components' => ['cache' => ['class' => 'CraftCms\\Yii2Adapter\\Cache', 'keyPrefix' => 'site']]]);
        $withAdapterCache = $finding();

        Config::set('craft.app', ['components' => ['cache' => ['class' => 'yii\\redis\\Cache']]]);
        file_put_contents("$configPath/cache.php", '<?php return [];');
        $withConfigFile = $finding();
    } finally {
        $setCacheStore($cacheStore);
        File::deleteDirectory($configPath);
    }

    expect($withoutStore?->detail)->toBe('`yii\\redis\\Cache`')
        ->and($withEnvVar)->toBeNull()
        ->and($withProviderStore)->toBeNull()
        ->and($withYiiFileCache)->toBeNull()
        ->and($withWebCache?->detail)->toBe('`yii\\caching\\MemCache`')
        ->and($withSharedFileCache?->detail)->toBe('`yii\\caching\\FileCache`')
        ->and($withDefaultPathFileCache)->toBeNull()
        ->and($withWebKeyPrefix)->toBeNull()
        ->and($withSharedRuntimePath?->detail)->toBe('`yii\\caching\\FileCache`')
        ->and($withAdapterCache)->toBeNull()
        ->and($withConfigFile)->toBeNull();
});

it('reports Craft 5 environment variables with the values their replacements need', function(array $vars, string $expected, bool $databaseConfig = true): void {
    $set = function(string $name, ?string $value): void {
        putenv($value === null ? $name : "$name=$value");

        if ($value === null) {
            unset($_ENV[$name], $_SERVER[$name]);
        } else {
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    };
    $original = array_map(fn(string $name): string|array|false|null => getenv($name) === false ? null : getenv($name), array_combine(array_keys($vars), array_keys($vars)));

    $defaultConnection = Config::get('database.default');
    $configPath = $this->app->configPath();
    $emptyConfigPath = sys_get_temp_dir() . '/craft-config-' . bin2hex(random_bytes(8));
    mkdir($emptyConfigPath);
    Config::set('database.connections.primary', Config::get("database.connections.$defaultConnection"));
    Config::set('database.default', 'primary');

    if (!$databaseConfig) {
        $this->app->useConfigPath($emptyConfigPath);
    }

    foreach ($vars as $name => $value) {
        $set($name, $value);
    }

    try {
        $detail = app(LooseEndsChecks::class)->legacyEnvVars()[0]->detail ?? '';
    } finally {
        foreach ($original as $name => $value) {
            $set($name, $value);
        }

        $this->app->useConfigPath($configPath);
        Config::set('database.default', $defaultConnection);
        rmdir($emptyConfigPath);
    }

    expect($detail)->toContain($expected);
})->with([
    'table prefix, with the underscore Craft 5 added, when `DB_PREFIX` is empty' => [
        ['CRAFT_DB_TABLE_PREFIX' => 'craft', 'DB_PREFIX' => ''],
        '`CRAFT_DB_TABLE_PREFIX` → `DB_PREFIX=craft_`',
    ],
    'driver, as the default connection with `config/database.php`' => [
        ['CRAFT_DB_DRIVER' => 'mysql', 'DB_CONNECTION' => null],
        '`CRAFT_DB_DRIVER` → `DB_CONNECTION=primary`',
    ],
    'driver, as the connection’s driver without `config/database.php`' => [
        ['CRAFT_DB_DRIVER' => 'mysql', 'DB_CONNECTION' => null],
        fn(): string => sprintf('`CRAFT_DB_DRIVER` → `DB_CONNECTION=%s`', config('database.connections.' . config('database.default') . '.driver')),
        false,
    ],
]);

it('reports sites whose base URL uses `@web`, including through an environment variable', function(): void {
    $original = getenv('LOOSE_ENDS_SITE_URL');
    putenv('LOOSE_ENDS_SITE_URL=@web');
    $_ENV['LOOSE_ENDS_SITE_URL'] = $_SERVER['LOOSE_ENDS_SITE_URL'] = '@web';

    try {
        foreach ([
            'French' => '@web/fr/',
            'German' => '$LOOSE_ENDS_SITE_URL/de/',
            'Dutch' => '$APP_URL/nl/',
            'Spanish' => '@webroot/es/',
            'Italian' => 'https://example.test/it/',
        ] as $name => $baseUrl) {
            Site::factory()->create(['name' => $name, 'baseUrl' => $baseUrl, 'enabled' => $name !== 'German']);
        }
        Sites::refreshSites();

        $findings = app(LooseEndsChecks::class)->siteBaseUrls();
    } finally {
        putenv($original === false ? 'LOOSE_ENDS_SITE_URL' : "LOOSE_ENDS_SITE_URL=$original");
        unset($_ENV['LOOSE_ENDS_SITE_URL'], $_SERVER['LOOSE_ENDS_SITE_URL']);
    }

    expect($findings)->toHaveCount(1)
        ->and(explode("\n", $findings[0]->detail))->toEqualCanonicalizing(['French: `@web/fr/`', 'German: `$LOOSE_ENDS_SITE_URL/de/`']);
});

it('reports a Craft 5 mail transport adapter until a Laravel mailer is chosen', function(): void {
    $mailMailer = getenv('MAIL_MAILER');
    putenv('MAIL_MAILER');
    unset($_ENV['MAIL_MAILER'], $_SERVER['MAIL_MAILER']);
    Config::set('mail.default', 'log');
    ProjectConfig::set('email', ['transportType' => Smtp::class, 'transportSettings' => ['host' => 'mail.example.test']]);

    try {
        new LegacyTransportCompatibility()->register(app());
        $title = app(LooseEndsChecks::class)->mailTransport()[0]->title ?? null;

        Config::set('mail.default', 'smtp');
        $afterChoosing = app(LooseEndsChecks::class)->mailTransport();
    } finally {
        if ($mailMailer !== false) {
            putenv("MAIL_MAILER=$mailMailer");
            $_ENV['MAIL_MAILER'] = $_SERVER['MAIL_MAILER'] = $mailMailer;
        }
    }

    expect($title)->toBe('Email is sent through the “SMTP” transport adapter saved in the project config.')
        ->and($afterChoosing)->toBe([]);
});

it('reports volumes with a separate Craft 5 transform filesystem until a transform disk is chosen', function(): void {
    ProjectConfig::set('volumes', [
        'uid-photos' => ['handle' => 'photos', 'fs' => 'photos', 'transformFs' => 'transforms'],
        // Volumes migrated to Craft 6 store their disk as `disk`, not `fs`
        'uid-same' => ['handle' => 'same', 'disk' => 'same', 'transformFs' => 'same'],
        'uid-chosen' => ['handle' => 'chosen', 'fs' => 'chosen', 'transformFs' => 'transforms', 'assetTransformer' => 'craft'],
        'uid-unset-env' => ['handle' => 'unsetEnv', 'fs' => 'unsetEnv', 'transformFs' => 'transforms', 'assetTransformer' => '$LOOSE_ENDS_UNSET_TRANSFORMER'],
        // The disk's deprecated asset_transformer key chooses the transformer, through the scoped disk
        'uid-disk-chosen' => ['handle' => 'diskChosen', 'disk' => 'disk-chosen-child', 'transformFs' => 'transforms'],
    ]);
    config()->set('filesystems.disks.disk-chosen', ['driver' => 'local', 'root' => storage_path('framework/testing/disk-chosen'), 'asset_transformer' => 'craft']);
    config()->set('filesystems.disks.disk-chosen-child', ['driver' => 'scoped', 'disk' => 'disk-chosen', 'prefix' => 'child']);
    Cms::config()->assets->addTransformer('craft', []);

    $finding = collect(app(LooseEndsChecks::class)->database())->firstWhere('key', 'database.volume-transform-filesystems');

    Cms::config()->assets->addTransformer('craft', ['outputDisk' => '']);
    $emptyDisk = collect(app(LooseEndsChecks::class)->database())->firstWhere('key', 'database.volume-transform-filesystems');

    Cms::config()->assets->addTransformer('craft', ['outputDisk' => 'transforms']);
    $afterChoosing = collect(app(LooseEndsChecks::class)->database())->firstWhere('key', 'database.volume-transform-filesystems');

    // The default is another craft transformer that still stores transforms on the source disk
    Cms::config()->assets->addTransformer('craft-private', ['driver' => 'craft'])->defaultTransformer('craft-private');
    $craftDefault = collect(app(LooseEndsChecks::class)->database())->firstWhere('key', 'database.volume-transform-filesystems');

    // The default's driver isn't registered, so volumes fall back to craft, which has no output disk
    Cms::config()->assets->addTransformer('craft', [])->addTransformer('imgix', ['driver' => 'imgix'])->defaultTransformer('imgix');
    $unregisteredDefault = collect(app(LooseEndsChecks::class)->database())->firstWhere('key', 'database.volume-transform-filesystems');

    // The default's driver can't be built from its settings, so volumes fall back to craft
    app(AssetTransformers::class)->extend('imgix', fn(): never => throw new InvalidAssetTransformException('The imgix driver needs a domain.'));
    $unbuildableDefault = collect(app(LooseEndsChecks::class)->database())->firstWhere('key', 'database.volume-transform-filesystems');

    // The default doesn't store transforms
    app(AssetTransformers::class)->forgetTransformers()->extend('imgix', fn(): object => new class() implements AssetTransformDriver {
        public function definition(): AssetTransformDriverDefinition
        {
            return new AssetTransformDriverDefinition();
        }

        public function transform(AssetTransformRequest $request): AssetTransformResult
        {
            return new AssetTransformResult('/imgix.jpg', 'image/jpeg');
        }
    });
    $otherDriverDefault = collect(app(LooseEndsChecks::class)->database())->firstWhere('key', 'database.volume-transform-filesystems');

    expect($finding?->detail)->toBe('photos → transforms, unsetEnv → transforms')
        ->and($emptyDisk?->detail)->toBe('photos → transforms, unsetEnv → transforms')
        ->and($afterChoosing)->toBeNull()
        ->and($craftDefault?->detail)->toBe('photos → transforms, unsetEnv → transforms')
        ->and($unregisteredDefault?->detail)->toBe('photos → transforms, unsetEnv → transforms')
        ->and($unbuildableDefault?->detail)->toBe('photos → transforms, unsetEnv → transforms')
        ->and($otherDriverDefault)->toBeNull();
});

it('doesn’t claim nothing depends on the adapter when recorded usage can’t be read', function(): void {
    Schema::partialMock()->shouldReceive('hasTable')->with(LooseEndsStore::TABLE)->andThrow(new RuntimeException('Database unavailable.'));

    expect(fn(): string => LooseEndsUtility::contentHtml())->toThrow(RuntimeException::class, 'Database unavailable.');
});

it('reports usage that couldn’t be saved, rather than claiming nothing depends on the adapter', function(): void {
    // A table without the columns the store writes makes the write fail.
    Schema::create(LooseEndsStore::TABLE, fn(Blueprint $table) => $table->increments('id'));

    // Saved by the report itself, which must then list the failure.
    LegacyUsage::record('project', 'Used by the project.', base_path('modules/Module.php'), 10);

    expect(LooseEndsUtility::contentHtml())
        ->toContain('Usage of the Yii2 adapter couldn’t be saved.')
        ->not->toContain('Your project no longer depends on the Yii2 adapter.');
});

it('shows the removal steps once nothing depends on the adapter', function(): void {
    $html = LooseEndsUtility::contentHtml();

    expect($html)
        ->toContain('Your project no longer depends on the Yii2 adapter.')
        ->toContain('php artisan craft:yii2-adapter:cleanup')
        ->toContain('composer remove craftcms/yii2-adapter');

    $this->artisan('craft:yii2-adapter:cleanup')->assertSuccessful();

    // Usage the request records after the cleanup must not create the table again.
    LegacyUsage::record('project', 'Used by the project.', base_path('modules/Module.php'), 10);
    app(LegacyUsage::class)->flush();

    expect(Schema::hasTable(LooseEndsStore::TABLE))->toBeFalse();
});
