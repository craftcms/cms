<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Database\Exceptions\MigrateException;
use CraftCms\Cms\License\LicenseInfoRefresh;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Support\Composer;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\PHP;
use CraftCms\Cms\Update\Data\UpdaterState;
use CraftCms\Cms\Update\Maintenance;
use CraftCms\Cms\Update\Updates;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Process\Process;
use Throwable;

use function CraftCms\Cms\t;

/**
 * @internal
 *
 * @since 6.0.0
 */
abstract class BaseUpdaterController
{
    use AuthorizesRequests;

    public const string ACTION_PRECHECK = 'precheck';

    public const string ACTION_RECHECK_COMPOSER = 'recheck-composer';

    public const string ACTION_COMPOSER_INSTALL = 'composer-install';

    public const string ACTION_COMPOSER_REMOVE = 'composer-remove';

    public const string ACTION_FINISH = 'finish';

    public const string ACTION_UPDATE_LICENSE_INFO = 'update-license-info';

    /** @var array<string, mixed> The data associated with the current update */
    protected array $data = [];

    /**
     * Whether the request’s data was encrypted with the app key rather than the updater key.
     * Responses are encrypted the same way, so the update can finish (or revert) whichever Craft version handles the next step.
     */
    protected bool $legacyData = false;

    public function __construct(
        protected Request $request,
        protected GeneralConfig $generalConfig,
        protected Composer $composer,
        protected Plugins $plugins,
        protected Updates $updates,
    ) {
        if ($this->request->route()->getActionMethod() === 'index') {
            return;
        }

        $data = $this->request->input('data', '');

        try {
            $data = $this->dataEncrypter()->decrypt($data);
        } catch (DecryptException) {
            // Data encrypted with the app key, by a Craft version that predates updater keys.
            // Self-updates hit this once: Composer runs in the old process, and the next step runs on new code.
            try {
                $data = Crypt::decrypt($data);
                $this->legacyData = true;
            } catch (DecryptException) {
                throw ValidationException::withMessages([
                    'data' => t('Invalid data.'),
                ]);
            }
        }

        if (! is_string($data)) {
            throw ValidationException::withMessages([
                'data' => t('Invalid data.'),
            ]);
        }

        $this->data = Json::decode($data);

        // Anything can be encrypted with the app key, so don't let legacy data reach Composer anonymously
        if (
            $this->legacyData &&
            in_array($this->request->route()->getActionMethod(), ['composerInstall', 'composerRemove'], true)
        ) {
            $this->requirePerformUpdates();
        }
    }

    public function index(): Response
    {
        $this->data = $this->initialData();
        $state = $this->realInitialState();
        $state['data'] = $this->hashedData();

        return Inertia::render('updater/Index', [
            'title' => $this->pageTitle(),
            'initialState' => $this->clientState($state),
            'returnUrl' => $this->returnUrl(),
        ])->toResponse($this->request);
    }

    public function precheck(): Response
    {
        $postState = $this->data['postPrecheckState'] ?? null;

        // Only set when there was something to do, so data without it can't have come from a precheck
        if (! is_array($postState)) {
            throw ValidationException::withMessages([
                'data' => t('Invalid data.'),
            ]);
        }

        if (PHP::testIniSet()) {
            return $this->send($postState);
        }

        $errors = [];

        $timeLimit = (int) trim(ini_get('max_execution_time'));
        if ($timeLimit !== 0 && $timeLimit < 120) {
            $errors[] = t('{name} should be at least {value}.', [
                'name' => '`max_execution_time`',
                'value' => '`120`',
            ]);
        }

        $memoryLimit = PHP::configValueInBytes('memory_limit');
        if ($memoryLimit !== -1 && $memoryLimit < 1024 * 1024 * 256) {
            $errors[] = t('{name} should be at least {value}.', [
                'name' => '`memory_limit`',
                'value' => '`256M`',
            ]);
        }

        if (! empty($errors)) {
            $error = t('Please fix the following in your {file} file before proceeding:',
                ['file' => '`php.ini`']).
                "\n\n".implode("\n\n", $errors);

            return $this->send([
                'error' => $error,
                'options' => [
                    ['label' => t('Learn how'), 'url' => 'https://craftcms.com/knowledge-base/php-ini'],
                    $this->actionOption(t('Check again'), self::ACTION_PRECHECK),
                    $this->actionOption(t('Continue anyway'), $postState['nextAction'], $postState),
                ],
            ]);
        }

        return $this->send($postState);
    }

    public function recheckComposer(): Response
    {
        return $this->send($this->realInitialState());
    }

