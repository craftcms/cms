<?php

declare(strict_types=1);

use CraftCms\Cms\Ai\Http\Controllers\AccountController as AiAccountController;
use CraftCms\Cms\Ai\Http\Controllers\GuidanceController as AiGuidanceController;
use CraftCms\Cms\Ai\Http\Controllers\SettingsController as AiSettingsController;
use CraftCms\Cms\Ai\Http\Controllers\SkillsController as AiSkillsController;
use CraftCms\Cms\Ai\Tasks\Assistant;
use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Auth\LoginRateLimiter;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Experiment\Http\Middleware\RequireExperiment;
use CraftCms\Cms\Gql\Http\Middleware\AuthenticateAccessToken as AuthenticateGqlAccessToken;
use CraftCms\Cms\Gql\Settings as GqlSettings;
use CraftCms\Cms\Http\Controllers\AllActivityController;
use CraftCms\Cms\Http\Controllers\Assets\EditAssetController;
use CraftCms\Cms\Http\Controllers\Assets\IndexController as AssetsIndexController;
use CraftCms\Cms\Http\Controllers\Auth\LoginController;
use CraftCms\Cms\Http\Controllers\Auth\SetPasswordController;
use CraftCms\Cms\Http\Controllers\Auth\TwoFactorAuthenticationController;
use CraftCms\Cms\Http\Controllers\Auth\VerifyEmailController;
use CraftCms\Cms\Http\Controllers\BaseUpdaterController;
use CraftCms\Cms\Http\Controllers\CommandPaletteController;
use CraftCms\Cms\Http\Controllers\ConfigSyncController;
use CraftCms\Cms\Http\Controllers\ContentIndexController;
use CraftCms\Cms\Http\Controllers\Dashboard\DashboardController;
use CraftCms\Cms\Http\Controllers\Elements\CompareElementsController;
use CraftCms\Cms\Http\Controllers\Elements\EditElementController;
use CraftCms\Cms\Http\Controllers\Elements\ElementActivityController;
use CraftCms\Cms\Http\Controllers\Elements\ElementRedirectController;
use CraftCms\Cms\Http\Controllers\Elements\ElementRevisionsController;
use CraftCms\Cms\Http\Controllers\Elements\PreviewElementController;
use CraftCms\Cms\Http\Controllers\Entries\CreateEntryController;
use CraftCms\Cms\Http\Controllers\Entries\EntriesIndexController;
use CraftCms\Cms\Http\Controllers\FieldsController;
use CraftCms\Cms\Http\Controllers\Gql\ApiController as GqlApiController;
use CraftCms\Cms\Http\Controllers\Gql\GraphiqlController;
use CraftCms\Cms\Http\Controllers\Gql\IndexController as GqlIndexController;
use CraftCms\Cms\Http\Controllers\Gql\SchemasController;
use CraftCms\Cms\Http\Controllers\Gql\SettingsController as GqlSettingsController;
use CraftCms\Cms\Http\Controllers\Gql\TokensController;
use CraftCms\Cms\Http\Controllers\Import\ImportPlansController;
use CraftCms\Cms\Http\Controllers\Import\ImportRunsController;
use CraftCms\Cms\Http\Controllers\InstallController;
use CraftCms\Cms\Http\Controllers\NotificationsController;
use CraftCms\Cms\Http\Controllers\PluginsController;
use CraftCms\Cms\Http\Controllers\PluginStore\PluginStoreController;
use CraftCms\Cms\Http\Controllers\PluginStore\RemoveController;
use CraftCms\Cms\Http\Controllers\QueueController;
use CraftCms\Cms\Http\Controllers\ReleasesController;
use CraftCms\Cms\Http\Controllers\Settings\AddressSettingsController;
use CraftCms\Cms\Http\Controllers\Settings\CpNavigationController;
use CraftCms\Cms\Http\Controllers\Settings\DashboardSettingsController;
use CraftCms\Cms\Http\Controllers\Settings\EmailSettingsController;
use CraftCms\Cms\Http\Controllers\Settings\EntryTypesController;
use CraftCms\Cms\Http\Controllers\Settings\ExperimentsSettingsController;
use CraftCms\Cms\Http\Controllers\Settings\GeneralSettingsController;
use CraftCms\Cms\Http\Controllers\Settings\ImageTransformsController;
use CraftCms\Cms\Http\Controllers\Settings\RoutesController;
use CraftCms\Cms\Http\Controllers\Settings\SectionsController;
use CraftCms\Cms\Http\Controllers\Settings\SettingsIndexController;
use CraftCms\Cms\Http\Controllers\Settings\SiteGroupsController;
use CraftCms\Cms\Http\Controllers\Settings\SitesController;
use CraftCms\Cms\Http\Controllers\Settings\Users\UserFieldsController;
use CraftCms\Cms\Http\Controllers\Settings\Users\UserGroupsController;
use CraftCms\Cms\Http\Controllers\Settings\Users\UserSettingsController;
use CraftCms\Cms\Http\Controllers\Settings\VolumesController;
use CraftCms\Cms\Http\Controllers\Settings\WorkflowsController;
use CraftCms\Cms\Http\Controllers\Updates\UpdaterController;
use CraftCms\Cms\Http\Controllers\Users\AddressesController;
use CraftCms\Cms\Http\Controllers\Users\IndexController as UsersIndexController;
use CraftCms\Cms\Http\Controllers\Users\PasskeysController;
use CraftCms\Cms\Http\Controllers\Users\PasswordController;
use CraftCms\Cms\Http\Controllers\Users\PermissionsController;
use CraftCms\Cms\Http\Controllers\Users\PersonalAccessTokensController;
use CraftCms\Cms\Http\Controllers\Users\PreferencesController;
use CraftCms\Cms\Http\Controllers\Users\SignInProvidersController;
use CraftCms\Cms\Http\Controllers\Users\UsersController;
use CraftCms\Cms\Http\Controllers\Utilities\ClearCachesController;
use CraftCms\Cms\Http\Controllers\Utilities\DbBackupController;
use CraftCms\Cms\Http\Controllers\Utilities\DeprecationErrorsController;
use CraftCms\Cms\Http\Controllers\Utilities\FindAndReplaceController;
use CraftCms\Cms\Http\Controllers\Utilities\MigrationsController;
use CraftCms\Cms\Http\Controllers\Utilities\ProjectConfigController;
use CraftCms\Cms\Http\Controllers\Utilities\SystemMessagesController;
use CraftCms\Cms\Http\Controllers\Utilities\UtilitiesController;
use CraftCms\Cms\Http\Controllers\Workflows\UserReviewController;
use CraftCms\Cms\Http\Controllers\Workflows\WorkflowTransitionsController;
use CraftCms\Cms\Http\Middleware\EnsureTwoFactorChallengeIsRecent;
use CraftCms\Cms\Http\Middleware\RequireAdmin;
use CraftCms\Cms\Http\Middleware\RequireAdminChanges;
use CraftCms\Cms\Http\Middleware\RequireConfirmedPassword;
use CraftCms\Cms\Http\Middleware\RequireEdition;
use CraftCms\Cms\Mcp\Http\Controllers\SettingsController as McpSettingsController;
use CraftCms\Cms\Queue\Listeners\InjectQueueRunner;
use CraftCms\Cms\Route\Routes as CraftRoutes;
use CraftCms\Cms\Sitemap\Http\Controllers\SettingsController as SitemapSettingsController;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\PathTraversalDetected;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;

