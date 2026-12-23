<?php

declare(strict_types=1);

namespace CraftCms\Cms\Plugin;

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Cp;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\License\License;
use CraftCms\Cms\License\LicenseInfoRefresh;
use CraftCms\Cms\Plugin\Contracts\PluginInterface;
use CraftCms\Cms\Plugin\Events\PluginDisabled;
use CraftCms\Cms\Plugin\Events\PluginDisabling;
use CraftCms\Cms\Plugin\Events\PluginEnabled;
use CraftCms\Cms\Plugin\Events\PluginEnabling;
use CraftCms\Cms\Plugin\Events\PluginInstalled;
use CraftCms\Cms\Plugin\Events\PluginInstalling;
use CraftCms\Cms\Plugin\Events\PluginRegistered;
use CraftCms\Cms\Plugin\Events\PluginSettingsSaved;
use CraftCms\Cms\Plugin\Events\PluginsLoading;
use CraftCms\Cms\Plugin\Events\PluginsRegistered;
use CraftCms\Cms\Plugin\Events\PluginUninstalled;
use CraftCms\Cms\Plugin\Events\PluginUninstalling;
use CraftCms\Cms\Plugin\Events\RefreshingPlugin;
use CraftCms\Cms\Plugin\Events\SavingPluginSettings;
use CraftCms\Cms\Plugin\Exceptions\InvalidLicenseKeyException;
use CraftCms\Cms\Plugin\Exceptions\InvalidPluginException;
use CraftCms\Cms\ProjectConfig\ConfigStorage;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Shared\Enums\LicenseKeyStatus;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use Illuminate\Cache\Repository;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use PDOException;
use ReflectionClass;
use ReflectionException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;
use UnexpectedValueException;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * @phpstan-import-type LicenseInfo from License
 *
 * @since 6.0.0
 */
#[Singleton]
class Plugins
{
    /**
     * @var array<string, array<string, mixed>> Custom plugin configurations.
     */
    public array $pluginConfigs;

    /**
     * @var bool Whether plugins have been loaded yet for this request
     */
    private bool $pluginsLoaded = false;

    /**
     * @var bool Whether plugins are in the middle of being loaded
     */
    private bool $loadingPlugins = false;

    /**
     * The plugin whose install migration is running, which isn’t loaded yet.
     */
    private ?PluginInterface $installingPlugin = null;

    /**
     * @var ?PluginInterface[] All the enabled plugins, indexed by handles
     */
    private ?array $plugins = null;

    /**
     * @var array<string, array<string, mixed>> Plugin info provided by Composer, indexed by handles
     */
    private array $composerPluginInfo;

    /**
     * @var array<string, array<string, mixed>> All of the stored info for plugins (enabled or disabled), indexed by handles
     *
     * @see getStoredPluginInfo()
     */
    private array $storedPluginInfo;

    /** @var array<string, true> Plugin handles that must be disabled per the `disabledPlugins` config setting */
    private array $forceDisabledPlugins;

    /**
     * @var string[] Cache for [[getPluginHandleByClass()]]
     */
    private array $classPluginHandles = [];

    /** @var array<string, array{hotFile: string, buildDirectory: string, input: string[]}> */
    private array $viteConfigs = [];

    /** @var array<string, string[]> */
    private array $styles = [];

    /** @var array<string, string[]> */
    private array $scripts = [];

    /** @param array<string, array<string, mixed>>|null $composerPlugins */
    public function __construct(
        private readonly Repository $cache,
        private readonly Application $app,
        Filesystem $files,
        GeneralConfig $generalConfig,
        private readonly PackageManifest $packageManifest,
        ?array $composerPlugins = null,
    ) {
        $forceDisabledPlugins = $generalConfig->safeMode ? '*' : $generalConfig->disabledPlugins;
        $this->forceDisabledPlugins = array_fill_keys(is_string($forceDisabledPlugins) ? str($forceDisabledPlugins)->explode(',')->all() : ($forceDisabledPlugins ?? []), true);

        $this->composerPluginInfo = [];

        $path = $app->basePath('vendor/craftcms/plugins.php');

        if ($composerPlugins === null && ! $files->exists($path)) {
            return;
        }

        $plugins = $composerPlugins ?? require $path;

        if (! is_array($plugins)) {
            throw new UnexpectedValueException("Plugin manifest [$path] must return an array.");
        }

        foreach ($plugins as $packageName => $plugin) {
            $plugin['packageName'] = $packageName;

            // Normalize the base path (and find the actual path, not a possibly-symlinked path)
            if (isset($plugin['basePath'])) {
                if (($basePath = realpath($plugin['basePath'])) !== false) {
                    $plugin['basePath'] = File::normalizePath($basePath);
                } else {
                    Log::warning("Invalid plugin base path: {$plugin['basePath']}", [__METHOD__]);
                    unset($plugin['basePath']);
                }
            }

            $handle = $this->normalizeHandle(Arr::pull($plugin, 'handle'));
            $this->composerPluginInfo[$handle] = $plugin;
        }
    }

