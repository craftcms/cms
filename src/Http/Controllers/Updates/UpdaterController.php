<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Updates;

use Composer\Semver\Comparator;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Database\Backups;
use CraftCms\Cms\Database\ConnectionConfig;
use CraftCms\Cms\Http\Controllers\BaseUpdaterController;
use CraftCms\Cms\Plugin\Exceptions\InvalidPluginException;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Support\Composer;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Update\Maintenance;
use CraftCms\Cms\Update\Updates;
use CraftCms\Cms\View\CompiledViews;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Override;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Process\Process;
use Throwable;

use function CraftCms\Cms\normalizeVersion;
use function CraftCms\Cms\t;

/**
 * @internal
 *
 * @since 6.0.0
 */
class UpdaterController extends BaseUpdaterController
{
    public const string ACTION_FORCE_UPDATE = 'force-update';

    public const string ACTION_BACKUP = 'backup';

    public const string ACTION_SERVER_CHECK = 'server-check';

    public const string ACTION_REVERT = 'revert';

    public const string ACTION_MIGRATE = 'migrate';

    public function __construct(
        Request $request,
        GeneralConfig $generalConfig,
        Composer $composer,
        Plugins $plugins,
        Updates $updates,
    ) {
        parent::__construct($request, $generalConfig, $composer, $plugins, $updates);

        $action = $request->route()->getActionMethod();

        if ($action === 'index' && $request->has('install')) {
            $this->requirePerformUpdates();
        }

        if (
            in_array($action, ['composerInstall', 'composerRemove', 'revert'], true) &&
            (! $generalConfig->allowUpdates || ! $generalConfig->allowAdminChanges)
        ) {
            abort(403, 'Updates are disabled.');
        }

        if ($action === 'revert' && $this->legacyData) {
            $this->requirePerformUpdates();
        }
    }

    public function forceUpdate(): Response
    {
        return $this->send($this->realInitialState(force: true));
    }

    public function backup(Backups $backups): Response
    {
        // make sure migrations are pending
        if (! $this->updates->areMigrationsPending()) {
            return $this->sendFinished();
        }

        try {
            $backups->backup();
        } catch (Throwable $e) {
            Log::error('Error backing up the database: '.$e->getMessage(), [__METHOD__]);

            if (! empty($this->data['install'])) {
                $firstAction = $this->actionOption(t('Revert the update'), self::ACTION_REVERT);
            } else {
                // Go through the finish action so maintenance mode is turned off
                $firstAction = $this->actionOption(t('Abort the update'), self::ACTION_FINISH, [
                    'status' => t('Update aborted.'),
                ]);
            }

            return $this->send([
                'error' => t('Couldn’t backup the database. How would you like to proceed?'),
                'options' => [
                    $firstAction,
                    $this->actionOption(t('Try again'), self::ACTION_BACKUP),
                    $this->actionOption(t('Continue anyway'), self::ACTION_MIGRATE),
                ],
            ]);
        }

        return $this->sendNextAction(self::ACTION_MIGRATE);
    }

    public function revert(): Response
    {
        if (! $this->composer->getIsAvailable()) {
            return $this->send($this->noComposerState(self::ACTION_REVERT));
        }

        $output = '';

        try {
            $this->composer->install($this->data['current'], function ($type, $buffer) use (&$output): void {
                if ($type === Process::OUT) {
                    $output .= $buffer;
                }
            });
            Log::info("Reverted Composer requirements.\nOutput: $output", [__METHOD__]);
            $this->data['reverted'] = true;
        } catch (Throwable $e) {
            Log::error('Error reverting Composer requirements: '.$e->getMessage()."\nOutput: $output", [__METHOD__]);

            return $this->sendComposerError(t('Composer was unable to revert the updates.'), $e, $output);
        }

        return $this->send($this->postComposerInstallState());
    }