/**
 * Admin requests that do not require a login
 */
Route::allowDuringMaintenance()->prefix('install')->group(function (): void {
    Route::get('/', [InstallController::class, 'index']);
    Route::post('/', [InstallController::class, 'install']);
    Route::post('validate-db', [InstallController::class, 'validateDb']);
    Route::post('validate-account', [InstallController::class, 'validateAccount']);
    Route::post('validate-site', [InstallController::class, 'validateSite']);
});

Route::allowDuringMaintenance()->prefix('updates')->name('updates.')->group(function (): void {
    // The updater page is posted to, so reloading it requests this URL.
    Route::get('/', fn (): Redirector|\Illuminate\Http\RedirectResponse => redirect(route('craft.cp.utilities.show', ['id' => 'updates'])))->name('utility');
    Route::post('/', [UpdaterController::class, 'index'])->name('index');
    Route::post(UpdaterController::ACTION_FORCE_UPDATE, [UpdaterController::class, 'forceUpdate'])->name('force-update');
    Route::post(UpdaterController::ACTION_BACKUP, [UpdaterController::class, 'backup'])->name('backup');
    Route::post(UpdaterController::ACTION_SERVER_CHECK, [UpdaterController::class, 'serverCheck'])->name('server-check');
    Route::post(UpdaterController::ACTION_REVERT, [UpdaterController::class, 'revert'])->name('revert');
    Route::post(UpdaterController::ACTION_MIGRATE, [UpdaterController::class, 'migrate'])->name('migrate');
    Route::post(BaseUpdaterController::ACTION_PRECHECK, [UpdaterController::class, 'precheck'])->name('precheck');
    Route::post(BaseUpdaterController::ACTION_RECHECK_COMPOSER, [UpdaterController::class, 'recheckComposer'])->name('recheck-composer');
    Route::post(BaseUpdaterController::ACTION_COMPOSER_INSTALL, [UpdaterController::class, 'composerInstall'])->name('composer-install');
    Route::post(BaseUpdaterController::ACTION_COMPOSER_REMOVE, [UpdaterController::class, 'composerRemove'])->name('composer-remove');
    Route::post(BaseUpdaterController::ACTION_FINISH, [UpdaterController::class, 'finish'])->name('finish');
    Route::post(BaseUpdaterController::ACTION_UPDATE_LICENSE_INFO, [UpdaterController::class, 'updateLicenseInfo'])->name('update-license-info');
});

Route::allowDuringMaintenance()->metadata([InjectQueueRunner::RUN_QUEUE => true])->group(function (): void {
    Route::get(CpAuthPath::Login->value, [LoginController::class, 'showLogin']);
    Route::post(CpAuthPath::Login->value, [LoginController::class, 'attemptLogin'])->middleware('throttle:'.LoginRateLimiter::NAME)->name('login.attempt')->allowDuring2faSetup();
    Route::match(['get', 'post'], CpAuthPath::Logout->value, [LoginController::class, 'logout'])->name('logout')->allowDuring2faSetup();
    Route::get(CpAuthPath::TwoFactorChallenge->value, [TwoFactorAuthenticationController::class, 'showForm'])->middleware(EnsureTwoFactorChallengeIsRecent::class);
    Route::get(CpAuthPath::SetPassword->value, [SetPasswordController::class, 'show'])->allowDuring2faSetup();
    Route::post(CpAuthPath::SetPassword->value, [SetPasswordController::class, 'store'])->name('set-password.store')->allowDuring2faSetup();
    Route::get(CpAuthPath::VerifyEmail->value, [VerifyEmailController::class, 'show'])->allowDuring2faSetup();
    Route::post(CpAuthPath::VerifyEmail->value, [VerifyEmailController::class, 'store'])->name('verify-email.store')->allowDuring2faSetup();
});

/**
 * Admin requests that require a login
 */
