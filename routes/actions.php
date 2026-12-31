<?php

declare(strict_types=1);

use CraftCms\Cms\Ai\Http\Controllers\AssistantController;
use CraftCms\Cms\Ai\Tasks\Assistant;
use CraftCms\Cms\Auth\LoginRateLimiter;
use CraftCms\Cms\Auth\TwoFactorRateLimiter;
use CraftCms\Cms\Canary\Http\AutoUpdateController;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Experiment\Http\Middleware\RequireExperiment;
use CraftCms\Cms\Http\Controllers\AddressesController;
use CraftCms\Cms\Http\Controllers\ApiController;
use CraftCms\Cms\Http\Controllers\App\AboutCraftController;
use CraftCms\Cms\Http\Controllers\App\CpAlertsController;
use CraftCms\Cms\Http\Controllers\App\HealthCheckController;
use CraftCms\Cms\Http\Controllers\App\LicensesController;
use CraftCms\Cms\Http\Controllers\App\PluginsController;
use CraftCms\Cms\Http\Controllers\App\RenderController;
use CraftCms\Cms\Http\Controllers\Assets\ActionController as AssetsActionController;
use CraftCms\Cms\Http\Controllers\Assets\FolderController as AssetsFolderController;
use CraftCms\Cms\Http\Controllers\Assets\GenerateAltTextController;
use CraftCms\Cms\Http\Controllers\Assets\IconController as AssetsIconController;
use CraftCms\Cms\Http\Controllers\Assets\ImageEditorController;
use CraftCms\Cms\Http\Controllers\Assets\PreviewController as AssetsPreviewController;
use CraftCms\Cms\Http\Controllers\Assets\ResolveUploadConflictController;
use CraftCms\Cms\Http\Controllers\Assets\TransformController;
use CraftCms\Cms\Http\Controllers\Assets\UploadSessionController as AssetUploadSessionController;
use CraftCms\Cms\Http\Controllers\Auth\LoginController;
use CraftCms\Cms\Http\Controllers\Auth\PasskeyController;
use CraftCms\Cms\Http\Controllers\Auth\SessionInfoController;
use CraftCms\Cms\Http\Controllers\Auth\SetPasswordController;
use CraftCms\Cms\Http\Controllers\Auth\TwoFactorAuthenticationController;
use CraftCms\Cms\Http\Controllers\Auth\VerifyEmailController;
use CraftCms\Cms\Http\Controllers\BaseUpdaterController;
use CraftCms\Cms\Http\Controllers\ConditionsController;
use CraftCms\Cms\Http\Controllers\Dashboard\DashboardTabsController;
use CraftCms\Cms\Http\Controllers\Dashboard\Widgets\FeedController;
use CraftCms\Cms\Http\Controllers\Dashboard\Widgets\NewUsersController;
use CraftCms\Cms\Http\Controllers\Dashboard\WidgetsController;
use CraftCms\Cms\Http\Controllers\DeletionBlockersController;
use CraftCms\Cms\Http\Controllers\EditionController;
use CraftCms\Cms\Http\Controllers\Elements\ActivityCommentsController;
use CraftCms\Cms\Http\Controllers\Elements\ActivityMentionSuggestionsController;
use CraftCms\Cms\Http\Controllers\Elements\ActivityTimelineController;
use CraftCms\Cms\Http\Controllers\Elements\CompareFieldChangesController;
use CraftCms\Cms\Http\Controllers\Elements\CreateElementController;
use CraftCms\Cms\Http\Controllers\Elements\DeleteElementController;
use CraftCms\Cms\Http\Controllers\Elements\DeleteElementsController;
use CraftCms\Cms\Http\Controllers\Elements\DuplicateElementController;
use CraftCms\Cms\Http\Controllers\Elements\EditElementController;
use CraftCms\Cms\Http\Controllers\Elements\ElementActivityController;
use CraftCms\Cms\Http\Controllers\Elements\ElementDraftsController;
use CraftCms\Cms\Http\Controllers\Elements\ElementIndex\ElementIndexController;
use CraftCms\Cms\Http\Controllers\Elements\ElementIndex\ElementIndexSourcesController;
use CraftCms\Cms\Http\Controllers\Elements\ElementIndex\ElementIndexViewStateController;
use CraftCms\Cms\Http\Controllers\Elements\ElementIndex\ExportElementIndexController;
use CraftCms\Cms\Http\Controllers\Elements\ElementIndex\SaveElementIndexElementsController;
use CraftCms\Cms\Http\Controllers\Elements\ElementRevisionsController;
use CraftCms\Cms\Http\Controllers\Elements\ElementSelectorModalController;
use CraftCms\Cms\Http\Controllers\Elements\ElementSelectorModalMatchController;
use CraftCms\Cms\Http\Controllers\Elements\ElementSourcesController;
use CraftCms\Cms\Http\Controllers\Elements\PasteableElementsController;
use CraftCms\Cms\Http\Controllers\Elements\PerformElementActionController;
use CraftCms\Cms\Http\Controllers\Elements\SaveElementController;
use CraftCms\Cms\Http\Controllers\Elements\SearchController as ElementSearchController;
use CraftCms\Cms\Http\Controllers\Elements\UpdateFieldLayoutController;
use CraftCms\Cms\Http\Controllers\Elements\ValidateElementController;
use CraftCms\Cms\Http\Controllers\Entries\CreateEntryController;
use CraftCms\Cms\Http\Controllers\Entries\MoveEntryToSectionController;
use CraftCms\Cms\Http\Controllers\Entries\ReassignEntriesModalController;
use CraftCms\Cms\Http\Controllers\Entries\StoreEntryController;
use CraftCms\Cms\Http\Controllers\FieldsController;
use CraftCms\Cms\Http\Controllers\IconController;
use CraftCms\Cms\Http\Controllers\Import\ImportPlansController;
use CraftCms\Cms\Http\Controllers\MatrixController;
use CraftCms\Cms\Http\Controllers\MigrateController;
use CraftCms\Cms\Http\Controllers\NestedElementsController;
use CraftCms\Cms\Http\Controllers\PluginStore\InstallController as PluginStoreInstallController;
use CraftCms\Cms\Http\Controllers\PreviewController;
use CraftCms\Cms\Http\Controllers\QueueController;
use CraftCms\Cms\Http\Controllers\RelationalFieldsController;
use CraftCms\Cms\Http\Controllers\Settings\EntryTypesController;
use CraftCms\Cms\Http\Controllers\Settings\VolumesController;
use CraftCms\Cms\Http\Controllers\StructuresController;
use CraftCms\Cms\Http\Controllers\Updates\UpdatesController;
use CraftCms\Cms\Http\Controllers\UploadSessionController;
use CraftCms\Cms\Http\Controllers\Users\ActivateController;
use CraftCms\Cms\Http\Controllers\Users\AuthMethodController;
use CraftCms\Cms\Http\Controllers\Users\EnableController;
use CraftCms\Cms\Http\Controllers\Users\ImpersonationController;
use CraftCms\Cms\Http\Controllers\Users\PasskeysController as UserPasskeysController;
use CraftCms\Cms\Http\Controllers\Users\PasswordController;
use CraftCms\Cms\Http\Controllers\Users\PersonalAccessTokensController;
use CraftCms\Cms\Http\Controllers\Users\PhotoController;
use CraftCms\Cms\Http\Controllers\Users\RecoveryCodesController;
use CraftCms\Cms\Http\Controllers\Users\SaveUserController;
use CraftCms\Cms\Http\Controllers\Users\SuspendController;
use CraftCms\Cms\Http\Controllers\Users\UnlockController;
use CraftCms\Cms\Http\Controllers\Utilities\AssetIndexesController;
use CraftCms\Cms\Http\Controllers\Utilities\UtilitiesController;
use CraftCms\Cms\Http\Middleware\EnsureTwoFactorChallengeIsRecent;
use CraftCms\Cms\Http\Middleware\RequireAdmin;
use CraftCms\Cms\Http\Middleware\RequireAdminChanges;
use CraftCms\Cms\Http\Middleware\RequireConfirmedPassword;
use CraftCms\Cms\Http\Middleware\RequireEdition;
use CraftCms\Cms\Http\Middleware\RequireToken;
use CraftCms\Cms\Http\Middleware\SendBroadcasts;
use CraftCms\Cms\Http\Middleware\StartSessionWithoutPersistence;
use CraftCms\Cms\Route\Routes as CraftRoutes;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

