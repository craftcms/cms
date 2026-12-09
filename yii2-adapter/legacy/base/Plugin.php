<?php

declare(strict_types=1);

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\base;

use Craft;
use craft\events\ModelEvent;
use craft\events\RegisterTemplateRootsEvent;
use craft\web\View;
use CraftCms\Cms\Plugin\Concerns\HasEditions;
use CraftCms\Cms\Plugin\Concerns\HasSettings;
use CraftCms\Cms\Plugin\Concerns\Installable;
use CraftCms\Cms\Plugin\Contracts\PluginInterface;
use CraftCms\Cms\Plugin\Plugins as PluginsService;
use CraftCms\Cms\Plugin\PluginSettings;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Yii2Adapter\Database\MigrationWrapper;
use CraftCms\Yii2Adapter\LooseEnds\LegacyUsage;
use CraftCms\Yii2Adapter\Ui\Enums\LegacyHtmlMode;
use CraftCms\Yii2Adapter\Ui\LegacyHtml;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use ReflectionClass;
use ReflectionMethod;
use yii\base\Event;
use yii\base\Module;
use Yiisoft\Translator\CategorySource;
use Yiisoft\Translator\IntlMessageFormatter;
use Yiisoft\Translator\Message\Php\MessageSource;

/**
 * Plugin is the base class for classes representing plugins in terms of objects.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 * @deprecated 6.0.0 use {@see \CraftCms\Cms\Plugin\Plugin} instead.
 */
class Plugin extends Module implements PluginInterface
{
    use PluginTrait;
    use HasEditions;
    use HasSettings {
        getSettingsResponse as private getUiSettingsResponse;
    }
    use Installable;

    /**
     * @event ModelEvent The event that is triggered before the plugin’s settings are saved.
     *
     * You may set [[\yii\base\ModelEvent::$isValid]] to `false` to prevent the plugin’s settings from saving.
     *
     * @since 3.0.16
     */
    public const string EVENT_BEFORE_SAVE_SETTINGS = 'beforeSaveSettings';

    /**
     * @event \yii\base\Event The event that is triggered after the plugin’s settings are saved.
     * @since 3.0.16
     */
    public const string EVENT_AFTER_SAVE_SETTINGS = 'afterSaveSettings';

    /**
     * Additional config the plugin should be instantiated with
     */
    public static function config(): array
    {
        return [];
    }

    /**
     * @var Model|PluginSettings|false|null The model used to store the plugin’s settings
     * @see getSettings()
     */
    private Model|PluginSettings|false|null $_settings = null;

    /**
     * @inheritdoc
     */
    public function __construct($id, $parent = null, array $config = [])
    {
        $this->handle = $id;

        // Set some things early in case there are any settings, and the settings model's
        // init() method needs to call t() or Plugin::getInstance().

        $this->t9nCategory = Arr::pull($config, 't9nCategory', $this->t9nCategory ?? $id);
        $this->sourceLanguage = Arr::pull($config, 'sourceLanguage', $this->sourceLanguage);

        if (($basePath = Arr::pull($config, 'basePath')) !== null) {
            $this->setBasePath($basePath);
        }

        // Translation category
        $pluginMessageSource = new MessageSource($this->getBasePath() . DIRECTORY_SEPARATOR . 'translations');
        $formatter = new IntlMessageFormatter();
        $category = new CategorySource(
            name: $this->t9nCategory,
            reader: $pluginMessageSource,
            formatter: $formatter,
        );

        I18N::addCategorySources($category);

        // Base template directory
        Event::on(View::class, View::EVENT_REGISTER_CP_TEMPLATE_ROOTS, function(RegisterTemplateRootsEvent $e) {
            if (is_dir($baseDir = $this->getBasePath() . DIRECTORY_SEPARATOR . 'templates')) {
                $e->roots[$this->id] = $baseDir;
            }
        });

        // Set this as the global instance of this plugin class
        static::setInstance($this);

        // Set the default controller namespace
        if (!isset($this->controllerNamespace) && ($pos = strrpos(static::class, '\\')) !== false) {
            $namespace = substr(static::class, 0, $pos);
            if (app()->runningInConsole()) {
                $this->controllerNamespace = $namespace . '\\console\\controllers';
            } else {
                $this->controllerNamespace = $namespace . '\\controllers';
            }
        }

        parent::__construct($id, $parent, $config);
    }

