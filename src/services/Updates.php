<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\services;

use Craft;
use craft\base\PluginInterface;
use craft\errors\InvalidPluginException;
use craft\errors\MigrateException;
use craft\helpers\App;
use craft\helpers\ArrayHelper;
use craft\helpers\FileHelper;
use craft\models\Updates as UpdatesModel;
use craft\web\Response as WebResponse;
use Throwable;
use yii\base\Application;
use yii\base\Component;
use yii\base\ErrorException;
use yii\base\InvalidArgumentException;

/**
 * Updates service.
 *
 * An instance of the service is available via [[\craft\base\ApplicationTrait::getUpdates()|`Craft::$app->getUpdates()`]].
 *
 * @property bool $isCraftDbMigrationNeeded Whether Craft needs to run any database migrations
 * @property bool $isCraftSchemaVersionCompatible Whether the uploaded DB schema is equal to or greater than the installed schema
 * @property bool $isCriticalUpdateAvailable Whether a critical update is available
 * @property bool $isPluginDbUpdateNeeded Whether a plugin needs to run a database update
 * @property bool $isUpdateInfoCached Whether the update info is cached
 * @property bool $wasCraftBreakpointSkipped Whether the build stored in craft_info is less than the minimum required build on the file system
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 * @internal
 */
class Updates extends Component
{
    /**
     * @var string
     */
    public string $cacheKey = 'updates';

    /**
     * @var UpdatesModel|null
     */
    private ?UpdatesModel $_updates = null;

    /**
     * @var bool|null
     * @see getIsCraftUpdatePending()
     */
    private ?bool $_isCraftUpdatePending = null;

    /**
     * @var bool Whether the license info should be refreshed at the end of the request
     * @see markLicenseInfoRefreshPending()
     */
    private bool $_isLicenseInfoRefreshPending = false;

    /**
     * Returns whether the update info is cached.
     *
     * @return bool
     */
    public function getIsUpdateInfoCached(): bool
    {
        return (isset($this->_updates) || Craft::$app->getCache()->exists($this->cacheKey));
    }

    /**
     * @param bool $check Whether to check for updates if they aren't cached already
     * @return int
     */
    public function getTotalAvailableUpdates(bool $check = false): int
    {
        if (!$check && !$this->getIsUpdateInfoCached()) {
            return 0;
        }
        return $this->getUpdates()->getTotal();
    }

    /**
     * Returns whether a critical update is available.
     *
     * @param bool $check Whether to check for updates if they aren't cached already
     * @return bool
     */
    public function getIsCriticalUpdateAvailable(bool $check = false): bool
    {
        if (!$check && !$this->getIsUpdateInfoCached()) {
            return false;
        }
        return $this->getUpdates()->getHasCritical();
    }

    /**
     * @param bool $refresh
     * @return UpdatesModel
     */
    public function getUpdates(bool $refresh = false): UpdatesModel
    {
        if (!$refresh) {
            if (isset($this->_updates)) {
                return $this->_updates;
            }

            if (($cached = Craft::$app->getCache()->get($this->cacheKey)) !== false) {
                return $this->_updates = new UpdatesModel($cached);
            }
        }

        try {
            $updateData = Craft::$app->getApi()->getUpdates();
        } catch (Throwable $e) {
            Craft::warning("Couldn't get updates: {$e->getMessage()}", __METHOD__);
            $updateData = [];
        }

        return $this->cacheUpdates($updateData);
    }

    /**
     * Caches new update info.
     *
     * @param array $updateData
     * @return UpdatesModel
     * @since 3.3.16
     */
    public function cacheUpdates(array $updateData): UpdatesModel
    {
        // Instantiate the Updates model first so we don't chance caching bad data
        $updates = new UpdatesModel($updateData);
        // Cache for 5 minutes or 24 hours depending on whether we actually have results
        $cacheDuration = empty($updateData) ? 300 : 86400;
        Craft::$app->getCache()->set($this->cacheKey, $updateData, $cacheDuration);
        return $this->_updates = $updates;
    }

    /**
     * @param PluginInterface $plugin
     * @return bool
     * @deprecated in 3.7.13. Use [[\craft\services\Plugins::updatePluginVersionInfo()]] instead.
     */
    public function setNewPluginInfo(PluginInterface $plugin): bool
    {
        try {
            Craft::$app->getPlugins()->updatePluginVersionInfo($plugin);
        } catch (InvalidPluginException $e) {
            Craft::warning("Couldn’t update plugin version info: {$e->getMessage()}", __METHOD__);
            Craft::$app->getErrorHandler()->logException($e);
            return false;
        }

        return true;
    }