$routes = app(CraftRoutes::class);
$sharedActionRouteGroups = $routes->actionTriggerRoutePrefix() === $routes->cpActionTriggerRoutePrefix()
    ? [[$routes->cpActionTriggerRoutePrefix(), ['craft.cp']]]
    : [
        [$routes->actionTriggerRoutePrefix(), ['craft.web']],
        [$routes->cpActionTriggerRoutePrefix(), ['craft.cp']],
    ];

/**
 * Actions that are accessible both with and without CP can be registered here.
 */
foreach ($sharedActionRouteGroups as [$prefix, $middleware]) {
    Route::prefix($prefix)->middleware($middleware)->group(function () use ($middleware): void {
        Route::post('assets/uploads', [AssetUploadSessionController::class, 'store'])
            ->middleware('throttle:60,1')
            ->name(in_array('craft.cp', $middleware, true) ? 'craft.cp.uploads.store' : 'craft.uploads.store');

        Route::prefix('uploads')
            ->name(in_array('craft.cp', $middleware, true) ? 'craft.cp.uploads.' : 'craft.uploads.')
            ->group(function (): void {
                Route::any('{upload}/transfer', [UploadSessionController::class, 'transfer'])->whereUuid('upload')->name('transfer');
                Route::get('{upload}', [UploadSessionController::class, 'status'])->whereUuid('upload')->name('status');
                Route::post('{upload}/complete', [UploadSessionController::class, 'complete'])->whereUuid('upload')->name('complete');
                Route::delete('{upload}', [UploadSessionController::class, 'destroy'])->whereUuid('upload')->name('destroy');
            });

        // App
        Route::allowDuringMaintenance()->get('app/health-check', HealthCheckController::class);
        // Used by front-end screens too, such as two-step verification setup
        Route::allowDuring2faSetup()->any('app/icon-svg', [IconController::class, 'svg']);

        // Auth
        Route::allowDuringMaintenance()->allowDuring2faSetup()->group(function (): void {
            Route::middleware([EnsureTwoFactorChallengeIsRecent::class, 'throttle:'.TwoFactorRateLimiter::NAME])->group(function (): void {
                Route::post('auth/verify-totp', [TwoFactorAuthenticationController::class, 'verify']);
                Route::post('auth/verify-recovery-code', [TwoFactorAuthenticationController::class, 'verifyRecoveryCode']);
            });
            Route::post('auth/passkey-request-options', [PasskeyController::class, 'requestOptions']);
            Route::post('users/login', [LoginController::class, 'attemptLogin'])
                ->middleware('throttle:'.LoginRateLimiter::NAME);
            Route::post('users/login-with-passkey', [PasskeyController::class, 'login'])
                ->middleware('throttle:'.LoginRateLimiter::NAME);
            Route::match(['get', 'post'], 'users/logout', [LoginController::class, 'logout']);
            Route::any('users/redirect', [LoginController::class, 'redirect']);
            Route::post('users/set-password', [SetPasswordController::class, 'store']);
            Route::post('users/verify-email', [VerifyEmailController::class, 'store']);
            Route::any('users/session-info', [SessionInfoController::class, 'show'])
                ->middleware(StartSessionWithoutPersistence::class)
                ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class]);
            Route::post('users/renew-session', [SessionInfoController::class, 'renew'])
                ->middleware('auth');
            Route::get('users/login-methods', [SessionInfoController::class, 'loginMethods']);
        });
        // Not allowed during 2FA setup, since signed-in users can send reset emails to other users
        Route::allowDuringMaintenance()->middleware(
            in_array('craft.cp', $middleware) ? null : 'throttle:password-reset'
        )->post('users/send-password-reset-email', [PasswordController::class, 'sendPasswordResetEmail']);
        Route::any('users/get-elevated-session-timeout', [SessionInfoController::class, 'confirmTimeout'])
            ->middleware(StartSessionWithoutPersistence::class)
            ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
            ->allowDuring2faSetup();
        // Front-end users need an elevated session to set up two-step verification
        Route::post('users/confirm-password', [SessionInfoController::class, 'confirmPassword'])
            ->allowDuring2faSetup()
            ->middleware(in_array('craft.cp', $middleware, true) ? ['auth', 'can:accessCp'] : ['auth'])
            ->block();
        Route::post('users/save-user', SaveUserController::class);

        // Asset Transforms (anonymous access)
        // Transforms are streamed, so a lazy session would always be saved and make them uncacheable.
        Route::any('assets/generate-transform', [TransformController::class, 'generate'])
            ->metadata([StartSessionWithoutPersistence::NEVER_SAVE => true])
            ->middleware(StartSessionWithoutPersistence::class)
            ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, SendBroadcasts::class]);

        // Queue
        Route::any('queue/run', [QueueController::class, 'run']);
        // Polled, so it reads the session without saving it, which would
        // otherwise keep the session from ever expiring.
        Route::middleware(['auth', 'can:accessCp', StartSessionWithoutPersistence::class])
            ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class])
            ->get('queue/get-job-info', [QueueController::class, 'jobInfo']);
    });
}