    public function composerInstall(): Response
    {
        if (! $this->composer->getIsAvailable()) {
            return $this->send($this->noComposerState(self::ACTION_COMPOSER_INSTALL));
        }

        $output = '';

        try {
            $this->composer->install($this->data['requirements'], function ($type, $buffer) use (&$output): void {
                if ($type === Process::OUT) {
                    $output .= $buffer;
                }
            });

            Log::info("Updated Composer requirements.\nOutput: $output", [__METHOD__]);
        } catch (Throwable $e) {
            Log::error('Error updating Composer requirements: '.$e->getMessage()."\nOutput: $output", [__METHOD__]);
            report($e);

            if (str_contains($output, 'Your requirements could not be resolved to an installable set of packages.')) {
                $error = t('Composer was unable to install the updates due to a dependency conflict.');
            } else {
                $error = t('Composer was unable to install the updates.');
            }

            return $this->sendComposerError($error, $e, $output);
        }

        return $this->send($this->postComposerInstallState());
    }

    public function composerRemove(): Response
    {
        if (! $this->composer->getIsAvailable()) {
            return $this->send($this->noComposerState(self::ACTION_COMPOSER_REMOVE));
        }

        $packages = [$this->data['packageName']];
        $output = '';

        try {
            $this->composer->uninstall($packages, function ($type, $buffer) use (&$output): void {
                if ($type === Process::OUT) {
                    $output .= $buffer;
                }
            });
            Log::info("Updated Composer requirements.\nOutput: $output", [__METHOD__]);
            $this->data['removed'] = true;
        } catch (Throwable $e) {
            Log::error('Error updating Composer requirements: '.$e->getMessage()."\nOutput: $output", [__METHOD__]);
            report($e);

            return $this->sendComposerError(t('Composer was unable to remove the plugin.'), $e, $output);
        }

        return $this->send($this->postComposerInstallState());
    }

    /**
     * Reports the new versions and plugins to the Craft API.
     *
     * A failed request is logged, and doesn't fail the update.
     */
    public function updateLicenseInfo(LicenseInfoRefresh $licenseInfoRefresh): Response
    {
        $licenseInfoRefresh->refresh();

        return $this->sendFinished();
    }

    public function finish(): Response
    {
        app(Maintenance::class)->finishUpdate();

        return $this->send([
            'finished' => true,
            'returnUrl' => $this->returnUrl(),
        ]);
    }

    /**
     * Returns the page title
     */
    abstract protected function pageTitle(): string;

    /**
     * Returns the initial data.
     */
    /** @return array<string, mixed> */
    abstract protected function initialData(): array;

    /**
     * Returns the initial state for the updater JS.
     *
     * @param  bool  $force  Whether to go through with the update even if Maintenance Mode is enabled
     */
    /** @return array<string, mixed> */
    abstract protected function initialState(bool $force = false): array;

    /**
     * Returns the real initial state for the updater JS.
     *
     * @param  bool  $force  Whether to go through with the update even if Maintenance Mode is enabled
     */
    /** @return array<string, mixed> */
    final protected function realInitialState(bool $force = false): array
    {
        $state = $this->initialState($force);

        if (
            in_array($state['nextAction'] ?? null, [self::ACTION_COMPOSER_INSTALL, self::ACTION_COMPOSER_REMOVE], true) &&
            ! $this->composer->getIsAvailable()
        ) {
            return $this->noComposerState();
        }

        // If there's nothing to do here, then no precheck is needed
        if (! isset($state['nextAction'])) {
            return $state;
        }

        // Store the "initial" state in a postPrecheckState, and make the real initial state the precheck
        $this->data['postPrecheckState'] = $state;

        return [
            'nextAction' => self::ACTION_PRECHECK,
            'status' => $this->actionStatus(self::ACTION_PRECHECK),
        ];
    }

    /**
     * Returns the state data for after [[actionComposerInstall()]] is done.
     */
    /** @return array<string, mixed> */
    abstract protected function postComposerInstallState(): array;

    /**
     * Returns the return URL provided by the `return` body param, if it’s a valid URL.
     */
    protected function findReturnUrl(): ?string
    {
        $returnUrl = request('return');

        if ($returnUrl === null) {
            return null;
        }

        if (str_contains($returnUrl, '{')) {
            throw new BadRequestHttpException("Invalid return URL: $returnUrl");
        }

        return $returnUrl;
    }

    /**
     * Returns the return URL that should be passed with a finished state.
     */
    abstract protected function returnUrl(): string;

