<?php

declare(strict_types=1);

use craft\base\Event as YiiEvent;
use craft\base\Plugin;
use craft\events\RegisterComponentTypesEvent;
use craft\services\Fields as LegacyFields;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\Field\FieldTypes;
use CraftCms\Cms\Plugin\Contracts\PluginInterface;
use CraftCms\Cms\Plugin\Events\RefreshingPlugin;
use CraftCms\Cms\Plugin\Plugin as ModernPlugin;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Plugin\PluginSettings;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Tests\TestClasses\TestPlugin\src\TestPluginSettings;
use CraftCms\Yii2Adapter\Event\EventCompatibility;
use CraftCms\Yii2Adapter\Yii2ServiceProvider;

beforeEach(function(): void {
    $this->app->register(Yii2ServiceProvider::class);
});

afterEach(function(): void {
    YiiEvent::off(LegacyFields::class, LegacyFields::EVENT_REGISTER_FIELD_TYPES);
});

it('creates and runs adapter plugins through the shared plugin interface', function(): void {
    $plugins = app(Plugins::class);

    new ReflectionProperty($plugins, 'composerPluginInfo')->setValue($plugins, [
        'legacy' => [
            'class' => AdapterLifecycleTestPlugin::class,
            'handle' => 'legacy',
            'name' => 'Legacy',
            'packageName' => 'craftcms/legacy',
            'version' => '1.0.0',
            'basePath' => __DIR__,
        ],
    ]);

    $plugin = $plugins->createPlugin('legacy');

    expect($plugin)
        ->toBeInstanceOf(PluginInterface::class)
        ->toBeInstanceOf(AdapterLifecycleTestPlugin::class)
        ->and($plugin->getSettings())->toBeNull()
        ->and($plugin->getSettings())->toBeNull();

    expect(function() use ($plugin, $plugins): void {
        $plugin->bootPlugin($plugins);
        $plugin->publishAssets();
        $plugin->removeAssets();
    })->not()->toThrow(Throwable::class);
});

it('hydrates validates and saves plugin settings through the legacy service', function(?string $submitted, string $pluginClass): void {
    $plugin = $pluginClass::create([
        'handle' => 'legacy-settings',
        'name' => 'Legacy Settings',
        'basePath' => __DIR__,
        'settings' => ['foo' => 'Stored'],
    ]);
    $settings = $plugin->getSettings();
    $plugins = new craft\services\Plugins();

    expect($settings)->toBe($plugin->getSettings())
        ->and($settings->foo)->toBe('Stored');

    $saved = $plugins->savePluginSettings($plugin, ['foo' => $submitted]);

    expect($saved)->toBe($submitted !== null)
        ->and($settings->errors()->has('foo'))->toBe($submitted === null)
        ->and($plugin->getSettings())->toBe($settings)
        ->and($settings->foo)->toBe($submitted)
        ->and(app(ProjectConfig::class)->get('plugins.legacy-settings.settings'))->toBe($submitted === null ? null : [
            'bar' => null,
            'foo' => 'Submitted',
        ]);
})->with(['invalid' => null, 'valid' => 'Submitted'])
    ->with([AdapterSettingsTestPlugin::class, AdapterLegacySettingsTestPlugin::class]);

it('reconciles legacy registrations after legacy and modern plugins register types', function(): void {
    $plugins = app(Plugins::class);
    AdapterRegistrationTestPlugin::$modernTypeWasVisible = false;

    new ReflectionProperty($plugins, 'composerPluginInfo')->setValue($plugins, [
        'legacy-registration' => [
            'class' => AdapterRegistrationTestPlugin::class,
            'handle' => 'legacy-registration',
            'name' => 'Legacy registration',
            'packageName' => 'craftcms/legacy-registration',
            'version' => '1.0.0',
            'basePath' => __DIR__,
        ],
    ]);

    $compatibility = new EventCompatibility();
    $plugins->createPlugin('legacy-registration');

    $modernPlugin = AdapterModernRegistrationTestPlugin::create([
        'handle' => 'modern-registration',
        'name' => 'Modern registration',
        'packageName' => 'craftcms/modern-registration',
        'version' => '1.0.0',
    ]);
    $modernPlugin->bootPlugin($plugins);

    $compatibility->finalizeRegistrationEvents();

    expect(app(FieldTypes::class)->types())
        ->toContain(AdapterLegacyRegistrationField::class, AdapterModernRegistrationField::class)
        ->and(AdapterRegistrationTestPlugin::$modernTypeWasVisible)->toBeTrue();
});

it('lets an adapter plugin’s config() override the config it’s refreshed with', function(): void {
    $plugin = AdapterConfigTestPlugin::create([
        'handle' => 'legacy-config',
        'name' => 'Legacy Config',
        'basePath' => __DIR__,
    ]);

    $event = new RefreshingPlugin($plugin, [
        'edition' => 'standard',
        'settings' => ['foo' => 'Changed elsewhere', 'bar' => 'Stored bar'],
    ]);
    event($event);

    expect($event->config)->toBe([
        'edition' => 'standard',
        'settings' => ['foo' => 'Changed elsewhere', 'bar' => 'From config()'],
    ]);
});

class AdapterLifecycleTestPlugin extends Plugin
{
}

class AdapterConfigTestPlugin extends Plugin
{
    public static function config(): array
    {
        return ['settings' => ['bar' => 'From config()']];
    }

    protected function createSettingsModel(): PluginSettings
    {
        return new TestPluginSettings();
    }
}

class AdapterSettingsTestPlugin extends Plugin
{
    protected function createSettingsModel(): PluginSettings
    {
        return new TestPluginSettings();
    }
}

class AdapterLegacySettingsTestPlugin extends Plugin
{
    protected function createSettingsModel(): AdapterLegacySettings
    {
        return new AdapterLegacySettings();
    }
}

class AdapterLegacySettings extends craft\base\Model
{
    public ?string $foo = null;

    public ?string $bar = null;

    protected function defineRules(): array
    {
        return [
            ['foo', 'required'],
        ];
    }
}

class AdapterRegistrationTestPlugin extends Plugin
{
    public static bool $modernTypeWasVisible = false;

    public function init(): void
    {
        parent::init();

        YiiEvent::on(LegacyFields::class, LegacyFields::EVENT_REGISTER_FIELD_TYPES, function(RegisterComponentTypesEvent $event): void {
            self::$modernTypeWasVisible = in_array(AdapterModernRegistrationField::class, $event->types, true);
            $event->types[] = AdapterLegacyRegistrationField::class;
        });
    }
}

class AdapterModernRegistrationTestPlugin extends ModernPlugin
{
    #[Override]
    protected array $fieldTypes = [AdapterModernRegistrationField::class];
}

abstract class AdapterLegacyRegistrationField extends Field
{
}

abstract class AdapterModernRegistrationField extends Field
{
}