    /**
     * Returns whether there are any pending migrations.
     *
     * @param bool $includeContent Whether pending content migrations should be considered
     * @return bool
     * @since 3.5.15
     */
    public function getAreMigrationsPending(bool $includeContent = false): bool
    {
        if ($this->getIsCraftUpdatePending()) {
            return true;
        }

        $pluginsService = Craft::$app->getPlugins();
        foreach ($pluginsService->getAllPlugins() as $plugin) {
            if ($pluginsService->isPluginUpdatePending($plugin)) {
                return true;
            }
        }

        if ($includeContent) {
            $contentMigrator = Craft::$app->getContentMigrator();
            if (!empty($contentMigrator->getNewMigrations())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns a list of things with updated schema versions.
     *
     * Craft CMS will be represented as "craft", plugins will be represented by their handles, and content will be represented as "content".
     *
     * @param bool $includeContent Whether pending content migrations should be considered
     * @return string[]
     * @see runMigrations()
     */
    public function getPendingMigrationHandles(bool $includeContent = false): array
    {
        $handles = [];

        if ($this->getIsCraftUpdatePending()) {
            $handles[] = 'craft';
        }

        $pluginsService = Craft::$app->getPlugins();
        foreach ($pluginsService->getAllPlugins() as $plugin) {
            if ($pluginsService->isPluginUpdatePending($plugin)) {
                $handles[] = $plugin->id;
            }
        }

        if ($includeContent) {
            $contentMigrator = Craft::$app->getContentMigrator();
            if (!empty($contentMigrator->getNewMigrations())) {
                $handles[] = 'content';
            }
        }

        return $handles;
    }

    /**
     * Runs the pending migrations for the given list of handles.
     *
     * @param string[] $handles The list of handles to run migrations for
     * @throws MigrateException
     * @see getPendingMigrationHandles()
     */
    public function runMigrations(array $handles): void
    {
        // Make sure Craft is first
        if (ArrayHelper::remove($handles, 'craft') !== null) {
            array_unshift($handles, 'craft');
        }

        // Make sure content is last
        if (ArrayHelper::remove($handles, 'content') !== null) {
            $handles[] = 'content';
        }

        // Set the name & handle early in case we need it in the catch
        $name = 'Craft CMS';
        $handle = 'craft';

        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction();

        try {
            foreach ($handles as $handle) {
                if ($handle === 'craft') {
                    Craft::$app->getMigrator()->up();
                    Craft::$app->getUpdates()->updateCraftVersionInfo();
                } elseif ($handle === 'content') {
                    Craft::$app->getContentMigrator()->up();
                } else {
                    $plugin = Craft::$app->getPlugins()->getPlugin($handle);
                    $name = $plugin->name;
                    $plugin->getMigrator()->up();
                    Craft::$app->getPlugins()->updatePluginVersionInfo($plugin);
                }
            }

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();
            throw new MigrateException($name, $handle, null, 0, $e);
        }

        $this->markLicenseInfoRefreshPending();

        // Delete all compiled templates
        try {
            FileHelper::clearDirectory(Craft::$app->getPath()->getCompiledTemplatesPath(false));
        } catch (InvalidArgumentException) {
            // the directory doesn't exist
        } catch (ErrorException $e) {
            Craft::error('Could not delete compiled templates: ' . $e->getMessage());
            Craft::$app->getErrorHandler()->logException($e);
        }
    }

    /**
     * Returns whether any Craft or plugin updates are pending.
     *
     * @return bool
     * @since 3.6.15
     */
    public function getIsUpdatePending(): bool
    {
        return $this->getIsCraftUpdatePending() || $this->getIsPluginUpdatePending();
    }

    /**
     * Returns whether a plugin needs to run a database update.
     *
     * @return bool
     * @since 4.0.0
     */
    public function getIsPluginUpdatePending(): bool
    {
        $plugins = Craft::$app->getPlugins()->getAllPlugins();

        foreach ($plugins as $plugin) {
            if (Craft::$app->getPlugins()->isPluginUpdatePending($plugin)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns whether a different Craft version has been uploaded.
     *
     * @return bool
     */
    public function getHasCraftVersionChanged(): bool
    {
        return (Craft::$app->getVersion() != Craft::$app->getInfo()->version);
    }

    /**
     * Returns true if the version stored in craft_info is less than the minimum required version on the file system.
     * This effectively makes sure that a user cannot manually update past a manual breakpoint.
     *
     * @return bool
     */
    public function getWasCraftBreakpointSkipped(): bool
    {
        return version_compare(Craft::$app->minVersionRequired, Craft::$app->getInfo()->version, '>');
    }

    /**
     * Returns whether the uploaded DB schema is equal to or greater than the installed schema.
     *
     * @return bool
     */
    public function getIsCraftSchemaVersionCompatible(): bool
    {
        $storedSchemaVersion = Craft::$app->getInfo()->schemaVersion;

        return version_compare(Craft::$app->schemaVersion, $storedSchemaVersion, '>=');
    }

    /**
     * Returns whether Craft needs to run any database migrations.
     *
     * @return bool
     * @since 4.0.0
     */
    public function getIsCraftUpdatePending(): bool
    {
        if (!isset($this->_isCraftUpdatePending)) {
            $storedSchemaVersion = Craft::$app->getInfo()->schemaVersion;
            $this->_isCraftUpdatePending = version_compare(Craft::$app->schemaVersion, $storedSchemaVersion, '>');
        }

        return $this->_isCraftUpdatePending;
    }

    /**
     * Updates the Craft version info in the craft_info table.
     *
     * @return bool
     */
    public function updateCraftVersionInfo(): bool
    {
        $info = Craft::$app->getInfo();
        $info->version = Craft::$app->getVersion();
        $info->schemaVersion = Craft::$app->schemaVersion;

        Craft::$app->saveInfo($info);

        // Only update the schema version if it's changed from what's in the file,
        // so we don't accidentally overwrite other pending changes
        $projectConfig = Craft::$app->getProjectConfig();
        if ($projectConfig->get(ProjectConfig::PATH_SCHEMA_VERSION, true) !== $info->schemaVersion) {
            Craft::$app->getProjectConfig()->set(ProjectConfig::PATH_SCHEMA_VERSION, $info->schemaVersion, 'Update Craft schema version');
        }

        $this->_isCraftUpdatePending = null;

        // Clear the license info cache
        Craft::$app->getCache()->delete(App::CACHE_KEY_LICENSE_INFO);
        $this->markLicenseInfoRefreshPending();

        return true;
    }

    /**
     * Marks the license info as needing a refresh.
     *
     * Craft refreshes it once at the end of the request, after the response has been sent on web requests,
     * unless [[refreshLicenseInfo()]] is called first.
     *
     * @since 4.18.10
     */
    public function markLicenseInfoRefreshPending(): void
    {
        if ($this->_isLicenseInfoRefreshPending) {
            return;
        }

        $this->_isLicenseInfoRefreshPending = true;

        // Run after the other EVENT_AFTER_REQUEST handlers, such as the project config flush,
        // unless the request is already ending
        if (in_array(Craft::$app->state, [
            Application::STATE_AFTER_REQUEST,
            Application::STATE_SENDING_RESPONSE,
            Application::STATE_END,
        ], true)) {
            Craft::$app->onAfterRequest(fn() => $this->_refreshPendingLicenseInfo());
        } else {
            Craft::$app->on(Application::EVENT_AFTER_REQUEST, fn() => $this->_refreshPendingLicenseInfo());
        }

        // Error responses, such as 404s, end the request without triggering EVENT_AFTER_REQUEST
        register_shutdown_function(fn() => $this->_refreshPendingLicenseInfo());
    }

    /**
     * Returns whether the license info is waiting to be refreshed at the end of the request.
     *
     * @return bool
     * @since 4.18.10
     */
    public function getIsLicenseInfoRefreshPending(): bool
    {
        return $this->_isLicenseInfoRefreshPending;
    }

    /**
     * Cancels a pending license info refresh, such as when a later request will refresh it.
     *
     * @since 4.18.10
     */
    public function cancelPendingLicenseInfoRefresh(): void
    {
        $this->_isLicenseInfoRefreshPending = false;
    }

    /**
     * Sends a request to the Craft API, so it has the current Craft and plugin versions,
     * and caches the license info and updates it returns.
     *
     * Failed requests are logged as warnings.
     *
     * @since 4.18.10
     */
    public function refreshLicenseInfo(): void
    {
        $this->_isLicenseInfoRefreshPending = false;

        // Tests shouldn’t call the Craft API
        if (YII_ENV_TEST) {
            return;
        }

        $this->getUpdates(true);
    }

    /**
     * Refreshes the license info at the end of the request, if it’s still pending.
     */
    private function _refreshPendingLicenseInfo(): void
    {
        if (!$this->_isLicenseInfoRefreshPending) {
            return;
        }

        // Tests shouldn’t call the Craft API
        if (YII_ENV_TEST) {
            $this->_isLicenseInfoRefreshPending = false;
            return;
        }

        // Send the response first. Errors from rendering it go to the error handler as usual.
        $response = Craft::$app->getResponse();
        if ($response instanceof WebResponse) {
            if (!$response->isSent && $response->stream !== null) {
                // Leave streamed responses, such as downloads, to Yii, and refresh on shutdown
                return;
            }
            if (!$response->isSent) {
                // Match the state Yii sends responses in, so a bare {% exit %} stops rendering instead of sending again
                $app = Craft::$app;
                $state = $app->state;
                $app->state = Application::STATE_SENDING_RESPONSE;
                try {
                    $response->sendAndClose();
                } finally {
                    $app->state = $state;
                }
            } elseif (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
        }

        $this->_isLicenseInfoRefreshPending = false;

        // On shutdown after an error, such as a 404, the request never reached EVENT_AFTER_REQUEST.
        // Mark it as ending, so project config changes from the refresh, such as plugin license keys, save immediately.
        if (Craft::$app->state < Application::STATE_AFTER_REQUEST) {
            Craft::$app->state = Application::STATE_END;
        }

        try {
            if (!Craft::$app->getIsInstalled()) {
                return;
            }

            // Concurrent requests, such as the first few after a deploy, only need to send one
            $mutex = Craft::$app->getMutex();
            $lockName = 'license-info-refresh';
            if (!$mutex->acquire($lockName)) {
                return;
            }

            try {
                $this->refreshLicenseInfo();
            } finally {
                $mutex->release($lockName);
            }
        } catch (Throwable $e) {
            Craft::warning("Couldn’t refresh the license info: {$e->getMessage()}", __METHOD__);
        }
    }
}