    /**
     * Loads the enabled plugins.
     */
    public function loadPlugins(): void
    {
        if ($this->pluginsLoaded || $this->loadingPlugins) {
            return;
        }

        $this->ensurePluginsAreNotLaravelProviders();

        if (! Cms::isInstalled()) {
            return;
        }

        // Prevent this function from getting called twice.
        $this->loadingPlugins = true;

        event(new PluginsLoading);

        // Find all of the installed plugins
        $this->storedPluginInfo = DB::table(Table::PLUGINS)
            ->orderBy('handle')
            ->get()
            ->keyBy('handle')
            ->map(fn (object $row): ?array => $this->storedInfoFromRow($row))
            ->filter()
            ->all();

        $anyVersionsChanged = false;
        $changedMigrationsHashes = [];

        $plugins = [];

        foreach ($this->storedPluginInfo as $handle => $row) {
            // Skip disabled plugins
            if (! $row['enabled']) {
                continue;
            }

            try {
                $plugin = $this->createPlugin($handle, $row);
            } catch (InvalidPluginException) {
                $plugin = null;
            }

            if ($plugin === null) {
                continue;
            }

            $hasVersionChanged = $this->hasPluginVersionNumberChanged($plugin);

            // If the plugin’s version just changed, make sure the old version is >= the min allowed version
            if (
                $hasVersionChanged &&
                $plugin->minVersionRequired &&
                ! str_starts_with((string) $row['version'], 'dev-') &&
                ! str_ends_with((string) $row['version'], '-dev') &&
                version_compare($row['version'], $plugin->minVersionRequired, '<')
            ) {
                throw new HttpException(200, t(
                    'You need to be on at least {plugin} {version} before you can update to {plugin} {targetVersion}.',
                    [
                        'version' => $plugin->minVersionRequired,
                        'targetVersion' => $plugin->version,
                        'plugin' => $plugin->name,
                    ]));
            }

            // The column doesn’t exist until Craft’s migrations have run
            $migrationsHash = array_key_exists('migrationsHash', $row) ? $plugin->getMigrator()->getMigrationsHash() : null;
            $hasMigrationsHashChanged = $migrationsHash !== null && $migrationsHash !== $row['migrationsHash'];

            // If we're not updating, check if the plugin’s version number or migration files changed, without anything to migrate
            if (! app()->isDownForMaintenance() && ($hasVersionChanged || $hasMigrationsHashChanged) && ! $this->isPluginUpdatePending($plugin)) {
                // Update our record of the plugin’s version number and migrations
                DB::table(Table::PLUGINS)
                    ->where('id', $row['id'])
                    ->update(array_filter([
                        'version' => $plugin->version,
                        'migrationsHash' => $migrationsHash,
                        'dateUpdated' => Query::prepareDateForDb(now()),
                    ], fn ($value): bool => $value !== null));

                if ($hasMigrationsHashChanged) {
                    $this->storedPluginInfo[$handle]['migrationsHash'] = $migrationsHash;
                    $changedMigrationsHashes[$handle] = $migrationsHash;
                }

                $anyVersionsChanged = $anyVersionsChanged || $hasVersionChanged;
            }

            $plugins[$handle] = $plugin;
        }

        if ($anyVersionsChanged) {
            // Clear the license info cache, and report the new versions to the Craft API
            $this->cache->forget(License::CACHE_KEY_LICENSE_INFO);
            app(LicenseInfoRefresh::class)->queue();
        }

        $this->plugins = $plugins;

        foreach ($plugins as $plugin) {
            if ($plugin instanceof ServiceProvider) {
                $plugin->booting(fn () => $plugin->bootPlugin($this));
                $registered = $this->app->register($plugin);

                if ($registered !== $plugin) {
                    throw new InvalidPluginException($plugin->handle, 'Plugin class ['.$plugin::class.'] was already registered.');
                }
            }

            event(new PluginRegistered($plugin));
        }

        // Sort enabled plugins by their names
        $this->plugins = Collection::make($plugins)
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->all();

        $this->loadingPlugins = false;
        $this->pluginsLoaded = true;

        $this->recordMigrationsHashes($changedMigrationsHashes);

        event(new PluginsRegistered);
    }

    /**
     * Records plugins’ migration hashes in the project config after their migration files changed without anything to
     * migrate, such as when migrations were removed, so the project config stays compatible with the codebase.
     *
     * @param  array<string, string>  $hashes  Migration hashes, indexed by plugin handle
     */
    private function recordMigrationsHashes(array $hashes): void
    {
        if ($hashes === []) {
            return;
        }

        $projectConfig = app(ProjectConfig::class);

        // Don’t change a read-only project config, or write over YAML changes that haven’t been applied yet
        if ($projectConfig->readOnly || $projectConfig->areChangesPending(force: true)) {
            return;
        }

        foreach ($hashes as $handle => $hash) {
            $projectConfig->set(
                path: ProjectConfig::PATH_PLUGINS.".$handle.migrationsHash",
                value: $hash,
                message: "Update plugin migrations hash for “{$handle}”",
            );
        }
    }

    /**
     * Records the migration hashes of enabled plugins that have nothing to migrate but haven’t stored a hash yet, after
     * Craft’s migrations add the column that stores them.
     */
    public function recordMissingMigrationsHashes(): void
    {
        $projectConfig = app(ProjectConfig::class);

        foreach ($this->getAllPlugins() as $plugin) {
            // This also notices when Craft’s migrations have added the column
            if ($this->isPluginUpdatePending($plugin)) {
                continue;
            }

            $info = $this->getStoredPluginInfo($plugin->handle);

            if ($info === null || ! array_key_exists('migrationsHash', $info) || $info['migrationsHash'] !== null) {
                continue;
            }

            $hash = $plugin->getMigrator()->getMigrationsHash();
            DB::table(Table::PLUGINS)->where('handle', $plugin->handle)->update(['migrationsHash' => $hash]);
            $this->storedPluginInfo[$plugin->handle]['migrationsHash'] = $hash;

            // A read-only project config gets the hash from the environment it was exported from
            if (! $projectConfig->readOnly) {
                $projectConfig->set(
                    path: ProjectConfig::PATH_PLUGINS.".$plugin->handle.migrationsHash",
                    value: $hash,
                    message: "Update plugin migrations hash for “{$plugin->handle}”",
                );
            }
        }
    }