/**
 * Actions that are accessible without CP can be registered here.
 */
Route::prefix($routes->actionTriggerRoutePrefix())->group(function (): void {
    // Post-deploy webhooks call this without a session or CSRF token
    Route::allowDuringMaintenance()->post('migrate', MigrateController::class)
        ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class]);

    Route::middleware(['auth'])->group(function (): void {
        Route::post('entries/save-entry', StoreEntryController::class);
        Route::post('users/save-address', [CraftCms\Cms\Http\Controllers\Users\AddressesController::class, 'store']);
        Route::post('users/delete-address', [CraftCms\Cms\Http\Controllers\Users\AddressesController::class, 'destroy']);

        // The current user’s own auth methods, which front-end users need to set up two-step verification
        Route::allowDuring2faSetup()->group(function (): void {
            Route::post('auth/method-setup-html', [AuthMethodController::class, 'setupHtml']);
            Route::post('auth/method-listing-html', [AuthMethodController::class, 'listingHtml']);
            Route::post('auth/remove-method', [AuthMethodController::class, 'destroy']);
            Route::post('auth/generate-recovery-codes', [RecoveryCodesController::class, 'generate']);
            Route::post('auth/download-recovery-codes', [RecoveryCodesController::class, 'download']);
        });
    });

    Route::middleware([RequireToken::class])->group(function (): void {
        Route::any('users/impersonate-with-token', [ImpersonationController::class, 'withToken']);
        Route::any('assets/download-file', [AssetsActionController::class, 'downloadFile']);
    });
});