Route::middleware(['auth', 'can:accessCp'])->group(function (): void {
    Route::get('/', [DashboardController::class, 'redirect']);
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::post('notifications/mark-read', [NotificationsController::class, 'markRead']);

    Route::prefix('command-palette')->name('command-palette.')->group(function (): void {
        Route::get('/', [CommandPaletteController::class, 'index'])->name('index');
        Route::get('search/{provider}', [CommandPaletteController::class, 'search'])->name('search');
        Route::get('docs', [CommandPaletteController::class, 'docs'])->name('docs');
    });

    Route::middleware(RequireEdition::class.':'.Edition::Pro->value)->group(function (): void {
        Route::resource('releases', ReleasesController::class)
            ->except('edit')
            ->whereNumber('release');

        Route::prefix('releases/{release}')->name('releases.')->whereNumber('release')->group(function (): void {
            Route::get('preview', [ReleasesController::class, 'preview'])->name('preview');
            Route::post('validate', [ReleasesController::class, 'validateRelease'])->name('validate');
            Route::get('schedule', [ReleasesController::class, 'scheduleModal'])->name('scheduleModal');
            Route::post('schedule', [ReleasesController::class, 'schedule'])->name('schedule');
            Route::post('unschedule', [ReleasesController::class, 'unschedule'])->name('unschedule');
            Route::get('publish', [ReleasesController::class, 'publishModal'])->name('publishModal');
            Route::post('publish', [ReleasesController::class, 'publish'])->name('publish');
            Route::post('drafts', [ReleasesController::class, 'attach'])->name('attach');
            Route::delete('drafts/{draft}', [ReleasesController::class, 'detach'])->whereNumber('draft')->name('detach');
        });
    });

    Route::prefix('workflows')->middleware(RequireEdition::class.':'.Edition::Pro->value)->group(function (): void {
        Route::post('submit', [WorkflowTransitionsController::class, 'submit']);
        Route::post('{workflowRun}/override', [WorkflowTransitionsController::class, 'override']);
        Route::post('{workflowRun}/restart', [WorkflowTransitionsController::class, 'restart']);
        Route::post('{workflowRun}/prepare-for-editing', [WorkflowTransitionsController::class, 'prepareForEditing']);
        Route::prefix('{workflowRun}/stages/{stage}')->group(function (): void {
            Route::post('comment', [WorkflowTransitionsController::class, 'comment']);
            Route::post('user-review/approve', [UserReviewController::class, 'approve']);
            Route::post('user-review/request-changes', [UserReviewController::class, 'requestChanges']);
            Route::post('user-review/request-review', [UserReviewController::class, 'requestReview']);
        });
    });

    Route::get('utilities', [UtilitiesController::class, 'index']);

    // DeprecationErrors
    Route::get('utilities/deprecation-errors/{logId}', [DeprecationErrorsController::class, 'show'])->whereNumber('logId')->name('utilities.deprecation-errors.show');
    Route::delete('utilities/deprecation-errors/{logId}', [DeprecationErrorsController::class, 'destroy']);
    Route::delete('utilities/deprecation-errors', [DeprecationErrorsController::class, 'destroyAll']);

    Route::post('utilities/migrations/apply', MigrationsController::class);
    Route::post('utilities/clear-caches', [ClearCachesController::class, 'clearCaches']);
    Route::post('utilities/clear-caches/invalidate-tags', [ClearCachesController::class, 'invalidateTags']);
    Route::post('utilities/db-backup', DbBackupController::class);
    Route::get('utilities/db-backup/download', [DbBackupController::class, 'download']);
    Route::post('utilities/find-and-replace', FindAndReplaceController::class);

    Route::prefix('utilities/project-config')->group(function (): void {
        Route::post('rebuild', [ProjectConfigController::class, 'rebuild']);
        Route::post('discard', [ProjectConfigController::class, 'discard']);
        Route::get('download', [ProjectConfigController::class, 'download']);
    });

    Route::prefix('utilities/queue-manager')->group(function (): void {
        Route::post('jobs', [QueueController::class, 'jobs']);
        Route::post('release-all', [QueueController::class, 'cancelAll']);
        Route::post('retry-all', [QueueController::class, 'retryAll']);
        Route::post('{id}/release', [QueueController::class, 'cancel']);
        Route::post('{id}/retry', [QueueController::class, 'retry']);
    });

    // The rest of the utilities
    Route::get('utilities/{id}/{extra?}', [UtilitiesController::class, 'show'])
        ->where('extra', '.*')
        ->name('utilities.show');

    // SystemMessages
    Route::get('system-messages/{key}', [SystemMessagesController::class, 'show']);
    Route::post('system-messages', [SystemMessagesController::class, 'store']);

    // AI Guidance
    Route::post('ai-guidance', [AiGuidanceController::class, 'store']);
    Route::get('ai-skills', [AiSkillsController::class, 'index']);
    Route::get('ai-skills/new', [AiSkillsController::class, 'create']);
    Route::get('ai-skills/{skillId}', [AiSkillsController::class, 'edit'])->whereNumber('skillId');
    Route::post('ai-skills', [AiSkillsController::class, 'store']);
    Route::patch('ai-skills/{skillId}', [AiSkillsController::class, 'update'])->whereNumber('skillId');
    Route::delete('ai-skills/{skillId}', [AiSkillsController::class, 'destroy'])->whereNumber('skillId');

    Route::middleware(RequireAdminChanges::class)->group(function (): void {
        Route::get('settings/addresses', [AddressSettingsController::class, 'index']);
        Route::post('settings/addresses', [AddressSettingsController::class, 'store']);
    });

    Route::allowDuringMaintenance()->prefix('pluginstore/remove')->middleware(RequireAdminChanges::class)->group(function (): void {
        Route::post('/', [RemoveController::class, 'index']);
        Route::post(BaseUpdaterController::ACTION_PRECHECK, [RemoveController::class, 'precheck']);
        Route::post(BaseUpdaterController::ACTION_RECHECK_COMPOSER, [RemoveController::class, 'recheckComposer']);
        Route::post(BaseUpdaterController::ACTION_COMPOSER_REMOVE, [RemoveController::class, 'composerRemove']);
        Route::post(BaseUpdaterController::ACTION_FINISH, [RemoveController::class, 'finish']);
    });

    /**
     * Elements
     */
    $idSlugParams = [
        'id' => '\d+',
        'slug' => '(?:-[^\/]*)?',
    ];

    Route::get('preview/{id}{slug?}', PreviewElementController::class)->where($idSlugParams);
    Route::get('edit/{id}{slug?}', ElementRedirectController::class)->where($idSlugParams);
    Route::get('compare/{id}', CompareElementsController::class)->whereNumber('id')->name('elements.compare');
    Route::get('compare/{fromId}/{toId}', CompareElementsController::class)->whereNumber(['fromId', 'toId'])->name('elements.compare-elements');
    Route::get('edit/{uid}', ElementRedirectController::class);
    Route::get('revisions/{id}{slug}', [ElementRevisionsController::class, 'index'])->where($idSlugParams);
    Route::get('entries/{section}/{id}{slug}/revisions', [ElementRevisionsController::class, 'index'])->where($idSlugParams);
    Route::get('content/{page}/{section}/{id}{slug}/revisions', [ElementRevisionsController::class, 'index'])->where([
        ...$idSlugParams,
        'page' => '[^\/]+',
    ]);
    Route::get('entries/{section}/{id}{slug?}/activity', [ElementActivityController::class, 'index'])->where($idSlugParams);
    Route::get('content/{page}/{section}/{id}{slug?}/activity', [ElementActivityController::class, 'index'])->where([
        ...$idSlugParams,
        'page' => '[^\/]+',
    ]);
    Route::get('assets/edit/{id}{slug}', EditAssetController::class)->where($idSlugParams);
    Route::get('entries/{section}/{id}{slug?}', EditElementController::class)->where($idSlugParams);
    Route::get('content/{page}/{section}/{id}{slug?}', EditElementController::class)->where([
        ...$idSlugParams,
        'page' => '[^\/]+',
    ]);

    /**
     * Entries & Content
     */
    Route::get('entries', EntriesIndexController::class);
    Route::get('entries/{sectionHandle}', EntriesIndexController::class);
    Route::get('entries/{section}/new', CreateEntryController::class);

    Route::get('content', EntriesIndexController::class);
    // Registered before the index route, which would otherwise match
    // `content/{section}/new` with `new` as its section handle.
    Route::get('content/{section}/new', CreateEntryController::class);
    Route::get('content/{page}/{sectionHandle?}', ContentIndexController::class)
        ->name('content.index')
        ->where('page', '[^\/]+');

    /**
     * Import
     */
    Route::middleware([RequireExperiment::class.':import', 'can:viewImportPlans'])->group(function (): void {
        Route::get('import', [ImportPlansController::class, 'index'])->name('import.index');
        Route::middleware('can:saveImportPlans')->get('import/new', [ImportPlansController::class, 'create'])->name('import.create');
        Route::get('import/activity', [ImportRunsController::class, 'index'])->name('import.activity.index');
        Route::get('import/activity/{runId}', [ImportRunsController::class, 'show'])->name('import.activity.show');
        Route::get('import/activity/{runId}/items', [ImportRunsController::class, 'items'])->name('import.activity.items');
        Route::get('import/activity/{runId}/item-data', [ImportRunsController::class, 'itemData'])->name('import.activity.item-data');
        Route::get('import/{handle}', [ImportPlansController::class, 'edit'])->name('import.edit');
        Route::get('import/{handle}/steps/{uid}', [ImportPlansController::class, 'editStep'])->name('import.steps.edit');
        Route::get('import/{handle}/steps/{uid}/mapping', [ImportPlansController::class, 'editStepMapping'])->name('import.steps.mapping');
    });
    /**
     * Users
     */
    Route::get('myaccount', [UsersController::class, 'edit']);
    Route::get('myaccount/addresses', [AddressesController::class, 'index']);
    Route::get('myaccount/permissions', [PermissionsController::class, 'index']);
    Route::patch('myaccount/permissions', [PermissionsController::class, 'update']);
    Route::get('myaccount/passkeys', [PasskeysController::class, 'index']);
    Route::get('myaccount/password', [PasswordController::class, 'index']);
    Route::get('myaccount/preferences', [PreferencesController::class, 'index']);
    Route::patch('myaccount/preferences', [PreferencesController::class, 'update']);
    Route::get('myaccount/tokens', [PersonalAccessTokensController::class, 'index']);
    Route::middleware('can:'.Assistant::PERMISSION)->group(function (): void {
        Route::get('myaccount/ai-assistant', [AiAccountController::class, 'index']);
        Route::patch('myaccount/ai-assistant', [AiAccountController::class, 'update']);
    });
    Route::get('myaccount/sign-in-providers', [SignInProvidersController::class, 'index']);
    Route::post('myaccount/sign-in-providers/{provider}/connect', [SignInProvidersController::class, 'connect']);
    Route::delete('myaccount/sign-in-providers/{provider}', [SignInProvidersController::class, 'destroy']);

    Route::middleware([
        RequireEdition::class.':'.Edition::Team->value,
    ])->group(function (): void {
        Route::get('users/new', [UsersController::class, 'create']);
        Route::get('users/{userId}', [UsersController::class, 'edit'])->whereNumber('userId');
        Route::get('users/{userId}/addresses', [AddressesController::class, 'index'])->whereNumber('userId');
        Route::get('users/{userId}/permissions', [PermissionsController::class, 'index'])->whereNumber('userId');
        Route::patch('users/{userId}/permissions', [PermissionsController::class, 'update'])->whereNumber('userId');
    });

    Route::get('users/{slug?}', UsersIndexController::class)->name('users.index');

    /**
     * Assets
     */
    // Route::get('assets/edit/{id}-{filename}', EditElementController::class); - TODO
    Route::get('assets/{defaultSource?}', AssetsIndexController::class)
        ->name('assets.index')
        ->where('defaultSource', '(?!edit(?:/|$)).*');

    /**
     * Routes that require admin, but do not require admin changes
     */
    Route::middleware([
        RequireAdmin::class,
    ])->group(function (): void {
        Route::middleware(RequireExperiment::class.':import')->get('activity', AllActivityController::class);

        Route::prefix('config-sync')->group(function (): void {
            Route::post('/', [ConfigSyncController::class, 'index']);
            Route::post(ConfigSyncController::ACTION_RETRY, [ConfigSyncController::class, 'retry']);
            Route::post(ConfigSyncController::ACTION_APPLY_YAML_CHANGES, [ConfigSyncController::class, 'applyYamlChanges']);
            Route::post(ConfigSyncController::ACTION_REGENERATE_YAML, [ConfigSyncController::class, 'regenerateYaml']);
            Route::post(ConfigSyncController::ACTION_UNINSTALL_PLUGIN, [ConfigSyncController::class, 'uninstallPlugin']);
            Route::post(ConfigSyncController::ACTION_INSTALL_PLUGIN, [ConfigSyncController::class, 'installPlugin']);
            Route::post(BaseUpdaterController::ACTION_PRECHECK, [ConfigSyncController::class, 'precheck']);
            Route::post(BaseUpdaterController::ACTION_RECHECK_COMPOSER, [ConfigSyncController::class, 'recheckComposer']);
            Route::allowDuringMaintenance()->post(BaseUpdaterController::ACTION_FINISH, [ConfigSyncController::class, 'finish']);
        });

        // Index page
        Route::get('settings', SettingsIndexController::class)
            ->name('settings.index');

        Route::get('settings/ai', [AiSettingsController::class, 'index'])
            ->name('settings.ai.index');
        Route::post('settings/ai', [AiSettingsController::class, 'store'])
            ->middleware(RequireAdminChanges::class)
            ->name('settings.ai.store');
        Route::post('settings/ai/render-ui', [AiSettingsController::class, 'renderUi'])
            ->middleware(RequireAdminChanges::class)
            ->name('settings.ai.render-ui');

        Route::get('settings/experiments', [ExperimentsSettingsController::class, 'index'])
            ->name('settings.experiments.index');
        Route::post('settings/experiments/{handle}/install', [ExperimentsSettingsController::class, 'install'])
            ->middleware(RequireAdminChanges::class)
            ->name('settings.experiments.install');
        Route::post('settings/experiments/{handle}/uninstall', [ExperimentsSettingsController::class, 'uninstall'])
            ->middleware(RequireAdminChanges::class)
            ->name('settings.experiments.uninstall');

        Route::get('settings/sitemaps', [SitemapSettingsController::class, 'index'])
            ->middleware(RequireExperiment::class.':sitemaps')
            ->name('settings.sitemaps.index');
        Route::post('settings/sitemaps', [SitemapSettingsController::class, 'store'])
            ->middleware([RequireExperiment::class.':sitemaps', RequireAdminChanges::class])
            ->name('settings.sitemaps.store');
        Route::post('settings/sitemaps/render-ui', [SitemapSettingsController::class, 'renderUi'])
            ->middleware([RequireExperiment::class.':sitemaps', RequireAdminChanges::class])
            ->name('settings.sitemaps.render-ui');

        Route::get('settings/mcp', [McpSettingsController::class, 'index'])
            ->name('settings.mcp.index');
        Route::post('settings/mcp', [McpSettingsController::class, 'store'])
            ->middleware(RequireAdminChanges::class)
            ->name('settings.mcp.store');
        Route::post('settings/mcp/render-ui', [McpSettingsController::class, 'renderUi'])
            ->middleware(RequireAdminChanges::class)
            ->name('settings.mcp.render-ui');

        // Entry types
        Route::prefix('settings/entry-types')->name('settings.entry-types.')->group(function (): void {
            Route::get('/', [EntryTypesController::class, 'index'])->name('index');

            Route::middleware(RequireAdminChanges::class)->group(function (): void {
                Route::get('new', [EntryTypesController::class, 'create'])->name('create');
                Route::post('/', [EntryTypesController::class, 'store'])->name('store');
                Route::delete('{entryType}', [EntryTypesController::class, 'destroy'])->name('destroy');
            });

            Route::get('{entryType}', [EntryTypesController::class, 'edit'])->name('edit');
        });

        // Workflows
        Route::prefix('settings/workflows')->name('settings.workflows.')->middleware(RequireEdition::class.':'.Edition::Pro->value)->group(function (): void {
            Route::get('/', [WorkflowsController::class, 'index'])->name('index');

            Route::middleware(RequireAdminChanges::class)->group(function (): void {
                Route::get('new', [WorkflowsController::class, 'create'])->name('create');
                Route::post('/', [WorkflowsController::class, 'store'])->name('store');
                Route::patch('{workflow}', [WorkflowsController::class, 'update'])->name('update');
                Route::delete('{workflow}', [WorkflowsController::class, 'destroy'])->name('destroy');
            });

            Route::get('{workflow}', [WorkflowsController::class, 'edit'])->name('edit');
        });

        // Control panel navigations
        Route::prefix('settings/cp-nav')->name('settings.cp-nav.')->group(function (): void {
            Route::get('/', [CpNavigationController::class, 'index'])->name('index');
            Route::get('default', [CpNavigationController::class, 'editDefault'])->name('default');
            Route::post('item-settings', [CpNavigationController::class, 'itemSettings'])->name('item-settings');
            Route::post('item-settings/apply', [CpNavigationController::class, 'applyItemSettings'])
                ->middleware(RequireAdminChanges::class)
                ->name('apply-item-settings');
            Route::put('default', [CpNavigationController::class, 'updateDefault'])
                ->middleware(RequireAdminChanges::class)
                ->name('update-default');

            Route::middleware(RequireEdition::class.':'.Edition::Pro->value)->group(function (): void {
                Route::middleware(RequireAdminChanges::class)->group(function (): void {
                    Route::post('reorder', [CpNavigationController::class, 'reorder'])->name('reorder');
                    Route::put('{groupUid}', [CpNavigationController::class, 'update'])->name('update');
                    Route::delete('{groupUid}', [CpNavigationController::class, 'destroy'])->name('destroy');
                });

                Route::get('{groupUid}', [CpNavigationController::class, 'edit'])->name('edit');
            });
        });

        // The default dashboard
        Route::prefix('settings/dashboard')->name('settings.dashboard.')->group(function (): void {
            Route::get('/', [DashboardSettingsController::class, 'index'])->name('index');
            Route::post('preview', [DashboardSettingsController::class, 'preview'])->name('preview');
            Route::put('/', [DashboardSettingsController::class, 'updateDefault'])
                ->middleware(RequireAdminChanges::class)
                ->name('update-default');

            Route::middleware(RequireEdition::class.':'.Edition::Pro->value)->group(function (): void {
                Route::middleware(RequireAdminChanges::class)->group(function (): void {
                    Route::post('reorder', [DashboardSettingsController::class, 'reorder'])->name('reorder');
                    Route::put('{groupUid}', [DashboardSettingsController::class, 'update'])->name('update');
                    Route::delete('{groupUid}', [DashboardSettingsController::class, 'destroy'])->name('destroy');
                });

                Route::get('{groupUid}', [DashboardSettingsController::class, 'edit'])->name('edit');
            });
        });

        // Fields
        Route::prefix('settings/fields')->name('settings.fields.')->group(function (): void {
            Route::get('/', [FieldsController::class, 'index'])->name('index');
            Route::middleware(RequireAdminChanges::class)->get('edit', [FieldsController::class, 'edit']);
            Route::get('edit/{fieldId}', [FieldsController::class, 'edit'])->whereNumber('fieldId')->name('edit');

            Route::middleware(RequireAdminChanges::class)->group(function (): void {
                Route::get('new', [FieldsController::class, 'create'])->name('create');
                Route::post('/', [FieldsController::class, 'store']);
                Route::delete('{fieldId}', [FieldsController::class, 'destroy'])->whereNumber('fieldId')->name('destroy');
            });
        });

        // General
        Route::allowDuringMaintenance()
            ->get('settings/general', [GeneralSettingsController::class, 'index'])
            ->name('settings.general.index');
        Route::allowDuringMaintenance()
            ->post('settings/general', [GeneralSettingsController::class, 'store'])
            ->name('settings.general.store');
        Route::allowDuringMaintenance()
            ->post('settings/general/maintenance-mode', [GeneralSettingsController::class, 'maintenanceMode'])
            ->name('settings.general.maintenance-mode');

        // Email
        Route::get('settings/email', [EmailSettingsController::class, 'index'])
            ->name('settings.email.index');
        Route::post('settings/email', [EmailSettingsController::class, 'store'])
            ->middleware([RequireAdminChanges::class])
            ->name('settings.email.store');
        Route::post('settings/email/test', [EmailSettingsController::class, 'test'])
            ->name('settings.email.test');

        // GraphQL
        Route::get('settings/graphql', [GqlSettingsController::class, 'index'])
            ->name('settings.graphql.index');
        Route::post('settings/graphql', [GqlSettingsController::class, 'store'])
            ->middleware(RequireAdminChanges::class)
            ->name('settings.graphql.store');
        Route::post('settings/graphql/render-ui', [GqlSettingsController::class, 'renderUi'])
            ->middleware(RequireAdminChanges::class)
            ->name('settings.graphql.render-ui');

        Route::prefix('settings/graphql/schemas')->name('settings.graphql.schemas.')->group(function (): void {
            Route::middleware(RequireAdminChanges::class)->get('new', [SchemasController::class, 'create'])->name('create');
            Route::get('{schemaId}', [SchemasController::class, 'edit'])->whereNumber('schemaId')->name('edit');
            // The public schema’s settings are on the GraphQL settings screen
            Route::get('public', fn (): Redirector|\Illuminate\Http\RedirectResponse => redirect(route('craft.cp.settings.graphql.index')));

            Route::middleware(RequireAdminChanges::class)->group(function (): void {
                Route::delete('{schemaId}', [SchemasController::class, 'destroy'])->whereNumber('schemaId')->name('destroy');

                Route::middleware(RequireConfirmedPassword::class)->group(function (): void {
                    Route::post('/', [SchemasController::class, 'store'])->name('store');
                    Route::patch('{schemaId}', [SchemasController::class, 'update'])->whereNumber('schemaId')->name('update');
                });
            });
        });

        // Schemas used to be managed under GraphQL
        Route::get('graphql/schemas/{path?}', fn (?string $path = null): Redirector|\Illuminate\Http\RedirectResponse => redirect(cp_url($path === null ? 'settings/graphql' : "settings/graphql/schemas/$path")))
            ->where('path', 'new|public|\d+');

        // Yields to the GraphQL endpoint at `/graphql` without a control panel trigger, where the endpoint's route replaces
        // it, or follows it as a fallback when routes are cached. With one, its parameterized path would match before the
        // endpoint's, so the endpoint can't be put there.
        $gqlIndexYields = app(CraftRoutes::class)->cpTriggerRoutePrefix() === '';
        Route::get('graphql', GqlIndexController::class)
            ->defaults(GqlSettings::ROUTE_MARKER, $gqlIndexYields)
            ->setFallback($gqlIndexYields);
        Route::get('graphql/explore', GraphiqlController::class);
        // GraphiQL’s requests, which are authenticated by the admin’s session and so stay in the control panel
        Route::allowDuringMaintenance()
            ->middleware(AuthenticateGqlAccessToken::class)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->any('graphql/api', GqlApiController::class)
            ->name('graphql.api');

        Route::prefix('graphql/tokens')->name('graphql.tokens.')->group(function (): void {
            Route::get('/', [TokensController::class, 'index'])->name('index');
            Route::get('new', [TokensController::class, 'create'])->name('create');
            Route::get('{tokenId}', [TokensController::class, 'edit'])->whereNumber('tokenId')->name('edit');
            Route::post('generate', [TokensController::class, 'generate'])->name('generate');

            Route::middleware(RequireConfirmedPassword::class)->group(function (): void {
                Route::post('/', [TokensController::class, 'store'])->name('store');
                Route::patch('{tokenId}', [TokensController::class, 'update'])->whereNumber('tokenId')->name('update');
                Route::post('{tokenId}/access-token', [TokensController::class, 'accessToken'])->whereNumber('tokenId')->name('accessToken');
            });
        });

        Route::middleware(RequireAdminChanges::class)->group(function (): void {
            Route::delete('graphql/tokens/{tokenId}', [TokensController::class, 'destroy'])->whereNumber('tokenId')->name('graphql.tokens.destroy');
        });

        // Plugins
        Route::prefix('settings/plugins')->group(function (): void {
            Route::get('/', [PluginsController::class, 'index']);

            Route::middleware(RequireAdminChanges::class)->group(function (): void {
                // Registered before `{handle}`, which would otherwise take them for plugin handles.
                Route::post('enable-all', [PluginsController::class, 'enableAll'])->name('settings.plugins.enable-all');
                Route::post('disable-all', [PluginsController::class, 'disableAll'])->name('settings.plugins.disable-all');
                Route::post('{handle}/install', [PluginsController::class, 'install']);
                Route::post('{handle}/uninstall', [PluginsController::class, 'uninstall']);
                Route::post('{handle}/enable', [PluginsController::class, 'enable']);
                Route::post('{handle}/disable', [PluginsController::class, 'disable']);
                Route::post('{handle}/switch-edition', [PluginsController::class, 'switchEdition']);
                Route::post('{handle}/render-ui', [PluginsController::class, 'renderSettingsUi']);
                Route::post('{handle}', [PluginsController::class, 'saveSettings']);
            });

            Route::get('{handle}', [PluginsController::class, 'editSettings']);
        });
        Route::prefix('plugin-store')->group(function (): void {
            Route::get('/', [PluginStoreController::class, 'index']);
            Route::get('categories/{id}', [PluginStoreController::class, 'category'])->whereNumber('id');
            Route::get('featured/{handle}', [PluginStoreController::class, 'featured']);
            Route::get('developer/{id}', [PluginStoreController::class, 'developer'])->whereNumber('id');
            Route::get('search', [PluginStoreController::class, 'search']);
            Route::get('buy-all-trials', [PluginStoreController::class, 'buyAllTrials']);
            Route::get('buy/{handle}/{edition?}', [PluginStoreController::class, 'buy']);
            Route::get('upgrade-craft', [PluginStoreController::class, 'upgradeCraft']);
            Route::get('{handle}/{tab?}', [PluginStoreController::class, 'plugin'])
                ->where('tab', 'reviews|editions|changelog');
        });

        // Rebrand
        // @TODO: Remove when rebrand assets are refactored
        Route::get('rebrand/{type}/{filename}', function (string $type, string $filename): Response {
            abort_unless(in_array($type, ['icon', 'logo'], true), 404);

            $disk = Storage::disk('rebrand');
            $directory = realpath($disk->path($type));
            abort_if($directory === false, 404);

            try {
                $file = realpath($disk->path("$type/$filename"));
            } catch (CorruptedPathDetected|PathTraversalDetected) {
                abort(404);
            }

            abort_unless($file !== false && str_starts_with($file, $directory.DIRECTORY_SEPARATOR) && is_file($file), 404);

            return ResponseHeaders::preventCaching(response()->file($file));
        })->where('filename', '.*');

        // Routes
        Route::prefix('settings/routes')->name('settings.routes.')->group(function (): void {
            Route::get('/', [RoutesController::class, 'index'])->name('index');
            Route::get('{uid}', [RoutesController::class, 'edit'])->name('edit');

            Route::middleware(RequireAdminChanges::class)->group(function (): void {
                Route::get('new', [RoutesController::class, 'create'])->name('create');
                Route::post('/', [RoutesController::class, 'store'])->name('store');
                Route::patch('{uid}', [RoutesController::class, 'update'])->name('update');
                Route::delete('{uid}', [RoutesController::class, 'destroy'])->name('destroy');
                Route::post('reorder', [RoutesController::class, 'reorder'])->name('reorder');
            });
        });

        // Sections
        Route::get('settings/sections', [SectionsController::class, 'index'])
            ->name('settings.sections.index');
        Route::middleware(RequireAdminChanges::class)->group(function (): void {
            Route::get('settings/sections/new', [SectionsController::class, 'create'])->name('settings.sections.create');
            Route::post('settings/sections/render-ui', [SectionsController::class, 'renderUi']);
        });
        Route::get('settings/sections/{section}', [SectionsController::class, 'edit'])->name('settings.sections.edit');
        Route::middleware(RequireAdminChanges::class)->delete('settings/sections/{section}', [SectionsController::class, 'destroy'])->name('settings.sections.destroy');
        Route::middleware(RequireAdminChanges::class)->post('sections/sections', [SectionsController::class, 'store']);

        // Volumes
        Route::prefix('settings/assets')->group(function (): void {
            Route::get('/', [VolumesController::class, 'index'])->name('settings.assets.volumes.index');

            Route::prefix('volumes')->name('settings.assets.volumes.')->group(function (): void {
                Route::middleware(RequireAdminChanges::class)->get('new', [VolumesController::class, 'create'])->name('create');
                Route::get('{volumeId}', [VolumesController::class, 'edit'])->whereNumber('volumeId')->name('edit');

                Route::middleware(RequireAdminChanges::class)->group(function (): void {
                    Route::post('ui', [VolumesController::class, 'renderUi']);
                    Route::delete('{volumeId}', [VolumesController::class, 'destroy'])->whereNumber('volumeId')->name('destroy');
                    Route::post('/', [VolumesController::class, 'store']);
                });
            });
        });

        // Transforms
        Route::prefix('settings/assets/transforms')->name('settings.assets.transforms.')->group(function (): void {
            Route::get('/', [ImageTransformsController::class, 'index'])->name('index');

            Route::middleware(RequireAdminChanges::class)->group(function (): void {
                Route::get('new', [ImageTransformsController::class, 'create'])->name('create');
                Route::post('/', [ImageTransformsController::class, 'store']);
                Route::post('ui', [ImageTransformsController::class, 'renderUi']);
                Route::delete('{transformId}', [ImageTransformsController::class, 'destroy'])->name('destroy');
            });

            Route::get('{transformHandle}', [ImageTransformsController::class, 'edit'])->name('edit');
        });

        // Sites
        Route::get('settings/sites', [SitesController::class, 'index'])
            ->name('settings.sites.index');
        Route::middleware(RequireAdminChanges::class)
            ->group(function (): void {
                Route::get('settings/sites/new', [SitesController::class, 'create'])->name('settings.sites.create');
                Route::post('settings/sites/ui', [SitesController::class, 'renderUi']);
                Route::post('settings/sites/reorder', [SitesController::class, 'reorder'])->name('settings.sites.reorder');
                Route::post('settings/sites', [SitesController::class, 'store']);
                Route::delete('settings/sites/{site}', [SitesController::class, 'destroy'])->name('settings.sites.destroy');
            });
        Route::get('settings/sites/{site}', [SitesController::class, 'edit'])->name('settings.sites.edit');

        // Site Groups
        Route::middleware(RequireAdminChanges::class)
            ->group(function (): void {
                Route::post('settings/site-groups', [SiteGroupsController::class, 'store']);
                Route::delete('settings/site-groups/{groupId}', [SiteGroupsController::class, 'destroy'])
                    ->name('settings.site-groups.destroy');
            });

        // User settings index
        if (Edition::isAtLeast(Edition::Team)) {
            Route::get('settings/users', [UserGroupsController::class, 'index'])->name('settings.users.groups.index');
        } else {
            Route::get('settings/users', fn (): Redirector|\Illuminate\Http\RedirectResponse => redirect(cp_url('settings/users/fields')));
        }
        Route::get('settings/users/fields', [UserFieldsController::class, 'index']);
        Route::middleware(RequireAdminChanges::class)
            ->post('settings/users/fields', [UserFieldsController::class, 'store']);

        // User groups
        Route::middleware([RequireEdition::class.':'.Edition::Team->value])->group(function (): void {
            Route::middleware([
                RequireEdition::class.':'.Edition::Pro->value,
                RequireAdminChanges::class,
            ])->group(function (): void {
                Route::get('settings/users/groups/new', [UserGroupsController::class, 'create'])->name('settings.users.groups.create');
                Route::post('settings/users/groups', [UserGroupsController::class, 'store'])->whereNumber('groupId');
                Route::delete('settings/users/groups/{groupId}', [UserGroupsController::class, 'destroy'])
                    ->whereNumber('groupId')
                    ->name('settings.users.groups.destroy');
            });
            Route::get('settings/users/groups/{userGroup}', [UserGroupsController::class, 'edit'])
                ->name('settings.users.groups.edit');
            Route::middleware(RequireAdminChanges::class)
                ->post('settings/users/groups/{groupId}', [UserGroupsController::class, 'updateTeam'])
                ->whereNumber('groupId');
        });

        // User settings
        Route::get('settings/users/settings', [UserSettingsController::class, 'index'])->name('settings.users.index');
        Route::middleware(RequireAdminChanges::class)->group(function (): void {
            Route::post('settings/users/settings/render-ui', [UserSettingsController::class, 'renderUi']);
            Route::post('settings/users/settings', [UserSettingsController::class, 'store']);
        });
    });

});