    /**
     * Returns the enabled plugin whose migrations are in the given directory, including a plugin whose install
     * migration is running.
     */
    public function getPluginByMigrationsPath(string $path): ?PluginInterface
    {
        $path = realpath($path);

        if ($path === false) {
            return null;
        }

        foreach ([...$this->getAllPlugins(), $this->installingPlugin] as $plugin) {
            if ($plugin !== null && realpath($plugin->getMigrationsPath()) === $path) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * Returns whether plugins have been loaded yet for this request.
     */
    public function arePluginsLoaded(): bool
    {
        return $this->pluginsLoaded;
    }

    /**
     * Returns an enabled plugin by its handle.
     *
     * @param  string  $handle  The plugin’s handle
     * @return PluginInterface|null The plugin, or null if it doesn’t exist
     */
    public function getPlugin(string $handle): ?PluginInterface
    {
        $this->loadPlugins();

        return $this->plugins[$handle] ?? null;
    }

    /**
     * Returns an enabled plugin by its package name.
     *
     * @param  string  $packageName  The plugin’s package name
     * @return PluginInterface|null The plugin, or null if it doesn’t exist
     */
    public function getPluginByPackageName(string $packageName): ?PluginInterface
    {
        $this->loadPlugins();

        return Arr::first(
            $this->plugins,
            fn (PluginInterface $plugin): bool => $plugin->packageName === $packageName,
        );
    }

    /**
     * Returns the plugin handle that contains the given class, if any.
     *
     * The plugin may not actually be installed.
     *
     * @param  class-string  $class
     * @return string|null The plugin handle, or null if it can’t be determined
     */
    public function getPluginHandleByClass(string $class): ?string
    {
        if (array_key_exists($class, $this->classPluginHandles)) {
            return $this->classPluginHandles[$class];
        }

        // Figure out the path to the folder that contains this class
        try {
            // Add a trailing slash so we don't get false positives
            $classPath = Str::finish(File::normalizePath(dirname(new ReflectionClass($class)->getFileName()), '/'), '/');
        } catch (ReflectionException) {
            return $this->classPluginHandles[$class] = null;
        }

        // Find the plugin that contains this path (if any)
        foreach ($this->composerPluginInfo as $handle => $info) {
            if (isset($info['basePath']) && str_starts_with($classPath, Str::finish(File::normalizePath($info['basePath'], '/'), '/'))) {
                return $this->classPluginHandles[$class] = $handle;
            }
        }

        return $this->classPluginHandles[$class] = null;
    }

    /**
     * Returns all the enabled plugins.
     *
     * @return PluginInterface[]
     */
    public function getAllPlugins(): array
    {
        $this->loadPlugins();

        return $this->plugins ?? [];
    }

    /**
     * Republishes all enabled plugins' public assets.
     *
     * Without an installed Craft database, such as while a Docker image is built, the enabled plugins come from the
     * project config YAML files instead.
     */
    public function publishPluginAssets(): void
    {
        $plugins = Cms::isInstalled() ? $this->getAllPlugins() : $this->pluginsEnabledInProjectConfigFiles();

        foreach ($plugins as $plugin) {
            $plugin->removeAssets();
            $plugin->publishAssets();
        }
    }

    /**
     * Registers the publishable files of the plugins that the project config YAML files enable, so `vendor:publish`
     * can publish them without a database.
     */
    public function registerPublishablesFromProjectConfigFiles(): void
    {
        foreach ($this->pluginsEnabledInProjectConfigFiles() as $plugin) {
            $plugin->registerPublishables();
        }
    }

    /**
     * Creates the Composer-installed plugins that the project config YAML files enable, without reading the database.
     *
     * @return PluginInterface[]
     */
    private function pluginsEnabledInProjectConfigFiles(): array
    {
        $yaml = new ConfigStorage()->readYaml(app(ProjectConfig::class)->folderName);
        $configs = $yaml[ProjectConfig::PATH_PLUGINS] ?? null;

        if (! is_array($configs)) {
            return [];
        }

        return Collection::make($configs)
            ->filter(fn (mixed $config, string $handle): bool => ! empty($config['enabled'])
                && is_subclass_of($this->composerPluginInfo[$handle]['class'] ?? '', Plugin::class)
                && ! $this->isPluginForceDisabled($handle))
            ->map(fn (mixed $config, string $handle): ?PluginInterface => $this->createPlugin($handle))
            ->filter()
            ->all();
    }

    /**
     * Enables a plugin by its handle.
     *
     * @param  string  $handle  The plugin’s handle
     * @return bool Whether the plugin was enabled successfully
     *
     * @throws InvalidPluginException if the plugin isn't installed
     */
    public function enablePlugin(string $handle): bool
    {
        if ($this->isPluginEnabled($handle)) {
            return true;
        }

        if (($info = $this->getStoredPluginInfo($handle)) === null) {
            throw new InvalidPluginException($handle);
        }

        if (($plugin = $this->createPlugin($handle, $info)) === null) {
            throw new InvalidPluginException($handle);
        }

        event(new PluginEnabling($plugin));

        // Enable the plugin in the project config
        app(ProjectConfig::class)->set(
            path: ProjectConfig::PATH_PLUGINS.'.'.$handle.'.enabled',
            value: true,
            message: "Enable plugin “{$handle}”"
        );

        $this->storedPluginInfo[$handle]['enabled'] = true;
        $plugin->publishAssets();

        event(new PluginEnabled($plugin));
        app(LicenseInfoRefresh::class)->queue();

        return true;
    }

    /**
     * Disables a plugin by its handle.
     *
     * @param  string  $handle  The plugin’s handle
     * @return bool Whether the plugin was disabled successfully
     *
     * @throws InvalidPluginException if the plugin isn’t installed
     */
    public function disablePlugin(string $handle): bool
    {
        if (! $this->isPluginInstalled($handle)) {
            throw new InvalidPluginException($handle);
        }

        if (! $this->isPluginEnabled($handle)) {
            return true;
        }

        if (($plugin = $this->enabledPlugin($handle)) === null) {
            throw new InvalidPluginException($handle);
        }

        event(new PluginDisabling($plugin));

        // Disable the plugin in the project config
        app(ProjectConfig::class)->set(
            ProjectConfig::PATH_PLUGINS.'.'.$handle.'.enabled',
            false,
            "Disable plugin “{$handle}”"
        );

        $this->storedPluginInfo[$handle]['enabled'] = false;
        $plugin->removeAssets();

        event(new PluginDisabled($plugin));
        app(LicenseInfoRefresh::class)->queue();

        return true;
    }

    /**
     * Installs a plugin by its handle.
     *
     * @param  string  $handle  The plugin’s handle
     * @param  string|null  $edition  The plugin’s edition
     * @return bool Whether the plugin was installed successfully.
     *
     * @throws InvalidPluginException if the plugin doesn’t exist
     * @throws Throwable if reasons
     */
    public function installPlugin(string $handle, ?string $edition = null): bool
    {
        $this->loadPlugins();

        if ($this->getStoredPluginInfo($handle) !== null) {
            return true;
        }

        // Temporarily allow changes to the project config even if it's supposed to be read only
        $projectConfig = app(ProjectConfig::class);
        $readOnly = $projectConfig->readOnly;
        $projectConfig->readOnly = false;

        try {
            $configKey = ProjectConfig::PATH_PLUGINS.'.'.$handle;

            $plugin = $this->createPlugin($handle);

            if ($plugin === null) {
                throw new InvalidPluginException($handle);
            }

            // Set the edition
            $edition ??= $projectConfig->get($configKey.'.edition');

            $editions = $plugin::editions();

            if ($edition === null || ! in_array($edition, $editions, true)) {
                $edition = reset($editions);
            }

            $plugin->edition = $edition;

            event(new PluginInstalling($plugin));

            DB::beginTransaction();

            try {
                // Make sure the plugin doesn't have a row in the `plugins` or `migrations` tables first, just in case
                DB::table(Table::PLUGINS)->where('handle', $handle)->delete();

                DB::table(Table::MIGRATIONS)
                    ->where('track', "plugin:$handle")
                    ->delete();

                $pluginId = DB::table(Table::PLUGINS)->insertGetId([
                    'handle' => $handle,
                    'version' => $plugin->version,
                    'schemaVersion' => $plugin->schemaVersion,
                    'migrationsHash' => $plugin->getMigrator()->getMigrationsHash(),
                    'installDate' => $now = Query::prepareDateForDb(now()),
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid' => Str::uuid(),
                ]);

                $this->installingPlugin = $plugin;

                try {
                    $plugin->install();
                } finally {
                    $this->installingPlugin = null;
                }

                DB::commitSchemaChanges();
            } catch (Throwable $e) {
                try {
                    DB::rollBack();
                } catch (PDOException $e) {
                    // Implicitly committed.
                }

                if (DB::isMysql()) {
                    // Explicitly remove the plugins row just in case the transaction was implicitly committed
                    DB::table(Table::PLUGINS)->where('handle', $handle)->delete();
                }

                throw $e;
            }

            // Add the plugin to the project config
            $projectConfig->set(
                path: $configKey,
                value: array_filter([
                    'edition' => $edition,
                    'enabled' => true,
                    'schemaVersion' => $plugin->schemaVersion,
                    'migrationsHash' => $plugin->getMigrator()->getMigrationsHash(),
                    // Recorded by the plugin’s install migration
                    'configMigrations' => $projectConfig->get("$configKey.configMigrations"),
                ], fn ($value): bool => $value !== null),
                message: "Install plugin “{$handle}”",
            );

            $this->storedPluginInfo[$handle] = $this->storedInfoFromRow(
                DB::table(Table::PLUGINS)->where('id', $pluginId)->first(),
            );
            $plugin->publishAssets();

            event(new PluginInstalled($plugin));
            app(LicenseInfoRefresh::class)->queue();

            return true;
        } finally {
            $projectConfig->readOnly = $readOnly;
        }
    }

    /**
     * Uninstalls a plugin by its handle.
     *
     * @param  string  $handle  The plugin’s handle
     * @param  bool  $force  Whether to force the plugin uninstallation, even if it is disabled, its
     *                       `uninstall()` method returns `false`, or its files aren’t present
     * @return bool Whether the plugin was uninstalled successfully
     *
     * @throws InvalidPluginException if the plugin doesn’t exist
     * @throws Throwable if reasons
     */
    public function uninstallPlugin(string $handle, bool $force = false): bool
    {
        $this->loadPlugins();

        if (! $this->isPluginInstalled($handle)) {
            return true;
        }

        $enabled = $this->isPluginEnabled($handle);

        if (! $enabled && ! $force) {
            // Don't allow uninstalling disabled plugins, because that could be buggy
            // if the plugin was composer-updated while disabled, and its uninstall()
            // function is out of sync with what's actually in the database
            throw new InvalidPluginException($handle, 'Uninstalling disabled plugins is not allowed.');
        }

        // Temporarily allow changes to the project config even if it's supposed to be read only
        $projectConfig = app(ProjectConfig::class);
        $readOnly = $projectConfig->readOnly;
        $projectConfig->readOnly = false;

        try {
            if (($plugin = $enabled ? $this->enabledPlugin($handle) : null) === null && ! $force) {
                throw new InvalidPluginException($handle);
            }

            if ($plugin) {
                event(new PluginUninstalling($plugin));
            }

            DB::beginTransaction();
            try {
                // Let the plugin uninstall itself first
                if ($plugin && $enabled) {
                    try {
                        $plugin->uninstall();
                    } catch (Throwable $e) {
                        if (! $force) {
                            throw $e;
                        }
                    }
                }

                // Clean up the plugins and migrations tables
                $info = $this->getStoredPluginInfo($handle);
                if ($info !== null) {
                    DB::table(Table::PLUGINS)->delete($info['id']);
                }

                DB::table(Table::MIGRATIONS)
                    ->where('track', "plugin:$handle")
                    ->delete();

                DB::commitSchemaChanges();
            } catch (Throwable $e) {
                DB::rollBack();
                throw $e;
            }

            // Remove the plugin from the project config
            if ($projectConfig->get(ProjectConfig::PATH_PLUGINS.'.'.$handle, true)) {
                $projectConfig->remove(ProjectConfig::PATH_PLUGINS.'.'.$handle, "Uninstall the “{$handle}” plugin");
            }

            unset($this->storedPluginInfo[$handle]);

            if ($plugin) {
                $plugin->removeAssets();
                event(new PluginUninstalled($plugin));
            }

            app(LicenseInfoRefresh::class)->queue();

            return true;
        } finally {
            $projectConfig->readOnly = $readOnly;
        }
    }

    /**
     * Switches a plugin’s edition.
     *
     * @param  string  $handle  The plugin’s handle
     * @param  string  $edition  The plugin’s edition
     *
     * @throws InvalidPluginException if the plugin doesn’t exist
     * @throws InvalidArgumentException if $edition is invalid
     * @throws Throwable if reasons
     */
    public function switchEdition(string $handle, string $edition): void
    {
        $info = $this->getPluginInfo($handle);

        /** @var class-string<PluginInterface> $class */
        $class = $info['class'];

        if (! in_array($edition, $class::editions(), true)) {
            throw new InvalidArgumentException('Invalid plugin edition: '.$edition);
        }

        // Update the project config
        app(ProjectConfig::class)->set(
            path: ProjectConfig::PATH_PLUGINS.'.'.$handle.'.edition',
            value: $edition,
            message: "Switch edition for plugin “{$handle}”",
        );

        if (isset($this->storedPluginInfo[$handle])) {
            $this->storedPluginInfo[$handle]['edition'] = $edition;
        }

        // If it's installed, update the instance and our locally stored info
        $plugin = $this->getPlugin($handle);

        if ($plugin !== null) {
            $plugin->edition = $edition;
        }

    }

    /**
     * Saves a plugin’s settings.
     *
     * @param  PluginInterface  $plugin  The plugin
     * @param  array<string, mixed>  $settings  The plugin’s new settings
     * @return bool Whether the plugin’s settings were saved successfully
     */
    public function savePluginSettings(PluginInterface $plugin, array $settings): bool
    {
        if (is_null($pluginSettings = $plugin->getSettings())) {
            return false;
        }

        // Save the settings on the plugin
        $pluginSettings->setAttributes($settings);

        // Validate them, now that it's a model
        if ($pluginSettings->validate() === false) {
            return false;
        }

        event($event = new SavingPluginSettings($plugin));

        if (! $event->isValid) {
            return false;
        }

        if (! $plugin->beforeSaveSettings()) {
            return false;
        }

        // Update the plugin’s settings in the project config, keeping the stored values of
        // settings that are overridden by config/craft/<handle>.php
        $projectConfig = app(ProjectConfig::class);
        $path = ProjectConfig::PATH_PLUGINS.'.'.$plugin->handle.'.settings';
        $overrides = Config::get("craft.$plugin->handle", []);

        $projectConfig->set(
            path: $path,
            value: [
                ...array_diff_key(ProjectConfigHelper::packAssociativeArrays($pluginSettings->validationData()), $overrides),
                ...array_intersect_key($projectConfig->get($path) ?? [], $overrides),
            ],
            message: "Change settings for plugin “{$plugin->handle}”",
        );

        $plugin->afterSaveSettings();

        event(new PluginSettingsSaved($plugin));

        return true;
    }

    /**
     * Returns whether the given plugin’s version number has changed from what we have recorded in the database.
     *
     * @param  PluginInterface  $plugin  The plugin
     * @return bool Whether the plugin’s version number has changed from what we have recorded in the database
     */
    public function hasPluginVersionNumberChanged(PluginInterface $plugin): bool
    {
        $this->loadPlugins();

        if (($info = $this->getStoredPluginInfo($plugin->handle)) === null) {
            return false;
        }

        return $plugin->version !== $info['version'];
    }

    /**
     * Returns whether the given plugin has migrations to run, or its schema version is greater than the record we have
     * in the database.
     *
     * The migration table is only checked when the plugin’s migration files changed since they last ran.
     *
     * @param  PluginInterface  $plugin  The plugin
     */
    public function isPluginUpdatePending(PluginInterface $plugin): bool
    {
        $this->loadPlugins();

        if (($info = $this->getStoredPluginInfo($plugin->handle)) === null) {
            return false;
        }

        if (version_compare($plugin->schemaVersion, $info['schemaVersion'], '>')) {
            return true;
        }

        // The column doesn’t exist until Craft’s own migrations have run, which can include converting a Craft 5
        // migrations table to the format the migrator reads
        if (! array_key_exists('migrationsHash', $info)) {
            if (! Schema::hasColumn(Table::PLUGINS, 'migrationsHash')) {
                return false;
            }

            // Craft’s migrations added the column after the plugins loaded, so no hash is stored yet
            $this->storedPluginInfo[$plugin->handle]['migrationsHash'] = null;
        }

        $migrator = $plugin->getMigrator();

        return ($info['migrationsHash'] ?? null) !== $migrator->getMigrationsHash()
            && $migrator->getPendingMigrations() !== [];
    }

    /**
     * Returns whether a given plugin is installed (even if it's disabled).
     *
     * @param  string  $handle  The plugin handle
     */
    public function isPluginInstalled(string $handle): bool
    {
        $this->loadPlugins();

        return isset($this->storedPluginInfo[$handle]);
    }

    /**
     * Returns whether a given plugin is installed and enabled.
     *
     * @param  string  $handle  The plugin handle
     */
    public function isPluginEnabled(string $handle): bool
    {
        $this->loadPlugins();

        return $this->storedPluginInfo[$handle]['enabled'] ?? false;
    }

    /**
     * Returns whether a given plugin is installed but disabled.
     *
     * @param  string  $handle  The plugin handle
     */
    public function isPluginDisabled(string $handle): bool
    {
        return ! $this->isPluginEnabled($handle) && $this->isPluginInstalled($handle);
    }

    /**
     * Returns the stored info for a given plugin.
     *
     * @param  string  $handle  The plugin handle
     * @return array<string, mixed>|null The stored info, if there is any
     */
    public function getStoredPluginInfo(string $handle): ?array
    {
        $this->loadPlugins();

        return $this->storedPluginInfo[$handle] ?? null;
    }

    /**
     * Updates a plugin’s stored version, schema version, and migrations hash to match what’s Composer-installed.
     */
    public function updatePluginVersionInfo(PluginInterface $plugin): void
    {
        $migrationsHash = $plugin->getMigrator()->getMigrationsHash();

        DB::table(Table::PLUGINS)
            ->where('handle', $plugin->handle)
            ->update([
                'version' => $plugin->version,
                'schemaVersion' => $plugin->schemaVersion,
                'migrationsHash' => $migrationsHash,
                'dateUpdated' => Query::prepareDateForDb(now()),
            ]);

        // Update our cache of the versions
        $this->loadPlugins();
        if (isset($this->storedPluginInfo[$plugin->handle])) {
            $this->storedPluginInfo[$plugin->handle]['version'] = $plugin->version;
            $this->storedPluginInfo[$plugin->handle]['schemaVersion'] = $plugin->schemaVersion;
            $this->storedPluginInfo[$plugin->handle]['migrationsHash'] = $migrationsHash;
        }

        $projectConfig = app(ProjectConfig::class);

        // A read-only project config gets these from the environment it was exported from
        if (! $projectConfig->readOnly) {
            $path = ProjectConfig::PATH_PLUGINS.".$plugin->handle";
            $projectConfig->set(
                path: "$path.schemaVersion",
                value: $plugin->schemaVersion,
                message: "Update plugin schema version for “{$plugin->handle}”",
            );
            $projectConfig->set(
                path: "$path.migrationsHash",
                value: $migrationsHash,
                message: "Update plugin migrations hash for “{$plugin->handle}”",
            );
        }

        // Clear the license info cache, and report the new version to the Craft API
        $this->cache->forget(License::CACHE_KEY_LICENSE_INFO);
        app(LicenseInfoRefresh::class)->queue();
    }

    /**
     * Returns the Composer-supplied info
     *
     * @param  string|null  $handle  The plugin handle. If null is passed, info for all Composer-installed plugins will be returned.
     * @return array<string, array<string, mixed>>|array<string, mixed>|null The plugin info, or null if an unknown handle was passed.
     */
    public function getComposerPluginInfo(?string $handle = null): ?array
    {
        if ($handle === null) {
            return $this->composerPluginInfo;
        }

        return $this->composerPluginInfo[$handle] ?? null;
    }

    /**
     * Creates and returns a new plugin instance based on its handle.
     *
     * @param  string  $handle  The plugin’s handle
     * @param  array<string, mixed>|null  $info  The plugin’s stored info, if any
     *
     * @throws InvalidPluginException if $handle is invalid
     */
    public function createPlugin(string $handle, ?array $info = null): ?PluginInterface
    {
        if (! isset($this->composerPluginInfo[$handle])) {
            throw new InvalidPluginException($handle);
        }

        $config = $this->composerPluginInfo[$handle];

        if (isset($config['aliases'])) {
            foreach ($config['aliases'] as $alias => $path) {
                Aliases::set($alias, $path);
            }

            unset($config['aliases']);
        }

        /** @var class-string<PluginInterface>|class-string<object> $class */
        $class = $config['class'];

        // Make sure the class exists and it implements PluginInterface
        if (! is_subclass_of($class, PluginInterface::class)) {
            return null;
        }

        // Is it installed?
        if ($info !== null) {
            $config['isInstalled'] = true;
            $config = [...$config, ...$this->storedPluginConfig($handle, $class, $info)];

            // Merge in the custom config, if there is one
            if (isset($this->pluginConfigs[$handle])) {
                $config = Arr::merge($config, $this->pluginConfigs[$handle]);
            }
        }

        $config['handle'] = $handle;

        return $class::create($config);
    }

    /**
     * Returns the edition and settings an installed plugin gets from its stored info and `config/craft/<handle>.php`.
     *
     * @param  class-string<PluginInterface>  $class
     * @param  array<string, mixed>  $info  The plugin’s stored info
     * @return array{edition: string, settings?: array<string, mixed>}
     */
    private function storedPluginConfig(string $handle, string $class, array $info): array
    {
        $edition = $info['edition'] ?? 'standard';
        $editions = $class::editions();
        $config = ['edition' => in_array($edition, $editions, true) ? $edition : Arr::first($editions)];

        $settingsInput = Config::get("craft.$handle", []);

        if (! is_array($settingsInput)) {
            throw new InvalidArgumentException("Configuration [craft.$handle] must be an array; got ".get_debug_type($settingsInput).'.');
        }

        $settings = array_merge(
            $info['settings'] ?? [],
            $settingsInput,
        );

        if ($settings !== []) {
            $config['settings'] = $settings;
        }

        return $config;
    }

    /**
     * Reloads installed plugins’ project config, and gives the loaded plugins their current editions and settings.
     *
     * Long-lived processes, such as Octane workers and queue workers, call this before each operation, since another
     * process may have changed them. Plugins are only loaded once per process, so a plugin enabled, disabled, installed,
     * or uninstalled since then stays loaded or unloaded until the process restarts.
     *
     * @internal
     */
    public function refreshPlugins(): void
    {
        if (! $this->pluginsLoaded) {
            return;
        }

        foreach ($this->storedPluginInfo as $handle => $info) {
            $info = $this->withPluginConfigData($info);

            if ($info === null) {
                unset($this->storedPluginInfo[$handle]);
            } else {
                $this->storedPluginInfo[$handle] = $info;
            }
        }

        foreach ($this->plugins ?? [] as $handle => $plugin) {
            if (! isset($this->storedPluginInfo[$handle])) {
                continue;
            }

            $config = $this->storedPluginConfig($handle, $plugin::class, $this->storedPluginInfo[$handle]);

            if (isset($this->pluginConfigs[$handle])) {
                $config = Arr::merge($config, $this->pluginConfigs[$handle]);
            }

            // Plugin classes can add to the config they're created with, such as Yii adapter plugins' config()
            event($event = new RefreshingPlugin($plugin, $config));
            $config = $event->config;

            $plugin->edition = $config['edition'];

            // Updated in place, like Plugin::create() sets them, so code that kept the settings model sees the changes
            if (isset($config['settings']) && $plugin->getSettings() !== null) {
                $plugin->setSettings($config['settings']);
            }
        }
    }

    /**
     * Returns info about all of the plugins we can find, whether they’re installed or not.
     */
    /** @return Collection<string, array<string, mixed>> */
    public function getAllPluginInfo(): Collection
    {
        $this->loadPlugins();

        return Collection::make($this->composerPluginInfo)
            ->keys()
            ->mapWithKeys(fn (string $handle): array => [$handle => $this->getPluginInfo($handle)])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);
    }

    /**
     * Returns info about a plugin, whether it's installed or not.
     *
     * @param  string  $handle  The plugin’s handle
     *
     * @throws InvalidPluginException if the plugin isn't Composer-installed
     */
    /** @return array<string, mixed> */
    public function getPluginInfo(string $handle): array
    {
        if (! isset($this->composerPluginInfo[$handle])) {
            throw new InvalidPluginException($handle);
        }

        $pluginInfo = $this->getStoredPluginInfo($handle);

        // Get the plugin if it's enabled. A plugin disabled or uninstalled
        // during this request is still loaded, so check its stored state too.
        $plugin = $this->isPluginEnabled($handle) ? $this->enabledPlugin($handle) : null;

        $info = array_merge([
            'developer' => null,
            'developerUrl' => null,
            'description' => null,
            'documentationUrl' => null,
        ], $this->composerPluginInfo[$handle]);

        $edition = $pluginInfo['edition'] ?? 'standard';
        if ($plugin) {
            $editions = $plugin::editions();
            if (! in_array($edition, $editions, true)) {
                $edition = reset($editions);
            }
        } else {
            $editions = ['standard'];
        }

        $info['isInstalled'] = $installed = $pluginInfo !== null;
        $info['isEnabled'] = $this->isPluginEnabled($handle);
        $info['isForceDisabled'] = $this->isPluginForceDisabled($handle);
        $info['private'] = str_starts_with($handle, '_');
        $info['moduleId'] = $handle;
        $info['edition'] = $edition;
        $info['hasMultipleEditions'] = count($editions) > 1;
        $info['hasCpSettings'] = $plugin->hasCpSettings ?? false;
        $info['hasReadOnlyCpSettings'] = $plugin->hasReadOnlyCpSettings ?? false;
        $info['licenseKey'] = $pluginInfo['licenseKey'] ?? null;
        $info['iconSvg'] = $this->getPluginIconSvg($handle);

        $licenseInfo = $this->getPluginLicenseInfo($handle);
        $info['licenseId'] = $licenseInfo['id'] ?? null;
        $info['licensedEdition'] = $licenseInfo['edition'] ?? null;
        $info['licenseKeyStatus'] = $licenseInfo['status'] ?? LicenseKeyStatus::Unknown->value;
        $info['licenseIssues'] = $this->calculateLicenseIssues($pluginInfo, $licenseInfo);

        // Plugin store
        $info['pluginStoreUrl'] = $info['private'] ? null : cp_url('plugin-store/'.$handle);
        $info['buyUrl'] = $info['private'] ? null : cp_url('plugin-store/buy/'.$handle.'/'.$info['edition']);

        $info['isTrial'] = (
            $installed &&
            (
                $info['licenseKeyStatus'] === LicenseKeyStatus::Trial->value ||
                (
                    $info['licenseKeyStatus'] === LicenseKeyStatus::Valid->value &&
                    ! empty($info['licensedEdition'])
                    && $info['licensedEdition'] !== $edition
                )
            )
        );

        // An upgrade is available if the plugin is in trial or licensed to less than the best edition
        $info['upgradeAvailable'] = (
            $info['isTrial'] ||
            (
                $info['hasMultipleEditions'] &&
                (
                    (! empty($info['licensedEdition']) && $info['licensedEdition'] !== end($editions)) ||
                    ($pluginInfo['edition'] ?? 'standard') !== end($editions)
                )
            )
        );

        return $info;
    }

    /**
     * Returns whether a plugin has licensing issues.
     */
    public function hasIssues(string $handle): bool
    {
        return ! empty($this->getLicenseIssues($handle));
    }

    /**
     * Returns any issues with a plugin license.
     *
     * The response will be an array containing a combination of these strings:
     *
     * - `wrong_edition` – if the current edition isn't the licensed one, and
     *   testing editions isn't allowed
     * - `mismatched` – if the license key is tied to a different Craft license
     * - `astray` – if the installed version is greater than the highest version
     *   the license is allowed to run
     * - `required` – if no license key is present but one is required
     * - `invalid` – if a license key is present but it’s invalid
     *
     *
     * @return string[]
     */
    public function getLicenseIssues(string $handle): array
    {
        return $this->calculateLicenseIssues($this->getStoredPluginInfo($handle), $this->getPluginLicenseInfo($handle));
    }

    /**
     * @param  array<string, mixed>|null  $pluginInfo
     * @param  (LicenseInfo&array{status: string})|null  $licenseInfo
     * @return string[]
     */
    private function calculateLicenseIssues(?array $pluginInfo, ?array $licenseInfo): array
    {
        if ($pluginInfo === null) {
            return [];
        }

        $status = $licenseInfo['status'] ?? LicenseKeyStatus::Unknown->value;

        if ($status === LicenseKeyStatus::Unknown->value) {
            // Either we don't know yet, or the plugin is free
            return [];
        }

        $issues = [];

        // Make sure they're allowed to run the current edition
        $canTestEditions = Edition::canTest();
        if (
            ! $canTestEditions &&
            isset($pluginInfo['edition'], $licenseInfo['edition']) &&
            $pluginInfo['edition'] !== $licenseInfo['edition']
        ) {
            $issues[] = 'wrong_edition';
        }

        // General license issues
        switch ($status) {
            case LicenseKeyStatus::Trial->value:
                if (! $canTestEditions) {
                    $issues[] = empty($pluginInfo['licenseKey']) ? 'required' : 'no_trials';
                }
                break;
            case LicenseKeyStatus::Invalid->value:
            case LicenseKeyStatus::Mismatched->value:
            case LicenseKeyStatus::Astray->value:
                $issues[] = $status;
                break;
        }

        return $issues;
    }

    /**
     * Returns a plugin’s SVG icon.
     *
     * @param  string  $handle  The plugin’s handle
     * @return string The given plugin’s SVG icon
     */
    public function getPluginIconSvg(string $handle): string
    {
        return file_get_contents($this->pluginIconPath($handle) ?? Icons::resolveIconPath('default-plugin'));
    }

    /**
     * Returns whether a plugin has its own SVG icon, rather than the default one {@see getPluginIconSvg()} falls back to.
     *
     * @param  string  $handle  The plugin’s handle
     */
    public function hasPluginIcon(string $handle): bool
    {
        return $this->pluginIconPath($handle) !== null;
    }

    /**
     * Returns the path to a plugin’s own `icon.svg`, if it has one.
     */
    private function pluginIconPath(string $handle): ?string
    {
        $basePaths = [];

        // If it's installed, let the plugin say where it lives
        if (($plugin = $this->getPlugin($handle)) !== null) {
            $basePaths[] = $plugin->getBasePath();
            $basePaths[] = $plugin->getResourcesPath();
        }

        if (($basePath = $this->composerPluginInfo[$handle]['basePath'] ?? false) !== false) {
            $basePath = Aliases::get($basePath);
            $basePaths[] = $basePath;
            $basePaths[] = dirname($basePath).'/resources';
        }

        $basePath = Arr::first(
            array_unique($basePaths),
            fn (string $basePath): bool => is_file($basePath.'/icon.svg') && File::isSvg($basePath.'/icon.svg'),
        );

        return $basePath === null ? null : $basePath.'/icon.svg';
    }

    /**
     * Returns the license key stored for a given plugin, if it was purchased through the Store.
     *
     * @param  string  $handle  The plugin’s handle
     * @return string|false|null The plugin’s license key, `false` if it’s set to a non-existent environment variable, or `null` if it isn’t known
     *
     * @throws InvalidLicenseKeyException
     */
    public function getPluginLicenseKey(string $handle): string|false|null
    {
        $storedLicenseKey = $this->getStoredPluginInfo($handle)['licenseKey'] ?? null;
        $licenseKey = Env::parse($storedLicenseKey);

        // also check if pc has the license key
        if ($licenseKey === null) {
            $pcPlugins = app(ProjectConfig::class)->get(ProjectConfig::PATH_PLUGINS);
            $licenseKey = Env::parse($pcPlugins[$handle]['licenseKey'] ?? null);
        }

        if ($licenseKey === null && is_string($storedLicenseKey) && str_starts_with($storedLicenseKey, '$')) {
            return false;
        }

        return $this->normalizePluginLicenseKey($licenseKey);
    }

    /**
     * Sets a plugin’s license key.
     *
     * Note this should *not* be used to store license keys generated by third party stores.
     *
     * @param  string  $handle  The plugin’s handle
     * @param  string|null  $licenseKey  The plugin’s license key
     * @return bool Whether the license key was updated successfully
     *
     * @throws InvalidPluginException if the plugin isn't installed
     * @throws InvalidLicenseKeyException if $licenseKey is invalid
     */
    public function setPluginLicenseKey(string $handle, ?string $licenseKey = null): bool
    {
        // Validate the license key
        $normalizedLicenseKey = $this->normalizePluginLicenseKey($licenseKey);

        // If the license key is set to an empty environment variable, set the environment variable's value
        $oldLicenseKey = $this->getStoredPluginInfo($handle)['licenseKey'] ?? null;
        // https://github.com/craftcms/cms/issues/12687 - check if the .env file exists first
        if (
            preg_match('/^\$(\w+)$/', (string) $oldLicenseKey, $matches) &&
            in_array(Env::get($matches[1]), ['', null], true) &&
            Env::variableExists($matches[1], app()->environmentFilePath())
        ) {
            Env::writeVariable($matches[1], $normalizedLicenseKey, app()->environmentFilePath());
        } else {
            // Set the plugin's license key in the project config
            app(ProjectConfig::class)->set(
                path: sprintf('%s.%s.licenseKey', ProjectConfig::PATH_PLUGINS, $handle),
                value: $normalizedLicenseKey,
                message: "Set license key for plugin “{$handle}”",
            );

            // Update our cache of it
            $this->loadPlugins();
            if (isset($this->storedPluginInfo[$handle])) {
                $this->storedPluginInfo[$handle]['licenseKey'] = $normalizedLicenseKey;
            }
        }

        // Clear the license info cache
        $this->cache->forget(License::CACHE_KEY_LICENSE_INFO);

        return true;
    }

    /**
     * Normalizes a plugin license key.
     *
     *
     * @throws InvalidLicenseKeyException
     */
    public function normalizePluginLicenseKey(?string $licenseKey = null): ?string
    {
        if (empty($licenseKey)) {
            return null;
        }

        if (str_starts_with($licenseKey, '$')) {
            return $licenseKey;
        }

        // Normalize to just uppercase numbers/letters
        $licenseKey = mb_strtoupper($licenseKey);
        $licenseKey = preg_replace('/[^A-Z0-9]/', '', $licenseKey);

        if (strlen((string) $licenseKey) !== 24) {
            // Invalid key
            throw new InvalidLicenseKeyException($licenseKey);
        }

        return $licenseKey;
    }

    /**
     * Returns the license key status of a given plugin.
     *
     * @param  string  $handle  The plugin’s handle
     */
    public function getPluginLicenseKeyStatus(string $handle): LicenseKeyStatus
    {
        if ($this->getStoredPluginInfo($handle) === null) {
            return LicenseKeyStatus::Unknown;
        }

        return LicenseKeyStatus::tryFrom($this->getPluginLicenseInfo($handle)['status'] ?? '') ?? LicenseKeyStatus::Unknown;
    }

    /** @return (LicenseInfo&array{status: string})|null */
    private function getPluginLicenseInfo(string $handle): ?array
    {
        /** @var array<string, LicenseInfo> $licenseInfo */
        $licenseInfo = $this->cache->get(License::CACHE_KEY_LICENSE_INFO, []);
        $info = $licenseInfo[Str::start($handle, 'plugin-')] ?? null;

        if ($info !== null && $info['status'] instanceof LicenseKeyStatus) {
            $info['status'] = $info['status']->value;
        }

        return $info;
    }

    /** @param array{hotFile: string, buildDirectory: string, input: string[]} $config */
    public function addViteConfig(string $handle, array $config): void
    {
        $this->viteConfigs[$handle] = $config;
    }

    public function addStyle(string $handle, string $path): void
    {
        $this->styles[$handle] ??= [];
        $this->styles[$handle][] = $path;
    }

    public function addScript(string $handle, string $path): void
    {
        $this->scripts[$handle] ??= [];
        $this->scripts[$handle][] = $path;
    }

    public function getAssetsHtml(): string
    {
        $html = '';

        foreach ($this->viteConfigs as $config) {
            $html .= Cp::viteTags(array_values($config['input']), $this->vite($config));
        }

        foreach ($this->styles as $styles) {
            foreach ($styles as $style) {
                $html .= '<link rel="stylesheet" href="'.$style.'">';
            }
        }

        foreach ($this->scripts as $scripts) {
            foreach ($scripts as $script) {
                $html .= '<script src="'.$script.'" defer></script>';
            }
        }

        return $html;
    }

    /**
     * Returns a hash of the Vite manifests of the builds {@see getAssetsHtml()} loads, which changes whenever one is
     * republished.
     *
     * Like {@see Vite::manifestHash()}, it leaves out builds served by a running dev server and ones that aren't
     * published, and returns `null` when that leaves none.
     */
    public function getViteManifestHash(): ?string
    {
        $hashes = array_filter(array_map(fn (array $config) => $this->vite($config)->manifestHash(), $this->viteConfigs));

        return $hashes === [] ? null : md5(implode(',', $hashes));
    }

    /** @param array{hotFile: string, buildDirectory: string, input: string[]} $config */
    private function vite(array $config): Vite
    {
        return (clone app(Vite::class))
            ->useHotFile($config['hotFile'])
            ->useBuildDirectory(Str::chopEnd($config['buildDirectory'], '/'));
    }

    /**
     * Converts old school camelCase handles to kebab-case.
     */
    private function normalizeHandle(string $handle): string
    {
        if (strtolower($handle) !== $handle) {
            return preg_replace('/\-{2,}/', '-', str($handle)->slug()->value());
        }

        return $handle;
    }

    private function ensurePluginsAreNotLaravelProviders(): void
    {
        $providers = $this->packageManifest->providers();

        foreach ($this->composerPluginInfo as $handle => $plugin) {
            $class = $plugin['class'] ?? null;

            if (! is_string($class) || $class === '') {
                throw new InvalidPluginException($handle, "Plugin package [{$plugin['packageName']}] does not define a plugin class.");
            }

            if (! in_array($class, $providers, true)) {
                continue;
            }

            throw new InvalidPluginException(
                $handle,
                "Plugin class [$class] from package [{$plugin['packageName']}] must not be declared as a Laravel service provider.",
            );
        }
    }

    /**
     * Builds a plugin’s stored info from its `plugins` row and project config.
     *
     * @return array<string, mixed>|null null if the plugin has no project config
     */
    private function storedInfoFromRow(object $row): ?array
    {
        $info = (array) $row;
        $info['installDate'] = DateTimeHelper::toDateTime($info['installDate']);

        return $this->withPluginConfigData($info);
    }

    /**
     * Sets the parts of a plugin’s stored info that come from project config.
     *
     * @param  array<string, mixed>  $info
     * @return array<string, mixed>|null null if the plugin has no project config
     */
    private function withPluginConfigData(array $info): ?array
    {
        try {
            $configData = $this->getPluginConfigData($info['handle']);
        } catch (InvalidPluginException) {
            return null;
        }

        $info['edition'] = $configData['edition'] ?? null;
        $info['settings'] = $configData['settings'] ?? [];
        $info['licenseKey'] = $configData['licenseKey'] ?? null;
        $info['enabled'] = ! empty($configData['enabled']);

        return $info;
    }

    /**
     * Returns an enabled plugin, including one enabled or installed during this request.
     *
     * Plugins load once per request, so {@see getPlugin()} doesn’t return a plugin enabled or installed since then.
     */
    private function enabledPlugin(string $handle): ?PluginInterface
    {
        if (($plugin = $this->getPlugin($handle)) !== null) {
            return $plugin;
        }

        $info = $this->getStoredPluginInfo($handle);

        if ($info === null || ! $info['enabled']) {
            return null;
        }

        try {
            return $this->createPlugin($handle, $info);
        } catch (InvalidPluginException) {
            // The plugin’s package is gone, like loadPlugins() skips it
            return null;
        }
    }

    /**
     * Load config data for plugin by its handle.
     *
     *
     * @throws InvalidPluginException if plugin not found
     */
    /** @return array<string, mixed> */
    private function getPluginConfigData(string $handle): array
    {
        $projectConfig = app(ProjectConfig::class);
        $configKey = ProjectConfig::PATH_PLUGINS.'.'.$handle;
        $data = $projectConfig->get($configKey);

        if (! empty($data['settings'])) {
            $data['settings'] = ProjectConfigHelper::unpackAssociativeArrays($data['settings']);
        }

        if (! $data) {
            throw new InvalidPluginException($handle);
        }

        // Force disable it?
        if ($this->isPluginForceDisabled($handle)) {
            $data['enabled'] = false;
        }

        return $data;
    }

    private function isPluginForceDisabled(string $handle): bool
    {
        return isset($this->forceDisabledPlugins['*']) || isset($this->forceDisabledPlugins[$handle]);
    }
}