    public function serverCheck(): Response
    {
        $reqCheck = ConnectionConfig::requirementsChecker();
        $reqCheck->checkCraft();

        $errors = [];

        if ($reqCheck->result['summary']['errors'] > 0) {
            foreach ($reqCheck->getResult()['requirements'] as $req) {
                if ($req['failed'] === true) {
                    $errors[] = $req['memo'];
                }
            }
        }

        if (! empty($errors)) {
            Log::warning("The server doesn't meet Craft's new requirements:\n - ".implode("\n - ", $errors), [__METHOD__]);

            return $this->send([
                'error' => t('The server doesn’t meet Craft’s new requirements:').' '.implode(', ', $errors),
                'options' => [
                    $this->actionOption(t('Revert update'), self::ACTION_REVERT),
                    $this->actionOption(t('Check again'), self::ACTION_SERVER_CHECK),
                ],
            ]);
        }

        // Are there any migrations to run?
        if (! empty(array_intersect($this->updates->pendingMigrationHandles(), $this->installedHandles()))) {
            $backup = $this->generalConfig->backups->shouldBackUpOnUpdate();

            return $this->sendNextAction($backup ? self::ACTION_BACKUP : self::ACTION_MIGRATE);
        }

        // Nope - we're done!
        return $this->sendFinished();
    }

    /**
     * Returns the handles of what the update installed, followed by the tracks of installed experiments with pending
     * migrations, which ship with Craft or a plugin but aren’t packages of their own.
     *
     * @return string[]
     */
    private function installedHandles(): array
    {
        $handles = array_keys($this->data['install']);

        foreach ($this->updates->pendingMigrationHandles() as $handle) {
            if (str_starts_with($handle, 'experiment:')) {
                $handles[] = $handle;
            }
        }

        return $handles;
    }

    public function migrate(): Response
    {
        if (! empty($this->data['install'])) {
            $handles = $this->installedHandles();
        } else {
            $handles = array_merge($this->data['migrate']);
        }

        if ($response = $this->runMigrations($handles)) {
            return $response;
        }

        // The update is done, so the site doesn't need to wait for the license info
        app(Maintenance::class)->finishUpdate();

        return $this->sendUpdateLicenseInfo();
    }

    #[Override]
    protected function pageTitle(): string
    {
        return t('Updater');
    }

    #[Override]
    protected function initialData(): array
    {
        $data = [];

        // Set the return URL, if any
        if (($returnUrl = $this->findReturnUrl()) !== null) {
            $data['returnUrl'] = strip_tags($returnUrl);
        }

        if (! $this->request->has('install')) {
            // Figure out what needs to be updated, if any
            $data['migrate'] = $this->updates->pendingMigrationHandles();

            return $data;
        }

        $packageNames = $this->request->validate([
            'packageNames' => ['required', 'array'],
            'packageNames.*' => ['string'],
        ])['packageNames'];

        $data = array_merge($data, [
            'install' => $this->parseInstallParam($this->request->input('install')),
            'current' => [],
            'requirements' => [],
            'reverted' => false,
        ]);

        // Convert update handles to Composer package names, and capture current versions
        foreach ($data['install'] as $handle => $version) {
            $packageName = strip_tags((string) $packageNames[$handle]);

            if ($handle === 'craft') {
                $oldPackageName = 'craftcms/cms';
                $current = Cms::VERSION;
            } else {
                $pluginInfo = $this->plugins->getPluginInfo($handle);
                $oldPackageName = $pluginInfo['packageName'];
                $current = $pluginInfo['version'];
            }

            $data['current'][$packageName] = $current;
            $data['requirements'][$packageName] = $version;

            // Has the package name changed?
            if ($packageName !== $oldPackageName) {
                $data['requirements'][$oldPackageName] = false;
            }
        }

        return $data;
    }