    /**
     * @inheritdoc
     *
     * `$version` holds the Composer manifest's version and shadows Yii's own
     * private store, so this reads the property rather than `parent`.
     *
     * @deprecated 6.0.0 read the `$version` property instead.
     */
    public function getVersion(): string
    {
        LegacyUsage::record('Plugin-getVersion', 'Calling ->getVersion() on a plugin is deprecated. The $version property should be used instead — Craft 6 plugins do not have this method.');

        return $this->version;
    }

    /**
     * @inheritdoc
     *
     * @deprecated 6.0.0 assign to the `$version` property instead.
     */
    public function setVersion($version): void
    {
        LegacyUsage::record('Plugin-setVersion', 'Calling ->setVersion() on a plugin is deprecated. The $version property should be assigned instead — Craft 6 plugins do not have this method.');

        $this->version = is_scalar($version) ? (string)$version : (string)call_user_func($version, $this);
    }

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();

        // Set $hasReadOnlyCpSettings to true if we're using the default getSettingsResponse()
        if (
            $this->hasCpSettings &&
            !$this->hasReadOnlyCpSettings &&
            (new ReflectionMethod($this, 'getSettingsResponse'))->getDeclaringClass()->name === self::class
        ) {
            $this->hasReadOnlyCpSettings = true;
        }
    }

    /** @internal */
    final public function bootPlugin(PluginsService $plugins): void
    {
    }

    /** @internal */
    final public function publishAssets(): void
    {
    }

    /** @internal */
    final public function registerPublishables(): void
    {
    }

    /** @internal */
    final public function removeAssets(): void
    {
    }

    /**
     * @inheritdoc
     */
    public function getHandle(): string
    {
        return $this->id;
    }

    /**
     * @inheritdoc
     */
    public function getSettings(): Model|PluginSettings|null
    {
        if (!isset($this->_settings)) {
            $this->_settings = $this->createSettingsModel() ?: false;
        }

        return $this->_settings ?: null;
    }

    public function getSettingsRequestClass(): ?string
    {
        return null;
    }

    /**
     * @inheritdoc
     */
    public function setSettings(array $settings): void
    {
        if (($model = $this->getSettings()) === null) {
            Log::warning('Attempting to set settings on a plugin that doesn\'t have settings: ' . $this->id);
            return;
        }

        /**
         * Not safe-only: these are the plugin's own stored settings, not user
         * input, and an attribute without a validation rule would otherwise be
         * dropped on load while saving fine.
         */
        $model->setAttributes($settings, false);
    }

    /**
     * @inheritdoc
     */
    public function getSettingsResponse(): mixed
    {
        $route = $this->settingsUrlRule();

        $response = $route !== null
            ? Craft::$app->runAction($route)
            : $this->getUiSettingsResponse();

        if ($response instanceof \craft\web\Response) {
            $response->send();
            $response = $response->getIlluminateResponse();
        }

        return $response;
    }

    /**
     * Returns the route a `registerCpUrlRules` handler claimed for this plugin's
     * settings path, if any.
     *
     * Craft 6 resolves `settings/plugins/<handle>` itself, before URL rules are
     * consulted, so a rule that would have taken precedence is honoured here.
     */
    private function settingsUrlRule(): ?string
    {
        $path = 'settings/plugins/' . $this->handle;

        foreach (Craft::$app->getUrlManager()->getCpUrlRules() as $pattern => $route) {
            // A pattern may carry a verb prefix, as in `GET settings/plugins/foo`.
            $pattern = preg_replace('/^[A-Z,]+ /', '', (string)$pattern);

            if ($pattern === $path && is_string($route)) {
                return $route;
            }
        }

        return null;
    }

    public function settingsUi(UiContext $context = new UiContext()): ?Ui
    {
        $mode = match ($context->mode) {
            ControlMode::Editable => LegacyHtmlMode::Editable,
            ControlMode::ReadOnly => LegacyHtmlMode::ReadOnly,
            ControlMode::Disabled => LegacyHtmlMode::Disabled,
        };
        $hook = $context->mode === ControlMode::Editable
            ? $this->settingsHtml(...)
            : fn(): ?string => Html::disableInputs($this->settingsHtml(...));
        $node = app(LegacyHtml::class)->capture(
            path: '__legacySettings',
            hook: $hook,
            namespace: LegacyHtml::namespace($context->namespace),
            mode: $mode,
        );

        $node?->getControl()
            ->deltaGroupAtNamespace()
            ->expandValues();

        return $node === null ? null : Ui::make([$node]);
    }

    /**
     * @inheritdoc
     */
    public function getCpNavItem(): ?array
    {
        $ret = [
            'label' => $this->name,
            'url' => $this->id,
        ];

        if (($iconPath = $this->cpNavIconPath()) !== null) {
            $ret['icon'] = $iconPath;
        }

        return $ret;
    }

    // Events
    // -------------------------------------------------------------------------

    /**
     * @inheritdoc
     */
    public function beforeSaveSettings(): bool
    {
        // Fire a 'beforeSaveSettings' event
        if ($this->hasEventHandlers(self::EVENT_BEFORE_SAVE_SETTINGS)) {
            $event = new ModelEvent();
            $this->trigger(self::EVENT_BEFORE_SAVE_SETTINGS, $event);
            return $event->isValid;
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function afterSaveSettings(): void
    {
        // Fire an 'afterSaveSettings' event
        if ($this->hasEventHandlers(self::EVENT_AFTER_SAVE_SETTINGS)) {
            $this->trigger(self::EVENT_AFTER_SAVE_SETTINGS);
        }
    }

    /**
     * Creates and returns the model used to store the plugin’s settings.
     *
     * @return Model|PluginSettings|null
     */
    protected function createSettingsModel(): Model|PluginSettings|null
    {
        return null;
    }

    /**
     * Returns the rendered settings HTML, which will be inserted into the content block on the settings page.
     *
     * @return string|null The rendered settings HTML
     */
    protected function settingsHtml(): ?string
    {
        return null;
    }

    /**
     * Returns the path to the SVG icon that should be used in the plugin’s nav item in the control panel.
     *
     * @return string|null
     * @see getCpNavItem()
     */
    protected function cpNavIconPath(): ?string
    {
        $path = $this->getBasePath() . DIRECTORY_SEPARATOR . 'icon-mask.svg';

        return is_file($path) ? $path : null;
    }

    public function getBasePath(): string
    {
        return parent::getBasePath();
    }

    public function getResourcesPath(): string
    {
        return dirname($this->getBasePath()) . '/resources';
    }

    public function getMigrationsPath(): string
    {
        $laravelPath = dirname($this->getBasePath()) . '/database/migrations';

        if (File::isDirectory($laravelPath)) {
            return $laravelPath;
        }

        $legacyPath = $this->getBasePath() . '/migrations';

        if (File::isDirectory($legacyPath)) {
            return $legacyPath;
        }

        return $laravelPath;
    }

    /** {@inheritdoc} */
    public static function create(array $config): PluginInterface
    {
        // Merge in the plugin’s dynamic config
        $config = Arr::merge($config, static::config());

        $config['class'] = static::class;

        // Load legacy Craft if it hadn't yet loaded
        app('Craft');

        return Craft::createObject($config, [$config['handle'], Craft::$app]);
    }

    public function createInstallMigration(): ?object
    {
        $path = $this->getMigrationsPath() . '/Install.php';

        if (!File::exists($path)) {
            return null;
        }

        $realPath = realpath($path);
        $migration = $this->findMigrationClassByFile($realPath);

        if ($migration !== null) {
            return $this->wrapIfNeeded($migration);
        }

        $migration = require $path;

        if (is_object($migration)) {
            return $migration;
        }

        $migration = $this->findMigrationClassByFile($realPath);

        return $migration !== null ? $this->wrapIfNeeded($migration) : null;
    }

    private function findMigrationClassByFile(string $realPath): ?string
    {
        foreach (array_reverse(get_declared_classes()) as $class) {
            if ($realPath === (new ReflectionClass($class))->getFileName()) {
                return $class;
            }
        }

        return null;
    }

    private function wrapIfNeeded(string $class): object
    {
        if (!is_a($class, Migration::class, true)) {
            return new MigrationWrapper($class);
        }

        return app()->make($class);
    }

    public static function getInstance(): PluginInterface
    {
        return parent::getInstance();
    }
}