Route::prefix($routes->cpActionTriggerRoutePrefix())->middleware(['craft.cp'])->group(function (): void {
    /**
     * Actions not needing auth
     */
    Route::any('app/get-utilities-badge-count', [UtilitiesController::class, 'badgeCount']);
    Route::any('app/icon-picker-options', [IconController::class, 'pickerOptions']);

    /**
     * Actions needing auth
     */
    Route::middleware(['auth', 'can:accessCp'])->group(function (): void {
        // Addresses
        Route::post('addresses/fields', [AddressesController::class, 'fields']);

        // App
        Route::get('app/about', AboutCraftController::class);
        Route::any('app/api-headers', [ApiController::class, 'headers']);
        Route::post('app/process-api-response-headers', [ApiController::class, 'processResponseHeaders']);
        Route::post('app/get-cp-alerts', [CpAlertsController::class, 'index']);
        Route::post('app/shun-cp-alert', [CpAlertsController::class, 'destroy']);
        Route::post('app/set-license-shun-cookie', [LicensesController::class, 'setShunCookie']);
        Route::middleware(RequireAdmin::class)->post('app/get-plugin-license-info', [PluginsController::class, 'getLicenseInfo']);
        Route::middleware(RequireAdminChanges::class)->post('app/update-plugin-license', [PluginsController::class, 'updateLicense']);

        // Craft CMS Canary auto-updates
        Route::middleware(RequireAdminChanges::class)->group(function (): void {
            // Tabs ask these in the background, including hourly updates, which mustn't keep an idle session alive
            Route::middleware(StartSessionWithoutPersistence::class)
                ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class])
                ->group(function (): void {
                    Route::post('canary/check-for-update', [AutoUpdateController::class, 'check']);
                    Route::post('canary/status', [AutoUpdateController::class, 'status']);
                    Route::post('canary/update', [AutoUpdateController::class, 'update']);
                });
        });
        // Refetched whenever an element is saved, which can be before the save's redirect lands, so it reads the
        // session without saving it, and leaves the messages and broadcasts queued for the page being redirected to.
        Route::middleware(StartSessionWithoutPersistence::class)
            ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, SendBroadcasts::class])
            ->post('app/render-elements', [RenderController::class, 'elements']);
        Route::post('app/render-components', [RenderController::class, 'components']);
        Route::post('app/render-markdown', [RenderController::class, 'markdown']);

        // Auth methods
        Route::allowDuring2faSetup()->group(function (): void {
            Route::post('auth/method-setup-html', [AuthMethodController::class, 'setupHtml']);
            Route::post('auth/method-listing-html', [AuthMethodController::class, 'listingHtml']);
            Route::post('auth/remove-method', [AuthMethodController::class, 'destroy']);

            Route::post('auth/passkey-creation-options', [UserPasskeysController::class, 'creationOptions']);
            Route::post('auth/verify-passkey-creation', [UserPasskeysController::class, 'verifyCreation']);
            Route::post('auth/delete-passkey', [UserPasskeysController::class, 'delete']);

            Route::post('auth/generate-recovery-codes', [RecoveryCodesController::class, 'generate']);
            Route::post('auth/download-recovery-codes', [RecoveryCodesController::class, 'download']);
        });

        Route::post('users/create-token', [PersonalAccessTokensController::class, 'store']);
        Route::post('users/update-token', [PersonalAccessTokensController::class, 'update']);
        Route::post('users/revoke-token', [PersonalAccessTokensController::class, 'destroy']);

        // Conditions
        Route::post('conditions/render', [ConditionsController::class, 'show']);
        Route::post('conditions/render-rule', [ConditionsController::class, 'rule']);
        Route::post('conditions/validate', [ConditionsController::class, 'validate']);

        // Edition
        Route::middleware([RequireAdmin::class])->group(function (): void {
            Route::post('app/try-edition', [EditionController::class, 'tryEdition']);
            Route::post('app/switch-to-licensed-edition', [EditionController::class, 'switchToLicensedEdition']);
        });

        // Elements
        Route::post('delete-elements/deletion-blockers', [DeleteElementsController::class, 'deletionBlockers']);
        Route::post('delete-elements/delete', [DeleteElementsController::class, 'destroy']);
        Route::any('delete-elements/replace-relations-modal', [DeleteElementsController::class, 'replaceRelationsModal']);
        Route::post('delete-elements/replace-relations', [DeleteElementsController::class, 'replaceRelations']);
        Route::any('delete-elements/replace-references-modal', [DeleteElementsController::class, 'replaceReferencesModal']);
        Route::post('delete-elements/replace-references', [DeleteElementsController::class, 'replaceReferences']);
        Route::post('deletion-blockers', DeletionBlockersController::class);

        Route::post('elements/create', CreateElementController::class);
        Route::any('elements/edit', EditElementController::class);
        Route::post('elements/save', [SaveElementController::class, 'store']);
        Route::post('elements/save-nested-element-for-derivative', [SaveElementController::class, 'storeForDerivative']);
        Route::post('elements/delete', [DeleteElementController::class, 'destroy']);
        Route::post('elements/delete-for-site', [DeleteElementController::class, 'destroyForSite']);
        Route::post('elements/save-draft', [ElementDraftsController::class, 'store']);
        Route::post('elements/ensure-draft', [ElementDraftsController::class, 'ensure']);
        Route::post('elements/apply-draft', [ElementDraftsController::class, 'apply']);
        Route::post('elements/delete-draft', [ElementDraftsController::class, 'destroy']);
        Route::post('elements/revert', [ElementRevisionsController::class, 'revert']);
        Route::post('elements/validate', ValidateElementController::class);
        Route::post('elements/activity', ActivityTimelineController::class);
        Route::middleware('throttle:60,1')->group(function (): void {
            Route::post('elements/activity/comments', [ActivityCommentsController::class, 'store']);
            Route::patch('elements/activity/comments', [ActivityCommentsController::class, 'update']);
            Route::delete('elements/activity/comments', [ActivityCommentsController::class, 'destroy']);
        });
        Route::get('elements/activity/mentions', ActivityMentionSuggestionsController::class)->middleware('throttle:120,1');
        // Polled, so it reads the session without saving it, which would
        // otherwise keep the session from ever expiring.
        Route::post('elements/recent-activity', ElementActivityController::class)
            ->middleware(StartSessionWithoutPersistence::class)
            ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class]);
        Route::post('elements/update-field-layout', UpdateFieldLayoutController::class);
        Route::post('elements/duplicate', [DuplicateElementController::class, 'duplicate']);
        Route::post('elements/bulk-duplicate', [DuplicateElementController::class, 'bulkDuplicate']);
        Route::post('elements/compare-field-changes', CompareFieldChangesController::class);

        // AI assistant
        Route::middleware('can:'.Assistant::PERMISSION)->group(function (): void {
            Route::get('ai/assistant', [AssistantController::class, 'show']);
            Route::post('ai/assistant', [AssistantController::class, 'run']);
            Route::get('ai/assistant/conversations', [AssistantController::class, 'conversations']);
            Route::post('ai/assistant/context-fields', [AssistantController::class, 'contextFields']);
            Route::get('ai/assistant/mentions', [AssistantController::class, 'mentions'])->middleware('throttle:120,1');
            Route::get('ai/assistant/skills', [AssistantController::class, 'skills'])->middleware('throttle:120,1');
            Route::post('ai/assistant/start', [AssistantController::class, 'start']);
            Route::post('ai/assistant/rename', [AssistantController::class, 'rename']);
            Route::post('ai/assistant/delete', [AssistantController::class, 'destroy']);
        });

        // Element Indexes
        Route::post('element-indexes/source-path', [ElementIndexSourcesController::class, 'sourcePath']);
        Route::post('element-indexes/source-attribute-info', [ElementIndexSourcesController::class, 'sourceAttributeInfo']);
        Route::post('element-indexes/get-elements', [ElementIndexController::class, 'getElements']);
        Route::post('element-indexes/get-more-elements', [ElementIndexController::class, 'getMoreElements']);
        Route::post('element-indexes/count-elements', [ElementIndexController::class, 'countElements']);
        Route::post('element-indexes/get-source-tree-html', [ElementIndexSourcesController::class, 'getSourceTreeHtml']);
        Route::post('element-indexes/filter-hud', [ElementIndexController::class, 'filterHud']);
        Route::post('element-indexes/element-table-html', [ElementIndexController::class, 'elementTableHtml']);
        Route::post('element-indexes/save-elements', SaveElementIndexElementsController::class);
        Route::post('element-indexes/export', ExportElementIndexController::class);
        Route::post('element-indexes/view-state', ElementIndexViewStateController::class);
        Route::post('element-indexes/perform-action', PerformElementActionController::class);
        Route::post('element-search/search', ElementSearchController::class);
        Route::post('element-selector-modals/body', ElementSelectorModalController::class);
        Route::post('element-selector-modals/matches', ElementSelectorModalMatchController::class);
        Route::post('element-selects/pasteable', PasteableElementsController::class);
        Route::middleware([RequireAdminChanges::class])->group(function (): void {
            Route::post('element-index-settings/get-customize-sources-modal-data', [ElementSourcesController::class, 'show']);
            Route::post('element-index-settings/save-customize-sources-modal-settings', [ElementSourcesController::class, 'store']);
            Route::post('element-index-settings/source-settings-ui', [ElementSourcesController::class, 'ui']);
        });

        // Entries
        Route::post('entries/create', CreateEntryController::class);
        Route::post('entries/save-entry', StoreEntryController::class);
        Route::post('entries/move-to-section-modal-data', [MoveEntryToSectionController::class, 'showModal']);
        Route::post('entries/move-to-section', [MoveEntryToSectionController::class, 'move']);
        Route::post('entries/section-entry-ids', [MoveEntryToSectionController::class, 'sectionEntryIds']);
        Route::any('entries/reassign-modal', [ReassignEntriesModalController::class, 'show']);
        Route::post('entries/reassign', [ReassignEntriesModalController::class, 'store']);

        // Entry Types
        Route::middleware([
            RequireAdminChanges::class,
        ])->group(function (): void {
            Route::post('entry-types/render-ui', [EntryTypesController::class, 'renderUi']);
            Route::post('entry-types/render-select', [EntryTypesController::class, 'renderSelect']);
            Route::post('entry-types/render-override-settings', [EntryTypesController::class, 'renderOverrideSettings']);
            Route::post('entry-types/apply-override-settings', [EntryTypesController::class, 'applyOverrideSettings']);
        });

        // Fields
        Route::middleware(RequireAdmin::class)->post('fields/render-field-layout-designer', [FieldsController::class, 'renderFieldLayoutDesigner']);
        Route::middleware([RequireAdminChanges::class])->group(function (): void {
            Route::post('fields/render-ui', [FieldsController::class, 'renderUi']);
            Route::post('fields/render-grouped-entry-type-manager', [FieldsController::class, 'renderGroupedEntryTypeManager']);
            Route::post('fields/render-condition-builder', [FieldsController::class, 'renderConditionBuilder']);
            Route::post('fields/normalize-condition-builder', [FieldsController::class, 'normalizeConditionBuilder']);
            Route::post('fields/render-field-select', [FieldsController::class, 'renderFieldSelect']);
            Route::post('fields/render-layout-component-settings', [FieldsController::class, 'renderLayoutComponentSettings']);
            Route::post('fields/refresh-layout-component-settings', [FieldsController::class, 'refreshLayoutComponentSettings']);
            Route::post('fields/apply-layout-tab-settings', [FieldsController::class, 'applyLayoutTabSettings']);
            Route::post('fields/apply-layout-element-settings', [FieldsController::class, 'applyLayoutElementSettings']);
            Route::post('fields/render-card-preview', [FieldsController::class, 'renderCardPreview']);
        });

        // Import
        Route::middleware([RequireExperiment::class.':import', 'can:viewImportPlans'])->group(function (): void {
            Route::post('import/step-settings', [ImportPlansController::class, 'stepSettings']);
            Route::post('import/step-mapping', [ImportPlansController::class, 'stepMapping']);
            Route::post('import/nested-mapping-cols', [ImportPlansController::class, 'nestedMappingCols']);
            Route::post('import/preview-step', [ImportPlansController::class, 'previewStep']);
            Route::post('import/preview-item', [ImportPlansController::class, 'previewItem']);
            Route::get('import/run-state', [ImportPlansController::class, 'runState']);
        });
        Route::middleware([RequireExperiment::class.':import', 'can:saveImportPlans'])->group(function (): void {
            Route::post('import/save', [ImportPlansController::class, 'store']);
            Route::post('import/duplicate', [ImportPlansController::class, 'duplicate']);
            Route::post('import/validate-step', [ImportPlansController::class, 'validateStep']);
            Route::post('import/save-step', [ImportPlansController::class, 'storeStep']);
            Route::post('import/delete-step', [ImportPlansController::class, 'destroyStep']);
            Route::get('import/source-suggestions', [ImportPlansController::class, 'sourceSuggestions']);
        });
        Route::middleware([RequireExperiment::class.':import', 'can:deleteImportPlans'])->delete('import/delete', [ImportPlansController::class, 'destroy']);
        Route::middleware([RequireExperiment::class.':import', 'can:triggerImportPlans'])->post('import/run', [ImportPlansController::class, 'run']);
        Route::middleware([RequireExperiment::class.':import', 'can:triggerImportPlans'])->post('import/cancel-run', [ImportPlansController::class, 'cancelRun']);

        // Matrix
        Route::post('matrix/default-table-column-options', [MatrixController::class, 'defaultTableColumnOptions']);
        Route::post('matrix/create-entry', [MatrixController::class, 'createEntry']);
        Route::post('matrix/render-blocks', [MatrixController::class, 'renderBlocks']);

        // Nested entries
        Route::post('nested-elements/reorder', [NestedElementsController::class, 'reorder']);
        Route::post('nested-elements/delete', [NestedElementsController::class, 'destroy']);

        // Asset Indexes
        Route::post('asset-indexes/start-indexing', [AssetIndexesController::class, 'startIndexing']);
        Route::post('asset-indexes/stop-indexing-session', [AssetIndexesController::class, 'stopIndexingSession']);
        Route::post('asset-indexes/process-indexing-session', [AssetIndexesController::class, 'processIndexingSession']);
        Route::post('asset-indexes/indexing-session-overview', [AssetIndexesController::class, 'indexingSessionOverview']);
        Route::post('asset-indexes/finish-indexing-session', [AssetIndexesController::class, 'finishIndexingSession']);

        // Assets
        Route::post('assets/resolve-upload-conflict', ResolveUploadConflictController::class);
        Route::post('assets/generate-alt-text', GenerateAltTextController::class);
        Route::post('assets/delete-asset', [AssetsActionController::class, 'deleteAsset']);
        Route::post('assets/move-asset', [AssetsActionController::class, 'moveAsset']);
        Route::post('assets/download-asset', [AssetsActionController::class, 'downloadAsset']);
        Route::any('assets/show-in-folder', [AssetsActionController::class, 'showInFolder']);
        Route::post('assets/move-info', [AssetsActionController::class, 'moveInfo']);
        Route::post('assets/preview-thumb', [AssetsPreviewController::class, 'previewThumb']);
        Route::post('assets/preview-file', [AssetsPreviewController::class, 'previewFile']);
        Route::post('assets/create-folder', [AssetsFolderController::class, 'create']);
        Route::post('assets/delete-folder', [AssetsFolderController::class, 'delete']);
        Route::post('assets/rename-folder', [AssetsFolderController::class, 'rename']);
        Route::post('assets/move-folder', [AssetsFolderController::class, 'move']);
        Route::post('assets/image-editor', [ImageEditorController::class, 'show']);
        Route::get('assets/edit-image', [ImageEditorController::class, 'editImage']);
        Route::post('assets/save-image', [ImageEditorController::class, 'save']);
        Route::post('assets/update-focal-position', [ImageEditorController::class, 'updateFocalPoint']);
        Route::get('assets/icon/{extension?}', AssetsIconController::class);

        // Preview
        Route::any('preview/create-token', [PreviewController::class, 'createToken']);

        // Relational fields
        Route::post('relational-fields/structured-input-html', [RelationalFieldsController::class, 'structuredInputHtml']);
        // Read without saving the session, as `app/render-elements` is
        Route::middleware(StartSessionWithoutPersistence::class)
            ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, SendBroadcasts::class])
            ->post('relational-fields/structured-elements', [RelationalFieldsController::class, 'structuredElements']);

        // Widgets
        Route::post('dashboard/create-widget', [WidgetsController::class, 'store']);
        Route::post('dashboard/save-widget-settings', [WidgetsController::class, 'update']);
        Route::post('dashboard/refresh-widget-settings', [WidgetsController::class, 'refreshSettings']);
        Route::post('dashboard/delete-user-widget', [WidgetsController::class, 'delete']);
        Route::post('dashboard/change-widget-colspan', [WidgetsController::class, 'updateColspan']);
        Route::post('dashboard/change-widget-color', [WidgetsController::class, 'updateColor']);
        Route::post('dashboard/reorder-user-widgets', [WidgetsController::class, 'reorder']);
        Route::post('dashboard/reset-user-widgets', [WidgetsController::class, 'reset']);
        Route::post('dashboard/undo-reset-user-widgets', [WidgetsController::class, 'undoReset']);
        Route::post('dashboard/create-tab', [DashboardTabsController::class, 'store']);
        Route::post('dashboard/rename-tab', [DashboardTabsController::class, 'rename']);
        Route::post('dashboard/reorder-tabs', [DashboardTabsController::class, 'reorder']);
        Route::post('dashboard/delete-tab', [DashboardTabsController::class, 'delete']);
        Route::post('dashboard/move-widget-to-tab', [DashboardTabsController::class, 'moveWidget']);
        Route::post('dashboard/cache-feed-data', [FeedController::class, 'cacheData']);
        Route::post('charts/get-new-users-data', [NewUsersController::class, 'data'])->middleware('can:viewUsers');

        // Volumes
        Route::middleware([RequireAdminChanges::class])->group(function (): void {
            Route::post('volumes/reorder-volumes', [VolumesController::class, 'reorder'])
                ->name('volumes.reorder');
        });

        // Structures
        Route::post('structures/get-element-level-delta', [StructuresController::class, 'getElementLevelDelta']);
        Route::post('structures/move-element', [StructuresController::class, 'moveElement']);

        // Updates
        Route::post('app/check-for-updates', [UpdatesController::class, 'check']);
        Route::post('app/cache-updates', [UpdatesController::class, 'cache']);

        Route::middleware(RequireConfirmedPassword::class)->group(function (): void {
            Route::post('users/save-password', [PasswordController::class, 'store']);
        });

        Route::middleware([RequireEdition::class.':'.Edition::Team->value, 'can:editUsers'])->group(function (): void {
            Route::middleware(RequireConfirmedPassword::class)->group(function (): void {
                Route::post('users/impersonate', [ImpersonationController::class, 'impersonate']);
                Route::post('users/get-impersonation-url', [ImpersonationController::class, 'getUrl']);
            });

            Route::post('users/get-password-reset-url', [PasswordController::class, 'passwordResetUrl']);
            Route::post('users/enable-user', EnableController::class);
            Route::post('users/activate-user', [ActivateController::class, 'activate']);
            Route::post('users/deactivate-user', [ActivateController::class, 'deactivate']);
            Route::post('users/send-activation-email', [ActivateController::class, 'sendActivationEmail']);
            Route::post('users/unlock-user', UnlockController::class);
            Route::post('users/suspend-user', [SuspendController::class, 'suspend']);
            Route::post('users/unsuspend-user', [SuspendController::class, 'unsuspend']);
        });

        Route::post('users/render-photo-input', [PhotoController::class, 'renderInput']);
        Route::post('users/upload-user-photo', [PhotoController::class, 'upload'])->middleware('throttle:60,1');
        Route::post('users/delete-user-photo', [PhotoController::class, 'destroy']);
        Route::post('users/require-password-reset', [PasswordController::class, 'requireReset']);
        Route::post('users/remove-password-reset-requirement', [PasswordController::class, 'removeResetRequirement']);
        Route::post('users/verify-password', [PasswordController::class, 'verifyPassword']);

        Route::allowDuringMaintenance()->prefix('pluginstore/install')->middleware([
            RequireAdminChanges::class,
        ])->group(function (): void {
            Route::post('/', [PluginStoreInstallController::class, 'index']);
            Route::post(PluginStoreInstallController::ACTION_CRAFT_INSTALL, [PluginStoreInstallController::class, 'craftInstall']);
            Route::post(PluginStoreInstallController::ACTION_ENABLE, [PluginStoreInstallController::class, 'enable']);
            Route::post(PluginStoreInstallController::ACTION_MIGRATE, [PluginStoreInstallController::class, 'migrate']);
            Route::post(BaseUpdaterController::ACTION_PRECHECK, [PluginStoreInstallController::class, 'precheck']);
            Route::post(BaseUpdaterController::ACTION_RECHECK_COMPOSER, [PluginStoreInstallController::class, 'recheckComposer']);
            Route::post(BaseUpdaterController::ACTION_COMPOSER_INSTALL, [PluginStoreInstallController::class, 'composerInstall']);
            Route::post(BaseUpdaterController::ACTION_COMPOSER_REMOVE, [PluginStoreInstallController::class, 'composerRemove']);
            Route::post(BaseUpdaterController::ACTION_FINISH, [PluginStoreInstallController::class, 'finish']);
            Route::post(BaseUpdaterController::ACTION_UPDATE_LICENSE_INFO, [PluginStoreInstallController::class, 'updateLicenseInfo']);
        });

    });
});