    /** @return array<string, mixed> */
    protected function noComposerState(string $retryAction = self::ACTION_RECHECK_COMPOSER): array
    {
        return [
            'error' => $this->composer->getUnavailableReason(),
            'options' => [
                $this->actionOption(t('Try again'), $retryAction, ['submit' => true]),
            ],
        ];
    }

    /**
     * Ensures that composer.json can be found.
     *
     * @return bool Whether composer.json can be found
     */
    protected function ensureComposerJson(): bool
    {
        try {
            $this->composer->getJsonPath();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Returns the initial state if composer.json couldn't be found.
     *
     * @see ensureComposerJson()
     */
    /** @return array<string, mixed> */
    protected function noComposerJsonState(): array
    {
        return [
            'error' => t('Your composer.json file could not be located. Try setting the CRAFT_COMPOSER_PATH constant in index.php to its location on the server.'),
            'errorDetails' => 'define(\'CRAFT_COMPOSER_PATH\', \'path/to/composer.json\');',
            'options' => [
                $this->actionOption(t('Try again'), self::ACTION_RECHECK_COMPOSER, ['submit' => true]),
            ],
        ];
    }

    /**
     * Sends a state response.
     */
    /** @param array<string, mixed> $state */
    protected function send(array $state = []): Response
    {
        // Encode and hash the data
        $state['data'] = $this->hashedData();

        return new JsonResponse($this->clientState($state)->toArray());
    }

    /** @param array<string, mixed> $state */
    protected function clientState(array $state): UpdaterState
    {
        if (isset($state['nextAction'])) {
            $state['nextUrl'] = $this->stepUrl($state['nextAction']);
            unset($state['nextAction']);
        }

        foreach ($state['options'] ?? [] as $index => $option) {
            if (! isset($option['nextAction'])) {
                continue;
            }

            $option['nextUrl'] = $this->stepUrl($option['nextAction']);
            unset($option['nextAction']);
            $state['options'][$index] = $option;
        }

        $state['finishUrl'] = $this->stepUrl(self::ACTION_FINISH);

        return UpdaterState::fromArray($state);
    }

    private function stepUrl(string $action): string
    {
        return action([static::class, Str::camel($action)]);
    }

    /**
     * Sends a "next action" state response.
     *
     * @param  string  $nextAction  The next action that should be run
     */
    /** @param array<string, mixed> $state */
    protected function sendNextAction(string $nextAction, array $state = []): Response
    {
        $state = $this->actionState($nextAction, $state);

        return $this->send($state);
    }

    /**
     * Sends a "finished" state response.
     */
    /** @param array<string, mixed> $state */
    protected function sendFinished(array $state = []): Response
    {
        $state = $this->finishedState($state);

        return $this->send($state);
    }

    /**
     * Sends the step that updates the license info, which finishes the update.
     *
     * The current request’s pending license info refresh is cleared, as that step sends it.
     */
    protected function sendUpdateLicenseInfo(): Response
    {
        app(LicenseInfoRefresh::class)->cancel();

        return $this->sendNextAction(self::ACTION_UPDATE_LICENSE_INFO);
    }

    /**
     * Sends an "error" state response for a Composer error
     *
     * @param  string  $error  The status message to show
     * @param  Throwable  $e  The exception that was thrown
     * @param  string  $output  The Composer output
     */
    /** @param array<string, mixed> $state */
    protected function sendComposerError(string $error, Throwable $e, string $output, array $state = []): Response
    {
        $state['error'] = $error;
        $state['errorDetails'] = $this->composerErrorDetails($e, $output);

        $state['options'] = [
            [
                'label' => t('Troubleshoot'),
                'url' => 'https://craftcms.com/knowledge-base/failed-updates',
            ],
            [
                'label' => t('Send for help'),
                'email' => 'support@craftcms.com',
                'subject' => 'Composer error',
            ],
        ];

        return $this->send($state);
    }

    /**
     * Returns an option definition that kicks off a new action.
     */
    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected function actionOption(string $label, string $action, array $state = []): array
    {
        $state['label'] = $label;

        return $this->actionState($action, $state);
    }

    /**
     * Sets the state info for the given next action.
     */
    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected function actionState(string $nextAction, array $state = []): array
    {
        $state['nextAction'] = $nextAction;

        $state['status'] ??= $this->actionStatus($nextAction);

        return $state;
    }

    /**
     * Returns the status message for the given action.
     *
     * @throws RuntimeException if $action isn't valid
     */
    protected function actionStatus(string $action): string
    {
        return match ($action) {
            self::ACTION_PRECHECK => t('Checking environment…'),
            self::ACTION_RECHECK_COMPOSER => t('Checking…'),
            self::ACTION_COMPOSER_INSTALL => t('Updating Composer dependencies (this may take a minute)…',
                [
                    'command' => '`composer install`',
                ]),
            self::ACTION_COMPOSER_REMOVE => t('Updating Composer dependencies (this may take a minute)…',
                [
                    'command' => '`composer remove`',
                ]),
            self::ACTION_FINISH => t('Finishing up…'),
            self::ACTION_UPDATE_LICENSE_INFO => t('Updating license info…'),
            default => throw new RuntimeException('Invalid action: '.$action),
        };
    }

    /**
     * Sets the state info for when the job is done.
     */
    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected function finishedState(array $state = []): array
    {
        if (! isset($state['status']) && ! isset($state['error'])) {
            $state['status'] = t('All done!');
        }

        $state['finished'] = true;
        $state['returnUrl'] = $this->returnUrl();

        return $state;
    }

    /**
     * Runs the migrations for a given list of handles.
     *
     * @param  string[]  $handles
     */
    protected function runMigrations(array $handles): ?Response
    {
        try {
            $this->updates->runMigrations($handles);
        } catch (MigrateException $e) {
            $ownerName = $e->ownerName;
            $ownerHandle = $e->ownerHandle;
            /** @var Throwable $e */
            $e = $e->getPrevious();

            $error = 'Migration failed: '.$e->getMessage();

            Log::error($error, [__METHOD__]);
            report($e);

            $options = [
                [
                    'label' => t('Troubleshoot'),
                    'url' => 'https://craftcms.com/knowledge-base/failed-updates',
                ],
            ];

            if ($ownerHandle !== 'craft' && ($plugin = $this->plugins->getPlugin($ownerHandle)) !== null) {
                $email = $plugin->developerEmail;
            }

            $email ??= 'support@craftcms.com';

            $options[] = [
                'label' => t('Send for help'),
                'email' => $email,
                'subject' => $ownerName.' update failure',
            ];

            return $this->send([
                'error' => t('One of {name}’s migrations failed.', ['name' => $ownerName]),
                'errorDetails' => $e::class.': '.$e->getMessage(),
                'options' => $options,
            ]);
        }

        return null;
    }

    /**
     * Attempts to install a plugin by its handle.
     *
     *
     * @return array{bool, string|null} Array with installation results
     */
    protected function installPluginInternal(string $handle, ?string $edition = null): array
    {
        try {
            $this->plugins->installPlugin($handle, $edition);
            $success = true;
            $errorDetails = null;
        } catch (Throwable $e) {
            $success = false;

            Log::error('Plugin installation failed: '.$e->getMessage(), [__METHOD__]);

            $errorDetails = $e::class.': '.$e->getMessage();
        }

        // Put the real response back
        return [$success, $errorDetails];
    }

    /**
     * Returns the hashed data for JS.
     */
    protected function hashedData(): string
    {
        $data = Json::encode($this->data);

        return $this->legacyData ? Crypt::encrypt($data) : $this->dataEncrypter()->encrypt($data);
    }

    /**
     * Aborts with a 403 unless the current user can perform updates.
     */
    protected function requirePerformUpdates(): void
    {
        abort_unless($this->request->craftUser()?->can('performUpdates'), 403, 'You do not have permission to perform updates.');
    }

    /**
     * Returns the encrypter for updater data.
     *
     * Its key is derived from the app key and this controller’s class, so values encrypted with
     * the app key elsewhere (e.g. via the `|hash` filter) can’t be passed off as updater data,
     * and updater data from one controller can’t be replayed to another.
     */
    private function dataEncrypter(): Encrypter
    {
        $appKey = app(Encrypter::class)->getKey();

        return new Encrypter(
            hash_hkdf('sha256', $appKey, strlen($appKey), 'craft-updater:'.static::class),
            config('app.cipher'),
        );
    }

    /**
     * Returns the error details for a Composer error.
     *
     * @param  Throwable  $e  The exception that was thrown
     * @param  string  $output  The Composer output
     */
    private function composerErrorDetails(Throwable $e, string $output): string
    {
        $details = [];

        $message = trim($e->getMessage());
        if ($message && $message !== 'An error occurred') {
            $details[] = t('Error:').' '.$message;
        }

        $output = trim(strip_tags($output));
        if ($output) {
            $details[] = t('Composer output:').' '.$output;
        }

        if (empty($details)) {
            $details[] = 'Exception of class '.$e::class.' was thrown.';
        }

        return implode("\n\n", $details);
    }
}