    #[Override]
    protected function initialState(bool $force = false): array
    {
        // Is there anything to install/update?
        if (empty($this->data['install']) && empty($this->data['migrate'])) {
            return $this->finishedState([
                'status' => t('Nothing to update.'),
            ]);
        }

        // Is Craft already in Maintenance Mode?
        if (! $force && app()->isDownForMaintenance()) {
            // Bail if Craft is already in maintenance mode
            return [
                'error' => str_replace(['<br>', '<br/>'], "\n\n", t('It looks like someone is currently performing a system update.<br>Only continue if you’re sure that’s not the case.')),
                'options' => [
                    $this->actionOption(t('Continue'), self::ACTION_FORCE_UPDATE, ['submit' => true]),
                ],
            ];
        }

        if (! empty($this->data['install']) && ! $this->composer->getIsAvailable()) {
            return $this->noComposerState();
        }

        // If there's anything to install, make sure we can find composer.json
        if (! empty($this->data['install']) && ! $this->ensureComposerJson()) {
            return $this->noComposerJsonState();
        }

        app(Maintenance::class)->startUpdate();

        if (! empty($this->data['install'])) {
            $nextAction = self::ACTION_COMPOSER_INSTALL;
        } else {
            $backup = $this->generalConfig->backups->shouldBackUpOnUpdate();
            $nextAction = $backup ? self::ACTION_BACKUP : self::ACTION_MIGRATE;
        }

        return $this->actionState($nextAction);
    }

    #[Override]
    protected function postComposerInstallState(): array
    {
        // Was this after a revert?
        if ($this->data['reverted']) {
            return $this->actionState(self::ACTION_FINISH, [
                'status' => t('The update was reverted successfully.'),
            ]);
        }

        return $this->actionState(self::ACTION_SERVER_CHECK);
    }

    /**
     * Returns the return URL that should be passed with a finished state.
     */
    #[Override]
    protected function returnUrl(): string
    {
        return Url::cpUrl($this->data['returnUrl'] ?? $this->generalConfig->routing->getPostCpLoginRedirect());
    }

    #[Override]
    protected function actionStatus(string $action): string
    {
        return match ($action) {
            self::ACTION_FORCE_UPDATE => t('Updating…'),
            self::ACTION_BACKUP => t('Backing-up database…'),
            self::ACTION_MIGRATE => t('Updating database…'),
            self::ACTION_REVERT => t('Reverting update (this may take a minute)…'),
            self::ACTION_SERVER_CHECK => t('Checking server requirements…'),
            default => parent::actionStatus($action),
        };
    }

    #[Override]
    protected function sendFinished(array $state = []): Response
    {
        app(Maintenance::class)->finishUpdate();

        // Composer installs files with their commit's mtime, so compiled views can be newer than their updated sources
        try {
            CompiledViews::clear();
        } catch (Throwable $e) {
            Log::error('Could not delete compiled views: '.$e->getMessage(), [__METHOD__]);

            report($e);
        }

        return parent::sendFinished($state);
    }

    /**
     * Parses the 'install` param and returns handle => version pairs.
     */
    /**
     * @param  array<array-key, scalar>  $installParam
     * @return array<string, string>
     */
    private function parseInstallParam(array $installParam): array
    {
        $install = [];

        foreach ($installParam as $handle => $version) {
            $handle = strip_tags((string) $handle);
            $version = strip_tags((string) $version);

            if ($this->canUpdate($handle, $version)) {
                $install[$handle] = $version;
            }
        }

        return $install;
    }

    /**
     * Returns whether Craft/a plugin can be updated to a given version.
     */
    private function canUpdate(string $handle, string $toVersion): bool
    {
        if ($handle === 'craft') {
            $fromVersion = Cms::VERSION;
        } else {
            $pluginInfo = null;
            try {
                $pluginInfo = $this->plugins->getPluginInfo($handle);
            } catch (InvalidPluginException) {
            }

            if ($pluginInfo === null || ! $pluginInfo['isInstalled']) {
                throw new BadRequestHttpException('Invalid update handle: '.$handle);
            }

            $fromVersion = $pluginInfo['version'];
        }

        // Normalize the versions in case only one of them starts with a 'v' or something
        $toVersion = normalizeVersion(ltrim($toVersion, '^'));
        $fromVersion = normalizeVersion($fromVersion);

        return Comparator::greaterThan($toVersion, $fromVersion);
    }
}
