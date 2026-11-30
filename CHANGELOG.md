# Release Notes for Craft CMS 6

## Unreleased

> [!WARNING]
> Sites that set `CRAFT_EPHEMERAL` on a read-only filesystem should now turn off automatic project config YAML writes by calling `writeYamlAutomatically(false)` on `CraftCms\Cms\ProjectConfig\ProjectConfig` from a service provider, and make sure Laravel’s storage path is writable. With the Yii adapter installed, `resourceBasePath` should also point to a writable directory, or the `assetManager` component should serve resources published at build time.

- Brightened the live, pending, and expired status colors. ([#20964](https://github.com/craftcms/cms/pull/20964))
- Updated Twig to 3.31.1. ([#21081](https://github.com/craftcms/cms/pull/21081))
- GraphQL requests authenticated with OAuth access tokens now work while the system is offline, for users who can access the site or control panel while it’s offline.
- OAuth access tokens now expire after one hour, and refresh tokens after 30 days, rather than one year. ([#21165](https://github.com/craftcms/cms/pull/21165))
- Improved the performance of searching and filtering element indexes. ([#21170](https://github.com/craftcms/cms/pull/21170))
- Improved the performance of entry indexes and of element indexes with thumbnails. ([#21181](https://github.com/craftcms/cms/issues/21181), [#21188](https://github.com/craftcms/cms/pull/21188), [#21190](https://github.com/craftcms/cms/pull/21190), [#21191](https://github.com/craftcms/cms/pull/21191))
- Improved the performance of edit pages with many fields or nested entries. ([#21077](https://github.com/craftcms/cms/pull/21077))
- Improved the performance of edit pages with many callouts, button groups, and Button Group fields. ([#21039](https://github.com/craftcms/cms/issues/21039), [#21065](https://github.com/craftcms/cms/pull/21065))
- Improved the responsiveness of large control panel pages, which no longer restyle every element whenever content is added or a class or inline style changes. ([#21039](https://github.com/craftcms/cms/issues/21039), [#21150](https://github.com/craftcms/cms/issues/21150), [#21125](https://github.com/craftcms/cms/pull/21125))
- Improved the performance of autosaving and saving entries on MySQL. ([#21180](https://github.com/craftcms/cms/issues/21180), [#21187](https://github.com/craftcms/cms/pull/21187))
- Element indexes now load their rows along with the page, rather than showing placeholders first. ([#21156](https://github.com/craftcms/cms/pull/21156))
- Slideouts now slide in, and step aside for the next one, smoothly while their content renders, easing into place. ([#21155](https://github.com/craftcms/cms/issues/21155), [#21157](https://github.com/craftcms/cms/pull/21157))
- Element selector modals are now taller by default. ([#21067](https://github.com/craftcms/cms/pull/21067))
- Element selector, Customize Sources, stack trace, and element deletion modals now remember the size they were resized to. ([#21045](https://github.com/craftcms/cms/discussions/21045), [#21067](https://github.com/craftcms/cms/pull/21067))
- Navigation section headings and the items after expanded subnavs now have more space above them. ([#21102](https://github.com/craftcms/cms/pull/21102))
- Navigation chevrons are now a step lighter than their labels. ([#21102](https://github.com/craftcms/cms/pull/21102))
- Deleting configuration in the control panel now lists where it’s used and what the deletion affects. ([#21104](https://github.com/craftcms/cms/pull/21104), [#21141](https://github.com/craftcms/cms/pull/21141))
- Soft-deleting elements no longer asks for a second confirmation after the deletion blockers modal. ([#21104](https://github.com/craftcms/cms/pull/21104), [#21141](https://github.com/craftcms/cms/pull/21141))
- Added keyboard shortcuts for collapsing and expanding the global navigation (<kbd>Command</kbd>/<kbd>Ctrl</kbd> + <kbd>\</kbd>) and a page’s sidebar (<kbd>Command</kbd>/<kbd>Ctrl</kbd> + <kbd>Shift</kbd> + <kbd>\</kbd>). They leave focus where it is, and announce the change to screen readers. ([#21160](https://github.com/craftcms/cms/pull/21160))
- Full pages now remember when their sidebar was collapsed, and open later pages with it collapsed too, until a sidebar panel is opened again. ([#21160](https://github.com/craftcms/cms/pull/21160))
- Command palette actions now show their keyboard shortcuts. ([#21194](https://github.com/craftcms/cms/pull/21194))
- Keyboard shortcut keys now take their colors from what they’re in. ([#21194](https://github.com/craftcms/cms/pull/21194))
- `{% expires %}` and Craft’s no-cache headers no longer send the legacy `Expires` and `Pragma` headers. ([#20953](https://github.com/craftcms/cms/pull/20953))
- `csrfInput()` no longer sets no-cache headers itself. Responses containing the CSRF token get them instead. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Added the `element_sources_get` and `element_sources_save` MCP tools, for reading and saving element index sidebars. ([#21112](https://github.com/craftcms/cms/pull/21112))
- Added the `condition_schema` MCP tool, which lists the rules a condition accepts for custom sources, field layout visibility, and relation field selection. ([#21112](https://github.com/craftcms/cms/pull/21112))
- The `configuration_*` MCP tools now reject condition rules that Craft would drop, and accept field layouts in the shape `configuration_get` returns them. ([#21112](https://github.com/craftcms/cms/pull/21112))
- `{% cache %}` tags and cached GraphQL results now refresh when an entry they could include goes live or expires, without a scheduled job. ([#978](https://github.com/craftcms/cms/issues/978), [#9170](https://github.com/craftcms/cms/discussions/9170), [#11743](https://github.com/craftcms/cms/issues/11743), [#16038](https://github.com/craftcms/cms/issues/16038))
- Added the `output` argument to the `@formatDateTime` GraphQL directive. It can be set to `date` or `time` to output only the date or time, using the locale’s date or time format for `short`, `medium`, `long`, and `full`. ([#21084](https://github.com/craftcms/cms/pull/21084))
- Added the `assertCpMessage()`, `assertNoCpMessages()`, and `cpMessages()` `Illuminate\Testing\TestResponse` macros, for testing the control panel messages a response delivers. ([#21161](https://github.com/craftcms/cms/pull/21161))
- Added `CraftCms\Cms\Http\ViewModels\Attributes\UnaffectedByFilters`. ([#21170](https://github.com/craftcms/cms/pull/21170))
- Added `CraftCms\Cms\Element\Queries\ElementQuery::nextColumnDate()` and `nextStatusChangeDate()`.
- Added the `$withStatusChanges` argument to `CraftCms\Cms\Element\ElementCaches::startCollectingCacheInfo()`.
- While GraphQL caching is disabled, GraphQL requests don’t look up when entries go live or expire, so `CraftCms\Cms\Gql\Events\ExecutedGqlQuery::$cacheDuration` leaves those out.
- Added `CraftCms\Cms\Http\ResponseHeaders::cacheControl()`. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Added `CraftCms\Cms\Http\Events\LazySessionSaved`. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Added `Craft.Grid::queueRefreshCols()`. ([#21062](https://github.com/craftcms/cms/pull/21062))
- Added `CraftCms\Cms\Ui\Controls\Number::locale()`. ([#21080](https://github.com/craftcms/cms/issues/21080), [#21107](https://github.com/craftcms/cms/pull/21107))
- `CraftCms\Cms\Queue\BatchedJob` subclasses can now process items from any data source by overriding `loadData()`. ([#21164](https://github.com/craftcms/cms/pull/21164))
- Added `CraftCms\Cms\Queue\ArrayBatcher`. ([#21164](https://github.com/craftcms/cms/pull/21164))
- Added `CraftCms\Cms\Queue\BatchedJob::data()` and `loadData()`. ([#21164](https://github.com/craftcms/cms/pull/21164))
- Added `CraftCms\Cms\Queue\Contracts\Batchable`. ([#21164](https://github.com/craftcms/cms/pull/21164))
- Added `CraftCms\Cms\Queue\CsvBatcher`. ([#21164](https://github.com/craftcms/cms/pull/21164))
- Added `CraftCms\Cms\Queue\JsonlBatcher`. ([#21171](https://github.com/craftcms/cms/pull/21171))
- Added `CraftCms\Cms\Queue\QueryBatcher`. ([#21164](https://github.com/craftcms/cms/pull/21164))
- Deprecated `craft\base\Batchable`. `CraftCms\Cms\Queue\Contracts\Batchable` should be used instead. ([#21164](https://github.com/craftcms/cms/pull/21164))
- Added `CraftCms\Cms\DeletionBlocker\BlockerRegistry` and `SubjectTypeRegistry`. ([#21104](https://github.com/craftcms/cms/pull/21104), [#21141](https://github.com/craftcms/cms/pull/21141))
- Added `CraftCms\Cms\DeletionBlocker\BaseResolvableDeletionBlocker` and `CraftCms\Cms\DeletionBlocker\Contracts\ResolvableDeletionBlockerInterface`. ([#21104](https://github.com/craftcms/cms/pull/21104), [#21141](https://github.com/craftcms/cms/pull/21141))
- Added `CraftCms\Cms\DeletionBlocker\EntryTypeUsageBlocker`, `FieldUsageBlocker`, `SiteSectionsBlocker`, `SourceUsageBlocker`, `TrashedElementsBlocker`, `UserGroupUsageBlocker`, and `UserPhotoVolumeBlocker`. ([#21104](https://github.com/craftcms/cms/pull/21104), [#21141](https://github.com/craftcms/cms/pull/21141))
- Added `CraftCms\Cms\Field\Fields::countElementsWithValues()`. ([#21104](https://github.com/craftcms/cms/pull/21104), [#21141](https://github.com/craftcms/cms/pull/21141))
- Added `CraftCms\Cms\Ui\Nodes\Table::deletionBlockers()`. ([#21104](https://github.com/craftcms/cms/pull/21104), [#21141](https://github.com/craftcms/cms/pull/21141))
- Added the `deletionBlockers` option to `@craftcms/ui` HTTP actions. ([#21104](https://github.com/craftcms/cms/pull/21104), [#21141](https://github.com/craftcms/cms/pull/21141))
- Added `Craft.DeletionBlockersModal`. ([#21104](https://github.com/craftcms/cms/pull/21104), [#21141](https://github.com/craftcms/cms/pull/21141))
- `Craft.ElementDeletionManager` now extends `Craft.DeletionBlockersModal`. ([#21104](https://github.com/craftcms/cms/pull/21104), [#21141](https://github.com/craftcms/cms/pull/21141))
- `Craft.EntryMover` now accepts a `settings` argument, and its `elementIndex` argument can be `null`. ([#21104](https://github.com/craftcms/cms/pull/21104), [#21141](https://github.com/craftcms/cms/pull/21141))
- Removed the `Response::setNoCacheHeaders()` macro. `CraftCms\Cms\Http\ResponseHeaders::setNoCacheHeaders()` should be used instead. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Removed `CraftCms\Cms\Http\ResponseHeaders::$noCache`, `$duration`, `$replace`, and `$headers`, and the `$replace` argument of `ResponseHeaders::setCache()`. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Volumes’ `fs` setting has been renamed to `disk`, in project config, the `volumes` table, and the volume MCP tools. Existing project config is updated automatically, and project config that still uses `fs` can still be applied. ([#20959](https://github.com/craftcms/cms/pull/20959))
- Deprecated `CraftCms\Cms\Asset\Data\Volume::$fsHandle`, `getFsHandle()`, `setFsHandle()`, and `getResolvedFsTarget()`. `$disk`, `getDisk()`, `setDisk()`, and `getResolvedDisk()` should be used instead. ([#20959](https://github.com/craftcms/cms/pull/20959))
- Deprecated the `fsHandle` parameter of the volume MCP tools. `disk` should be used instead. ([#20959](https://github.com/craftcms/cms/pull/20959))
- Added `CraftCms\Cms\Asset\Events\TransformGenerated`. ([#21050](https://github.com/craftcms/cms/pull/21050))
- Deprecated `CraftCms\Cms\Asset\Events\AfterGenerateTransform`. `TransformGenerated` should be used instead. ([#21050](https://github.com/craftcms/cms/pull/21050))
- Deprecated setting general config settings with `CRAFT_` environment variables. They should be set in `config/craft/general.php` instead, with `env()`. ([#21018](https://github.com/craftcms/cms/pull/21018))
- Added the `gql` config setting, which holds the GraphQL API’s settings as a `CraftCms\Cms\Config\GqlConfig` object, and replaces the `enableGql`, `enableGraphqlIntrospection`, `enableGraphqlCaching`, `setGraphqlDatesToSystemTimeZone`, `gqlTypePrefix`, `prefixGqlRootTypes`, `lazyGqlTypes`, `maxGraphqlBatchSize`, `maxGraphqlComplexity`, `maxGraphqlDepth`, and `maxGraphqlResults` config settings. They’re now `gql.enabled`, `gql.enableIntrospection`, `gql.enableCaching`, `gql.setDatesToSystemTimeZone`, `gql.typePrefix`, `gql.prefixRootTypes`, `gql.lazyTypes`, `gql.maxBatchSize`, `gql.maxComplexity`, `gql.maxDepth`, and `gql.maxResults`, and can be set with `CRAFT_GQL` or `CRAFT_GQL_{SETTING}` environment variables, such as `CRAFT_GQL_MAX_DEPTH`. The old settings and their environment variables still work, and log a deprecation warning. ([#20930](https://github.com/craftcms/cms/pull/20930))
- Added the `images`, `backups`, and `queue` config settings, which hold image, database backup, and queue settings as `CraftCms\Cms\Config\ImagesConfig`, `BackupsConfig`, and `QueueConfig` objects. They replace these config settings, which still work and log a deprecation warning. ([#20930](https://github.com/craftcms/cms/pull/20930))
  - `imageDriver`, `defaultImageQuality`, `imageEditorRatios`, `optimizeImageFilesize`, `preserveCmykColorspace`, `preserveExifData`, `preserveImageColorProfiles`, `rotateImagesOnUploadByExifData`, `transformGifs`, `transformSvgs`, `upscaleImages`, and `brokenImagePath`, which are now `images.driver`, `images.defaultQuality`, `images.editorRatios`, `images.optimizeFilesize`, `images.preserveCmykColorspace`, `images.preserveExifData`, `images.preserveColorProfiles`, `images.rotateOnUploadByExifData`, `images.transformGifs`, `images.transformSvgs`, `images.upscale`, and `images.brokenPath`.
  - `backupOnUpdate`, `backupCommand`, `backupCommandFormat`, `restoreCommand`, and `maxBackups`, which are now `backups.onUpdate`, `backups.command`, `backups.commandFormat`, `backups.restoreCommand`, and `backups.max`.
  - `runQueueAutomatically`, `queueName`, `lowPriorityQueueName`, and `trackedQueueNames`, which are now `queue.runAutomatically`, `queue.name`, `queue.lowPriorityName`, and `queue.trackedNames`.
- Added the `assets` config setting, which holds asset settings as a `CraftCms\Cms\Config\AssetsConfig` object. It replaces the `allowedFileExtensions`, `extraAllowedFileExtensions`, `extraFileKinds`, `convertFilenamesToAscii`, `filenameWordSeparator`, `revAssetUrls`, `sanitizeSvgUploads`, `sanitizeCpImageUploads`, `trashedAssetDisk`, `tempAssetUploadDisk`, `uploadSessionDisk`, `uploader`, `uploadChunkSize`, `uploadSessionDuration`, and `maxUploadFileSize` config settings, which are now `assets.revUrls` for `revAssetUrls`, `assets.trashDisk` for `trashedAssetDisk`, `assets.tempUploadDisk` for `tempAssetUploadDisk`, and `assets.{setting}` for the rest. The old settings and their environment variables still work, and log a deprecation warning. ([#20930](https://github.com/craftcms/cms/pull/20930))
- Added the `templates` and `slugs` config settings, which hold template and slug settings as `CraftCms\Cms\Config\TemplatesConfig` and `SlugsConfig` objects. They replace these config settings, which still work and log a deprecation warning. ([#20930](https://github.com/craftcms/cms/pull/20930))
  - `defaultTemplateExtensions`, `indexTemplateFilenames`, `partialTemplatesPath`, `privateTemplateTrigger`, `enableTemplateCaching`, and `compiledTemplatesPath`, which are now `templates.defaultExtensions`, `templates.indexFilenames`, `templates.partialsPath`, `templates.privateTrigger`, `templates.enableCaching`, and `templates.compiledPath`.
  - `allowUppercaseInSlug`, `limitAutoSlugsToAscii`, `slugWordSeparator`, and `maxSlugIncrement`, which are now `slugs.allowUppercase`, `slugs.limitAutoToAscii`, `slugs.wordSeparator`, and `slugs.maxIncrement`.
- Added the `routing`, `security`, `users`, and `garbageCollection` config settings, which hold routing, security, user, and garbage collection settings as `CraftCms\Cms\Config\RoutingConfig`, `SecurityConfig`, `UsersConfig`, and `GarbageCollectionConfig` objects. They replace these config settings, which still work and log a deprecation warning. ([#20930](https://github.com/craftcms/cms/pull/20930))
  - `actionTrigger`, `activateAccountSuccessPath`, `addTrailingSlashesToUrls`, `baseCpUrl`, `cpTrigger`, `invalidUserTokenPath`, `loginPath`, `logoutPath`, `pageTrigger`, `postCpLoginRedirect`, `postLoginRedirect`, `postLogoutRedirect`, `setPasswordPath`, `setPasswordRequestPath`, `setPasswordSuccessPath`, `siteToken`, `tokenParam`, `useSslOnTokenizedUrls`, `verifyEmailPath`, and `verifyEmailSuccessPath`, which are now `routing.actionTrigger`, `routing.activateAccountSuccessPath`, `routing.addTrailingSlashesToUrls`, `routing.baseCpUrl`, `routing.cpTrigger`, `routing.invalidUserTokenPath`, `routing.loginPath`, `routing.logoutPath`, `routing.pageTrigger`, `routing.postCpLoginRedirect`, `routing.postLoginRedirect`, `routing.postLogoutRedirect`, `routing.setPasswordPath`, `routing.setPasswordRequestPath`, `routing.setPasswordSuccessPath`, `routing.siteToken`, `routing.tokenParam`, `routing.useSslOnTokenizedUrls`, `routing.verifyEmailPath`, and `routing.verifyEmailSuccessPath`.
  - `authGuard`, `authPasswordBroker`, `cooldownDuration`, `defaultRateLimit`, `defaultRateLimitDuration`, `defaultTokenDuration`, `disable2fa`, `invalidLoginWindowDuration`, `maxInvalidLogins`, `preventUserEnumeration`, `previewTokenDuration`, `rememberUsernameDuration`, and `storeUserIps`, which are now `security.authGuard`, `security.authPasswordBroker`, `security.cooldownDuration`, `security.defaultRateLimit`, `security.defaultRateLimitDuration`, `security.defaultTokenDuration`, `security.disable2fa`, `security.invalidLoginWindowDuration`, `security.maxInvalidLogins`, `security.preventUserEnumeration`, `security.previewTokenDuration`, `security.rememberUsernameDuration`, and `security.storeUserIps`.
  - `autoLoginAfterAccountActivation`, `deferPublicRegistrationPassword`, `extraLastNamePrefixes`, `extraNameSalutations`, `extraNameSuffixes`, `oauthProviders`, `showFirstAndLastNameFields`, and `useEmailAsUsername`, which are now `users.autoLoginAfterAccountActivation`, `users.deferPublicRegistrationPassword`, `users.extraLastNamePrefixes`, `users.extraNameSalutations`, `users.extraNameSuffixes`, `users.oauthProviders`, `users.showFirstAndLastNameFields`, and `users.useEmailAsUsername`.
  - `activityRetentionDuration`, `purgePendingUsersDuration`, `purgeUnsavedDraftsDuration`, and `softDeleteDuration`, which are now `garbageCollection.activityRetentionDuration`, `garbageCollection.purgePendingUsersDuration`, `garbageCollection.purgeUnsavedDraftsDuration`, and `garbageCollection.softDeleteDuration`.
- Added the `cp` config setting, which holds control panel settings as a `CraftCms\Cms\Config\CpConfig` object. It replaces the `accessibilityDefaults`, `cpHeadTags`, `cpIconPath`, `cpLogoPath`, `defaultCpLanguage`, `defaultCpLocale`, `disabledUtilities`, and `systemTemplateCss` config settings, which are now `cp.accessibilityDefaults`, `cp.headTags`, `cp.iconPath`, `cp.logoPath`, `cp.defaultLanguage`, `cp.defaultLocale`, `cp.disabledUtilities`, and `cp.systemTemplateCss`. The old settings and their environment variables still work, and log a deprecation warning. ([#20930](https://github.com/craftcms/cms/pull/20930))
- Deprecated `CraftCms\Cms\Config\GeneralConfig::getAuthGuard()`, `getAuthPasswordBroker()`, `getPasswordConfirmationKey()`, `getActivateAccountSuccessPath()`, `getVerifyEmailPath()`, `getVerifyEmailSuccessPath()`, `getInvalidUserTokenPath()`, `getLoginPath()`, `getLogoutPath()`, `getPostCpLoginRedirect()`, `getPostLoginRedirect()`, `getPostLogoutRedirect()`, `getSetPasswordPath()`, `getSetPasswordRequestPath()`, `getSetPasswordSuccessPath()`, `getPageTrigger()`, and `getPageTriggerParam()`. The same methods on `CraftCms\Cms\Config\SecurityConfig` and `RoutingConfig` should be used instead. ([#20930](https://github.com/craftcms/cms/pull/20930))
- Deprecated `CraftCms\Cms\Config\GeneralConfig::getTempAssetUploadDisk()`, `getUploadSessionDisk()`, and `getTrashedAssetDisk()`. `CraftCms\Cms\Config\AssetsConfig::getTempUploadDisk()`, `getUploadSessionDisk()`, and `getTrashDisk()` should be used instead. ([#20930](https://github.com/craftcms/cms/pull/20930))
- Deprecated `CraftCms\Cms\Config\GeneralConfig::getBackupOnUpdate()` and the `IMAGE_DRIVER_*` constants. `CraftCms\Cms\Config\BackupsConfig::shouldBackUpOnUpdate()` and `CraftCms\Cms\Config\ImagesConfig::DRIVER_*` should be used instead. ([#20930](https://github.com/craftcms/cms/pull/20930))
- Config settings that hold config objects, such as `mcp` and `anchors`, now merge new values into their current settings instead of replacing them, whether they’re set with a config object, an array, or a JSON environment variable such as `CRAFT_MCP`. A config object only applies the settings it changes from their defaults. ([#20930](https://github.com/craftcms/cms/pull/20930))
- Removed the `maxCachedCloudImageSize` config setting and asset indexing’s “Cache remote images” option, including the `--cacheRemoteImages` CLI option. Remote image sources are no longer resized or retained between requests; transforms and image editing download originals as needed and delete the local copies afterward. Sites that opted into source caching may see more downloads, bandwidth use, and image-processing work. ([#20983](https://github.com/craftcms/cms/pull/20983))
- Image transform URLs generated by the `craft` asset transformer no longer change when their asset is saved without its file or focal point changing. ([#20957](https://github.com/craftcms/cms/pull/20957))
- Image transform URLs that Craft serves itself no longer have a `v` query param. ([#20957](https://github.com/craftcms/cms/pull/20957))
- Improved the performance of field layout designers. ([#21062](https://github.com/craftcms/cms/pull/21062))
- Form fields’ inner shadows are now shallower. ([#21086](https://github.com/craftcms/cms/pull/21086))
- Added the `storage-key` attribute to `craft-dialog` and `craft-resize-grips`, and the `storageKey` prop to `ModalForm`. ([#21067](https://github.com/craftcms/cms/pull/21067))
- Element saves, deletions, restorations, nested element reordering, and URI updates now invalidate each cache tag once per operation, and propagations once per element. Element cache tags invalidated inside a database transaction are now invalidated when it commits. ([#21058](https://github.com/craftcms/cms/pull/21058))
- Added `CraftCms\Cms\Element\ElementCaches::deferInvalidations()` and `hasPendingInvalidations()`. ([#21058](https://github.com/craftcms/cms/pull/21058))
- Added `CraftCms\Cms\Cp\Alerts::areCached()`. ([#21108](https://github.com/craftcms/cms/pull/21108))
- Control panel alerts can now have `title`, `actions`, and `refreshable` keys, which are shown in the alert’s heading and buttons. Plugins can pass them from `CpAlertsResolving` to show their links as buttons. ([#21108](https://github.com/craftcms/cms/pull/21108))
- `CraftCms\Cms\License\License::issues()` can now return a fourth item per issue, with link buttons for its alert. ([#21108](https://github.com/craftcms/cms/pull/21108))
- Fixed errors that occurred on MariaDB, including when upgrading from Craft 5 with the Yii adapter installed. ([#21214](https://github.com/craftcms/cms/issues/21214), [#21219](https://github.com/craftcms/cms/pull/21219))
- Fixed a bug where each `queue/run` request kept running the queue after its response, until the site stopped responding. ([#21208](https://github.com/craftcms/cms/issues/21208), [#21212](https://github.com/craftcms/cms/pull/21212))
- Fixed a bug where relation field chips didn’t show related elements’ unsaved changes or an “Edited” label. ([#21209](https://github.com/craftcms/cms/issues/21209), [#21220](https://github.com/craftcms/cms/pull/21220))
- Fixed a bug where `{% cache %}` tags and cached GraphQL results built with element queries’ `exists()`, `ids()`, `pluck()`, or aggregate methods weren’t refreshed when elements were saved.
- Fixed a bug where control panel alerts weren’t shown on Inertia pages. ([#21083](https://github.com/craftcms/cms/issues/21083), [#21108](https://github.com/craftcms/cms/pull/21108))
- Fixed a bug where licensing and critical update alerts could be missing from the control panel once the cached update info expired. ([#21108](https://github.com/craftcms/cms/pull/21108))
- Craft’s Twig tags and control panel templates no longer use features that Twig 3 deprecated, apart from the `spaceless` filter. ([#21117](https://github.com/craftcms/cms/pull/21117))
- `CraftCms\Cms\Element\Queries\AssetQuery` now has a template type for the asset class it returns, like `EntryQuery`, so static analysis can type queries for asset subclasses. ([#21138](https://github.com/craftcms/cms/pull/21138))
- Added `CraftCms\Cms\Field\Assets::getUploadVolume()`. ([#21151](https://github.com/craftcms/cms/pull/21151))
- Fixed a bug where images uploaded to a volume were reported as copies of images in other volumes. ([#21151](https://github.com/craftcms/cms/pull/21151))
- Fixed an error that occurred when moving entries to another section. ([#21141](https://github.com/craftcms/cms/pull/21141))
- Fixed a bug where macros imported within `{% namespace %}` tags weren’t available after the closing tag. ([#21117](https://github.com/craftcms/cms/pull/21117))
- Fixed a bug where Number fields’ inputs didn’t format their values for the user’s formatting locale. ([#21080](https://github.com/craftcms/cms/issues/21080), [#21107](https://github.com/craftcms/cms/pull/21107))
- Fixed a bug where Json, Country, Range, Money, and Content Block fields’ `phpType()` methods didn’t describe their normalized values, so the custom field IDE helper declared the wrong types for them. ([#21131](https://github.com/craftcms/cms/pull/21131))
- Fixed a bug where relational and Matrix fields’ `phpType()` methods, and the custom field IDE helper’s Matrix types, specified only one of `CraftCms\Cms\Element\ElementCollection`’s two template types, and the `phpType()` methods didn’t specify their element queries’ template types, so PHPStan couldn’t tell which elements they contained. ([#21131](https://github.com/craftcms/cms/pull/21131))
- Fixed an error that occurred when a Range field was normalized from a non-numeric value. ([#21131](https://github.com/craftcms/cms/pull/21131))
- Fixed bugs where Markdown fields’ character counters covered the text and weren’t fully announced by screen readers. ([#21069](https://github.com/craftcms/cms/issues/21069))
- Fixed a bug where shared caches could store responses to token and site token requests. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Fixed a bug where shared caches could store responses that saved or refreshed a lazy session. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Fixed a bug where shared caches could store responses containing the session’s CSRF token, unless `csrfInput()` output it. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Fixed a bug where `{% header %}` could make control panel, action, and preview responses cacheable. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Fixed a bug where error pages got the cache headers that the failed page queued. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Fixed a bug where `ResponseHeaders::noCache()` overrode cache headers set after it, such as by a later `{% expires %}` tag. ([#20953](https://github.com/craftcms/cms/pull/20953))
- Fixed a bug where concurrent transforms of the same remote image could fail because one deleted the downloaded source while another was still using it. ([#20983](https://github.com/craftcms/cms/pull/20983))
- Fixed a bug where renaming an asset folder left its assets’ image transforms behind, and transform URLs on non-local disks pointed to files that didn’t exist. ([#21049](https://github.com/craftcms/cms/pull/21049))
- Fixed a bug where renaming an asset folder didn’t clear element caches, such as `{% cache %}` tags, that held its assets’ old URLs. ([#21049](https://github.com/craftcms/cms/pull/21049))
- Fixed a bug where Plain Text fields’ “Enlarged” UI mode had no effect. ([#21034](https://github.com/craftcms/cms/pull/21034))
- Fixed a bug where `CraftCms\Cms\Image\Events\DeletingTransformedImage::$path` and the legacy `craft\imagetransforms\ImageTransformer::EVENT_DELETE_TRANSFORMED_IMAGE` event’s path used backslashes on Windows. ([#21048](https://github.com/craftcms/cms/pull/21048))
- Fixed a bug where `CraftCms\Cms\Asset\Events\FolderCreating`, `FolderCreated`, `FolderRenaming`, `FolderRenamed`, and `FoldersDeleted` were never dispatched. ([#21050](https://github.com/craftcms/cms/pull/21050))
- Fixed a bug where `CraftCms\Cms\Asset\Events\TransformGenerating` and `AfterGenerateTransform`, and the legacy `craft\elements\Asset::EVENT_BEFORE_GENERATE_TRANSFORM` and `EVENT_AFTER_GENERATE_TRANSFORM` events, only fired for legacy image transformers. ([#21050](https://github.com/craftcms/cms/pull/21050))
- Fixed a bug where PHP could crash when getting the URL or dimensions of a legacy `craft\elements\Asset` after calling `setTransform()`. ([#21089](https://github.com/craftcms/cms/pull/21089))
- Fixed a bug where Number and Money fields’ Size setting didn’t change their inputs’ width. ([#21054](https://github.com/craftcms/cms/issues/21054), [#21068](https://github.com/craftcms/cms/pull/21068))
- Fixed a bug where Number fields didn’t show their prefix or suffix text. ([#21060](https://github.com/craftcms/cms/issues/21060), [#21063](https://github.com/craftcms/cms/pull/21063))
- Fixed a bug where Plain Text fields with a character limit didn’t show how many characters were left. ([#21066](https://github.com/craftcms/cms/issues/21066), [#21076](https://github.com/craftcms/cms/pull/21076))
- Fixed a bug where field layout elements’ width controls had uneven outlines at 125% and 150% display scaling. ([#21071](https://github.com/craftcms/cms/issues/21071), [#21078](https://github.com/craftcms/cms/pull/21078))
- Fixed a bug where the `configuration_*` MCP tools couldn’t assign a workflow to a section. ([#21042](https://github.com/craftcms/cms/issues/21042), [#21051](https://github.com/craftcms/cms/pull/21051))
- Fixed a bug where `craft:users:create` could create users with a username or email that was already taken. ([#21040](https://github.com/craftcms/cms/issues/21040), [#21052](https://github.com/craftcms/cms/pull/21052))
- Craft no longer changes its behavior based on the `CRAFT_EPHEMERAL` environment variable. Temporary files now follow Laravel’s storage path, and automatic project config YAML writes and legacy asset publishing no longer depend on it. `app()->isEphemeral()` and `craft\helpers\App::isEphemeral()` are deprecated, and only available with the Yii adapter. ([#20547](https://github.com/craftcms/cms/pull/20547))
- The Project Config utility’s “Discard changes” action and the config sync’s “Use the loaded project config” option now show an error when the project config YAML files can’t be written, rather than failing with a server error. ([#20547](https://github.com/craftcms/cms/pull/20547))
Error summaries shown when a save fails now show field names in bold, and each error links to its field, including custom fields and fields within settings screens’ scoped or sidebar layouts. Errors within Table fields’ cells, and within Matrix and Addresses fields shown as cards or an index, are no longer listed separately from their field’s own error, and the links are now at least 24px tall. ([#20935](https://github.com/craftcms/cms/pull/20935))
- The Yii2 Loose Ends utility now lists sites whose base URL uses the `@web` alias, which is only defined when the Yii adapter is installed. ([#20989](https://github.com/craftcms/cms/issues/20989))
- Eloquent element types and their relation fields are now available in GraphQL. ([#21014](https://github.com/craftcms/cms/pull/21014))
- Added `CraftCms\Cms\Ui\Controls\Text::showCharsLeft()` and `CraftCms\Cms\Ui\Controls\Textarea::showCharsLeft()`. ([#21066](https://github.com/craftcms/cms/issues/21066), [#21076](https://github.com/craftcms/cms/pull/21076))
- Added the `show-chars-left` attribute to `craft-input` and `craft-textarea`. ([#21066](https://github.com/craftcms/cms/issues/21066), [#21076](https://github.com/craftcms/cms/pull/21076))
- Added `CraftCms\Cms\Element\Eloquent\EloquentElement::gqlScope()` and `gqlTypeName()`. ([#21014](https://github.com/craftcms/cms/pull/21014))
- Added `CraftCms\Cms\ProjectConfig\Exceptions\ProjectConfigWriteException`, which `CraftCms\Cms\ProjectConfig\ConfigStorage::writeYaml()` throws when the YAML files can’t be written. ([#20547](https://github.com/craftcms/cms/pull/20547))
- Added `CraftCms\Cms\Asset\Events\AssetFileChanged`, `CraftCms\Cms\Image\Events\DeletingTransformedImage::$disk`, `$url`, and `urls()`, and `CraftCms\Cms\Image\ImageTransformer::getTransformFolderUrl()`. ([#21048](https://github.com/craftcms/cms/pull/21048))
- Added `CraftCms\Cms\Asset\Events\FolderRenamed::$oldPath`, `$oldSubfolderPaths`, and `prefixes()`, and `CraftCms\Cms\Element\Events\ElementSlugAndUriUpdated::$oldUri` and `urls()`. ([#21048](https://github.com/craftcms/cms/pull/21048))
- Added `CraftCms\Cms\Validation\Concerns\LabelsAttributes`, which gives validation rules the label of the attribute they’re validating, for the `{attribute}` placeholder in their messages, and `CraftCms\Cms\Support\Str::stripEmphasis()`. ([#20935](https://github.com/craftcms/cms/pull/20935))
- URLs generated with `route()` and `action()` for routes in the `craft` middleware group now use the current site’s base URL, and a `site` parameter generates them for another site. ([#20988](https://github.com/craftcms/cms/issues/20988), [#21015](https://github.com/craftcms/cms/pull/21015))
- Added the `rootOnly()` route macro, for routes in the `craft` middleware group that should only match at the app’s root URL and keep it in their URLs. ([#20988](https://github.com/craftcms/cms/issues/20988), [#21015](https://github.com/craftcms/cms/pull/21015))
- Added `CraftCms\Cms\Route\Routes::getAllProjectConfigRoutes()`. ([#21015](https://github.com/craftcms/cms/pull/21015))
- Added `CraftCms\Cms\Cp\Components\Input::prefix()` and `CraftCms\Cms\Ui\Controls\Text::prefix()`. ([#21063](https://github.com/craftcms/cms/pull/21063))
- Asset selector modals’ index adapters now have `refresh()` and `selectElements()` methods. ([#21036](https://github.com/craftcms/cms/issues/21036))
- Fixed a bug where queue workers kept every remote image they downloaded to generate transforms until the worker stopped, which could fill up local storage. Each one is now deleted when its job finishes. ([#20803](https://github.com/craftcms/cms/issues/20803))
- Fixed a bug where elements selected in Link fields weren’t shown as chips, and couldn’t be edited, copied, replaced, or removed from an action menu. ([#21025](https://github.com/craftcms/cms/pull/21025))
- Fixed a bug where files passed to `craft\helpers\FileHelper::deleteFileAfterRequest()` from a queued job weren’t deleted until the queue worker stopped. They’re now deleted when the job finishes.
- Fixed a bug where the request that generated an image transform gave it a different URL than later requests did. ([#20957](https://github.com/craftcms/cms/pull/20957))
- Fixed a bug where <kbd>Command</kbd>/<kbd>Ctrl</kbd> + <kbd>S</kbd> didn’t save element editor slideouts opened from full-page element editors. ([#21021](https://github.com/craftcms/cms/pull/21021))
- Entry selection modals now show “New entry” buttons when the selection condition only has “Viewable”, “Savable”, “Section”, “Section Type”, and “Entry Type” rules, offering only the entry types those rules allow, in sections the user has permission to save entries in. A new entry that doesn’t meet the condition once it’s saved isn’t selected. ([#20598](https://github.com/craftcms/cms/issues/20598))
- Fixed an error that occurred on element indexes with inline editing enabled when a cell’s text matched a PHP function name. ([#20962](https://github.com/craftcms/cms/pull/20962))
- Fixed a bug where the “Use shapes to represent statuses” preference had no effect. ([#20963](https://github.com/craftcms/cms/issues/20963))
- Fixed a bug where aborting an update after a failed database backup left the system in maintenance mode. ([#20547](https://github.com/craftcms/cms/pull/20547))
- Fixed an error that occurred when resolving users for a GraphQL schema without any user groups. ([#21004](https://github.com/craftcms/cms/pull/21004))
- Fixed an error that occurred when project config changes were saved, and on control panel pages for admins, if the project config folder couldn’t be written. The changes are still saved, and admins now see the “folder isn’t writable” alert. ([#20547](https://github.com/craftcms/cms/pull/20547))
- Fixed an error that occurred when saving an entry with an empty required Color or Link field. ([#20935](https://github.com/craftcms/cms/pull/20935))
- Fixed a bug where the `auth` middleware redirected front-end guests to the primary site’s login path rather than the current site’s. ([#21007](https://github.com/craftcms/cms/pull/21007))
- Fixed a bug where updating a field layout with the MCP tools could orphan custom fields’ content. ([#21006](https://github.com/craftcms/cms/pull/21006))
- Fixed a bug where existing entries weren’t updated when a section’s sites or propagation method were changed through project config while using the `sync` queue connection. ([#21005](https://github.com/craftcms/cms/pull/21005))
- Fixed a bug where element indexes didn’t remember the chosen number of elements per page. ([#20979](https://github.com/craftcms/cms/issues/20979))
- Fixed a bug where routes defined in Settings → Routes, plugins’ `routes/web.php` files, and other routes in the `craft` middleware group returned a 404 error on sites whose base URL has a path. ([#20988](https://github.com/craftcms/cms/issues/20988), [#21015](https://github.com/craftcms/cms/pull/21015))
- Fixed a bug where editing an element activity comment replaced its whole timeline item. Comments are now edited in place, with pill-shaped Cancel and Save buttons, and comment fields use the standard focus ring. ([#20955](https://github.com/craftcms/cms/issues/20955))
- Fixed a bug where sites weren’t detected when Craft is installed in a folder and their base URLs are inside it, such as `https://example.com/craft/fr/`. ([#20988](https://github.com/craftcms/cms/issues/20988), [#21015](https://github.com/craftcms/cms/pull/21015))
- Fixed a bug where site-specific routes in Settings → Routes only worked on the primary site. ([#21015](https://github.com/craftcms/cms/pull/21015))
- Fixed a bug where sites weren’t detected when their base URLs contained percent-encoded characters. ([#21015](https://github.com/craftcms/cms/pull/21015))
- Fixed a bug where some validation errors, such as Time fields’ minimum and maximum time errors, and Color, “Entry URI Format”, and 4-byte character errors, showed “{attribute}” rather than the field’s name. ([#20935](https://github.com/craftcms/cms/pull/20935))
- Fixed a bug where validation errors showed asterisks around field names, such as “The \*Title\* field is required.” ([#20935](https://github.com/craftcms/cms/pull/20935))
- Fixed a bug where plugins’ front-end routes returned a 404 error under Laravel Octane with the Yii adapter installed. ([#21019](https://github.com/craftcms/cms/pull/21019))
- Fixed a bug where `CRAFT_SITE` and `CRAFT_SITE_UPPER` kept the previous site request’s values under Laravel Octane. ([#20998](https://github.com/craftcms/cms/issues/20998), [#21022](https://github.com/craftcms/cms/pull/21022))
- Fixed a bug where the GraphQL API’s OAuth discovery metadata had the wrong URLs in headless mode and on control panel requests. ([#21029](https://github.com/craftcms/cms/pull/21029))
- Fixed a bug where relation field cards didn’t show their elements’ statuses. ([#21028](https://github.com/craftcms/cms/issues/21028), [#21046](https://github.com/craftcms/cms/pull/21046))
- Deprecated the `$site` argument of `CraftCms\Cms\Site\Sites::getRequestPath()`. ([#20988](https://github.com/craftcms/cms/issues/20988), [#21015](https://github.com/craftcms/cms/pull/21015))
- Removed `CraftCms\Cms\Route\Routes::siteBasePaths()`. ([#21015](https://github.com/craftcms/cms/pull/21015))
- Added `CraftCms\Cms\Element\Drafts::saveDraftForApplying()`. ([#21053](https://github.com/craftcms/cms/pull/21053))
- Fixed a bug where entries created by applying an unpublished draft via MCP didn’t get a post date. ([#21041](https://github.com/craftcms/cms/issues/21041), [#21053](https://github.com/craftcms/cms/pull/21053))
- Fixed a bug where the `drafts_apply` MCP tool returned “Draft not found.” when the user wasn’t permitted to apply the draft. ([#21043](https://github.com/craftcms/cms/issues/21043), [#21053](https://github.com/craftcms/cms/pull/21053))
- Fixed a bug where the `drafts_apply` MCP tool didn’t validate drafts before applying them. ([#21053](https://github.com/craftcms/cms/pull/21053))
- Fixed a bug where comboboxes limited to their options couldn’t be cleared by deleting their text. ([#21057](https://github.com/craftcms/cms/pull/21057))
- Fixed a bug where Link fields’ Entry settings listed two “All” sources. ([#21059](https://github.com/craftcms/cms/pull/21059))
- Fixed a bug where checking “All” in Link fields’ element sources and Markdown fields’ “Available Volumes” settings didn’t check the other options. ([#21059](https://github.com/craftcms/cms/pull/21059))
- Fixed a bug where option and Color field values didn’t show their colors in element indexes and cards. ([#21055](https://github.com/craftcms/cms/issues/21055), [#21070](https://github.com/craftcms/cms/pull/21070))
- Fixed a bug where generated fields couldn’t be shown as element index columns. ([#21079](https://github.com/craftcms/cms/issues/21079), [#21087](https://github.com/craftcms/cms/pull/21087))
- Fixed a bug where eager-loading maps that covered more than one element type, or were returned as a list of maps, only loaded the elements from one of them.
- Fixed a bug where Range fields were drawn as a text input with no slider track, and didn’t show their number input or suffix. ([#21056](https://github.com/craftcms/cms/issues/21056), [#21072](https://github.com/craftcms/cms/pull/21072))
- Fixed a bug where Markdown field layout UI elements weren’t displayed in a pane when “Display content in a pane” was enabled, and their lists had no bullets or numbers. ([#21061](https://github.com/craftcms/cms/issues/21061), [#21074](https://github.com/craftcms/cms/pull/21074))
- Fixed a bug where paragraphs and lists in callouts and Markdown UI elements had no space between them. ([#21074](https://github.com/craftcms/cms/pull/21074))
- Fixed a bug where element index columns for fields within Content Block fields were empty, and inline edits to them weren’t saved. ([#21090](https://github.com/craftcms/cms/issues/21090), [#21115](https://github.com/craftcms/cms/pull/21115))
- Fixed a bug where Table fields’ Number columns could save `0`, or drop the minus sign, for numbers written with the formatting locale’s own digits or minus sign, such as Arabic digits or Swedish negative numbers. ([#21110](https://github.com/craftcms/cms/pull/21110))
- Fixed a bug where typing a character that a number input doesn’t allow could move the cursor to the wrong place. ([#21110](https://github.com/craftcms/cms/pull/21110))
- Fixed a bug where element queries’ `limit()`, `offset()`, `orderBy()`, `latest()`, `oldest()`, and other chainable methods were documented as returning the class that declares them, so PHPStan treated `EntryQuery` and other element queries as a plain `ElementQuery` after calling them. ([#21134](https://github.com/craftcms/cms/pull/21134))
- Fixed a bug where the `@formatDateTime` GraphQL directive ignored its `timezone` argument for PHP date formats, including the default format. ([#21133](https://github.com/craftcms/cms/pull/21133))
- Fixed a bug where the custom field IDE helper was only regenerated after the first content model change in a request or command, so it missed the rest, such as other entry types added by the same project config apply. ([#21137](https://github.com/craftcms/cms/pull/21137))
- Fixed a bug where control panel links lost their `#fragment` when the URL had more than one query parameter. ([#21093](https://github.com/craftcms/cms/issues/21093), [#21140](https://github.com/craftcms/cms/pull/21140))
- Fixed a bug where element actions and exports on the Assets index ignored the subfolder being viewed and “Search in subfolders”. ([#21146](https://github.com/craftcms/cms/issues/21146), [#21148](https://github.com/craftcms/cms/pull/21148))
- Fixed a bug where `or` conditions passed to element queries’ legacy `andWhere()` method could match elements that the query’s other params excluded. ([#21147](https://github.com/craftcms/cms/issues/21147), [#21149](https://github.com/craftcms/cms/pull/21149))
- Fixed errors that occurred when calling element queries’ legacy `filterWhere()`, `andFilterWhere()`, and `orFilterWhere()` methods. ([#21147](https://github.com/craftcms/cms/issues/21147), [#21149](https://github.com/craftcms/cms/pull/21149))
- Fixed a bug where batched queue jobs could keep spawning empty batches when their query returned fewer items than it counted. ([#21173](https://github.com/craftcms/cms/pull/21173))
- Fixed a bug where required Dropdown fields without a default option showed their first option when empty, but saved no value. ([#21152](https://github.com/craftcms/cms/issues/21152), [#21154](https://github.com/craftcms/cms/pull/21154))
- Fixed a bug where switching tabs in a slideout could switch the visible panel of another slideout behind it. ([#21153](https://github.com/craftcms/cms/issues/21153), [#21179](https://github.com/craftcms/cms/pull/21179))
- Fixed a bug where labels in field layout designers’ Appearance settings and Generated Fields tables could point to the inputs of another field layout designer in a stacked slideout. ([#21153](https://github.com/craftcms/cms/issues/21153), [#21186](https://github.com/craftcms/cms/pull/21186))
- Fixed a bug where PHPStan reported `generics.interfaceConflict` errors for element classes with an `@extends` tag, such as Eloquent elements, because `ElementInterface` and `Component` disagreed on the type of their array-access keys. ([#21135](https://github.com/craftcms/cms/pull/21135))
- Fixed a bug where closing a Matrix field’s settings slideout always warned about unsaved changes. ([#21158](https://github.com/craftcms/cms/issues/21158), [#21182](https://github.com/craftcms/cms/pull/21182))
- Fixed an error that occurred on element indexes with a generated field column, if a generated value was numeric. ([#21195](https://github.com/craftcms/cms/issues/21195), [#21200](https://github.com/craftcms/cms/pull/21200))
- Fixed an error that occurred when loading entry type settings, if an Assets field limited to images was a card attribute. ([#21198](https://github.com/craftcms/cms/issues/21198), [#21202](https://github.com/craftcms/cms/pull/21202))
- Fixed a bug where modals showed an empty scrollbar track with classic scrollbars. ([#21196](https://github.com/craftcms/cms/issues/21196), [#21201](https://github.com/craftcms/cms/pull/21201))
- Fixed a bug where choosing a new page size on element indexes could switch back to the previous one. ([#21183](https://github.com/craftcms/cms/issues/21183), [#21193](https://github.com/craftcms/cms/pull/21193))
- Fixed an error that occurred when querying categories with the `staticStatuses` config setting enabled. ([#21136](https://github.com/craftcms/cms/pull/21136))
- Fixed a bug where retrying an upload after its file couldn’t be fully read could save a truncated asset. ([#21206](https://github.com/craftcms/cms/issues/21206), [#21207](https://github.com/craftcms/cms/pull/21207))
- Fixed a bug where POST requests with a `token` body param could return a 400 error. ([#21165](https://github.com/craftcms/cms/pull/21165))
- Fixed a [low-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) vulnerability where sandboxed templates could replace the content of `Twig\Markup` and `Illuminate\Support\HtmlString` objects. ([#21081](https://github.com/craftcms/cms/pull/21081), [#21082](https://github.com/craftcms/cms/pull/21082))
- Fixed a [low-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) authorization bypass vulnerability.

## 6.0.0-beta.2 - 2026-11-20

- Added Croatian translations, and completed the Indonesian, Kyrgyz, and Welsh translations.
- Improved the performance of control panel requests. ([#20704](https://github.com/craftcms/cms/pull/20704))
- Improved the performance of element editors. ([#20403](https://github.com/craftcms/cms/pull/20403))
- Improved the performance of saved element conditions on sites with many custom fields.
- Requests now read only the parts of the project config they need from the cache. ([#20809](https://github.com/craftcms/cms/pull/20809))
- HTML Purifier definitions are now cached. ([#20847](https://github.com/craftcms/cms/issues/20847))
- Improved the performance of address queries filtered by owner on PostgreSQL. ([#20834](https://github.com/craftcms/cms/issues/20834))
- Improved the performance of element queries that use `unique()` on PostgreSQL. ([#20675](https://github.com/craftcms/cms/pull/20675))
- Added the “About Craft CMS” dashboard widget, command palette action, and global header menu, which replace the Updates widget. ([#20802](https://github.com/craftcms/cms/pull/20802))
- Ask AI is now available in element editor slideouts, Live Preview, and release previews. ([#20718](https://github.com/craftcms/cms/pull/20718))
- Pressing <kbd>Command</kbd>/<kbd>Ctrl</kbd> + <kbd>I</kbd> again right after opening Ask AI now closes it. ([#20718](https://github.com/craftcms/cms/pull/20718))
- Editable tables with a heading column now name each row’s controls after the row’s heading for screen readers. ([#20631](https://github.com/craftcms/cms/pull/20631))
- Admin tables’ delete buttons and deletion confirmations now name the row being deleted. ([#20633](https://github.com/craftcms/cms/pull/20633))
- Dashboard widgets’ column counts and field layout elements’ widths are now set from a slider in a popover. ([#20681](https://github.com/craftcms/cms/pull/20681))
- Improved the contrast of slide pickers. ([#20681](https://github.com/craftcms/cms/pull/20681))
- Slideouts are now named after their titles for screen readers. ([#20642](https://github.com/craftcms/cms/pull/20642))
- Dialogs and slideouts now move focus to their heading when opened. ([#20642](https://github.com/craftcms/cms/pull/20642))
- Addresses’ inputs are now labeled by their visible labels. ([#20642](https://github.com/craftcms/cms/pull/20642))
- Password inputs’ Show/Hide buttons, the “Add a comment” help button, and breadcrumbs’ menu buttons now meet the minimum target size. ([#20642](https://github.com/craftcms/cms/pull/20642))
- The control panel’s grays and accent blue now match Craft 5’s. ([#20612](https://github.com/craftcms/cms/pull/20612))
- Uncolored and white element cards and Matrix blocks now have a filled header bar. ([#20646](https://github.com/craftcms/cms/pull/20646))
- Element index table rows now have a hover state. ([#20645](https://github.com/craftcms/cms/pull/20645))
- Restyled the notification center. ([#20897](https://github.com/craftcms/cms/pull/20897))
- Notification dots no longer have a ring around them. ([#20897](https://github.com/craftcms/cms/pull/20897))
- Global nav items without a submenu now show their badge count as a number. ([#20911](https://github.com/craftcms/cms/pull/20911))
- The global header now blends into the page. ([#20612](https://github.com/craftcms/cms/pull/20612))
- Header bars and footers throughout the control panel are now the same height as the global header. ([#20699](https://github.com/craftcms/cms/pull/20699))
- The command palette no longer changes the selected result as more results come in.
- The Customize Sources modal now indicates which sources are disabled.
- Element action menus now list “Validate {type}” after “Copy {type}”.
- The “Addresses” settings nav item is now listed under “Content”.
- Dashboard widgets now show a drop indicator when being reordered in Widget Settings.
- Reordered dashboard widgets now move as soon as they’re dropped.
- Copy value toasts are more compact.
- Control panel error pages are now standalone pages, and are used for front-end errors when the site has no error template. ([#19931](https://github.com/craftcms/cms/pull/19931))
- The plugin installer, licensing issues screen, and email verification conflict page are now rendered with Inertia. ([#19931](https://github.com/craftcms/cms/pull/19931))
- The main content’s padding now scales with its width. ([#20599](https://github.com/craftcms/cms/pull/20599), [#20699](https://github.com/craftcms/cms/pull/20699))
- Adjusted the spacing of element editor fields, field layout headings, Matrix blocks, and Markdown fields. ([#20634](https://github.com/craftcms/cms/pull/20634))
- Fields are now 16px apart outside of full-page forms.
- Icons in the global sidebar, global header, breadcrumbs, details rail, and content tabs are now consistently sized and colored. ([#20612](https://github.com/craftcms/cms/pull/20612))
- Icons throughout the control panel are now a fixed size.
- Chips’ action buttons now have more space around them.
- Entry type icons that stand in for thumbnails are now drawn smaller, within a gray box.
- Global nav items and menu buttons now stay highlighted while their menus are open. ([#20612](https://github.com/craftcms/cms/pull/20612))
- The details pane now has an inset shadow, and Ask AI’s input is transparent. ([#20612](https://github.com/craftcms/cms/pull/20612))
- Fields’ action menus now sit right after their labels. ([#20612](https://github.com/craftcms/cms/pull/20612))
- Breadcrumb separators are now lighter. ([#20612](https://github.com/craftcms/cms/pull/20612))
- Global nav labels and parent breadcrumbs are now lighter until hovered. ([#20663](https://github.com/craftcms/cms/pull/20663))
- The global header’s Dev Mode and Maintenance Mode badges are now icons. ([#20848](https://github.com/craftcms/cms/pull/20848))
- Breadcrumbs now line up with secondary navs’ icons. ([#20848](https://github.com/craftcms/cms/pull/20848))
- The Upgrade Craft CMS page now shows edition badges.
- Plain buttons are now tinted rather than filled with gray when hovered, pressed, or open. ([#20848](https://github.com/craftcms/cms/pull/20848))
- Info icons now show a help cursor. ([#20848](https://github.com/craftcms/cms/pull/20848))
- The warning color’s loud fill is now more saturated. ([#20848](https://github.com/craftcms/cms/pull/20848))
- Popovers, menus, and dropdowns now have larger shadows. ([#20663](https://github.com/craftcms/cms/pull/20663))
- Global nav flyout menus now have more padding. ([#20663](https://github.com/craftcms/cms/pull/20663))
- Scrollbars in the global sidebar, details pane, and global nav flyout menus are now hidden until hovered or focused. ([#20663](https://github.com/craftcms/cms/pull/20663))
- Pages no longer show breadcrumbs when the only one would be the current page. ([#20612](https://github.com/craftcms/cms/pull/20612))
- Fields’ translation indicators now show their descriptions when pressed rather than hovered. ([#20612](https://github.com/craftcms/cms/pull/20612))
- Added heading and checklist keyboard shortcuts to Markdown fields, and fixed several Markdown editing bugs. ([#20686](https://github.com/craftcms/cms/pull/20686))
- The workflow stage type picker now shows each type’s icon. ([#20660](https://github.com/craftcms/cms/pull/20660))
- Pages shown to logged-out users now use the theme preference of the last user who signed in on the browser.
- Condition builders now stack each rule’s controls when they’re narrow.
- Multi-select comboboxes now keep their text box on the same line as the selected values when there’s room.
- Redesigned dashboard widgets’ headers, and widget settings now have a footer with Save and Cancel buttons.
- Singles now have their own entry sources, in place of the shared “Singles” source, which is replaced with a custom source when upgrading. ([#17760](https://github.com/craftcms/cms/discussions/17760), [#20684](https://github.com/craftcms/cms/pull/20684), [#20701](https://github.com/craftcms/cms/pull/20701))
- Singles’ entry sources now open the single’s entry. ([#20701](https://github.com/craftcms/cms/pull/20701))
- Pages with only one source now link straight to it from the control panel navigation. ([#20701](https://github.com/craftcms/cms/pull/20701))
- Breadcrumbs no longer name a page’s only source after the page, such as “Team › Team”. ([#20701](https://github.com/craftcms/cms/pull/20701))
- Recent Entries widgets now have an “Entry Criteria” setting, in place of their “Site” and “Section” settings.
- Recent Entries widgets now have a “Widget Title” setting.
- Recent Entries widgets now show entries’ thumbnails, sections, and authors.
- My Drafts widgets now show drafts’ thumbnails and sections, and leave out drafts the user can no longer view.
- Double-clicking an entry’s thumbnail in a Recent Entries or My Drafts widget now opens it in a slideout.
- Feed widgets now show each item’s summary and image.
- New Users widgets now show the total number of new users, with a sparkline.
- Craft Support widgets are now a list of support links. Support requests are now sent from craftcms.com/contact.
- Quick Post widgets now show a large button in their entry type’s icon and color.
- Dashboard widgets can now be given a color. ([#20662](https://github.com/craftcms/cms/pull/20662))
- Dashboard widgets’ settings are now loaded when opened.
- Element index tables now right-align numeric columns. ([#20782](https://github.com/craftcms/cms/pull/20782))
- Tabs now have a hover fill, and tabs, nav items, and plain, outline, and dashed buttons now share the same hover fill. ([#20836](https://github.com/craftcms/cms/pull/20836))
- Added support for Laravel Octane. ([#20641](https://github.com/craftcms/cms/pull/20641))
- Removed the bundled Composer executable. Package management now requires Composer 2.2.0 or later in the server’s `PATH`.
- Entry type and volume settings pages now have “Settings”, “Content”, and “Appearance” tabs. ([#20214](https://github.com/craftcms/cms/discussions/20214), [#20658](https://github.com/craftcms/cms/pull/20658))
- Table fields now have “Entries”, “Assets”, and “Users” column types. ([#19343](https://github.com/craftcms/cms/discussions/19343), [#20728](https://github.com/craftcms/cms/pull/20728))
- Added the “Section Type” entry condition rule. ([#13530](https://github.com/craftcms/cms/issues/13530), [#20701](https://github.com/craftcms/cms/pull/20701))
- Entry sources that haven’t been placed in the Customize Sources modal yet are now put on the first page with an enabled source. ([#20701](https://github.com/craftcms/cms/pull/20701))
- Individual settings within object config settings, such as `mcp` and `anchors`, can now be set with `CRAFT_{SETTING}_{NESTED_SETTING}` environment variables. ([#20783](https://github.com/craftcms/cms/pull/20783))
- Added the `cpIconPath` and `cpLogoPath` config settings. ([#20647](https://github.com/craftcms/cms/issues/20647))
- Deprecated the `cpIconUrl` and `cpLogoUrl` config settings. ([#20647](https://github.com/craftcms/cms/issues/20647))
- Deprecated the `ipHeaders` config setting. ([#20863](https://github.com/craftcms/cms/pull/20863))
- Deprecated the `allowSimilarTags`, `buildId`, `defaultFileMode`, `rasterizeSvgThumbs`, and `sendContentLengthHeader` config settings. ([#20866](https://github.com/craftcms/cms/pull/20866))
- OAuth providers’ `activatesUsers` setting has been renamed to `controlsAccess`. ([#20899](https://github.com/craftcms/cms/pull/20899))
- The web installer now has a “Time Zone” field.
- The Yii2 Loose Ends utility now lists cache components configured in `config/craft/app.php`.
- `craft:setup:publish` and `vendor:publish --tag={plugin-handle}` now publish plugin assets when Craft isn’t installed or can’t connect to its database. ([#20912](https://github.com/craftcms/cms/pull/20912))
- The `craft:mcp:serve` MCP server now picks up project config changes made by other processes. ([#20641](https://github.com/craftcms/cms/pull/20641))
- MCP upload routes now always respond with JSON errors. ([#20578](https://github.com/craftcms/cms/pull/20578))
- Console messages now show commands as they should be run for the current environment. ([#20702](https://github.com/craftcms/cms/pull/20702))
- Terminal commands shown in the control panel and console output now run Craft commands through Artisan, such as `ddev artisan craft:up`. ([#20677](https://github.com/craftcms/cms/pull/20677), [#20700](https://github.com/craftcms/cms/pull/20700))
- The `entrify/global-set` command now puts the converted single’s entry source on a “Globals” page. ([#20701](https://github.com/craftcms/cms/pull/20701))
- Updated `laravel/ai` to 1.4. ([#20727](https://github.com/craftcms/cms/pull/20727))
- Nested entries’ and addresses’ action menus now have a “Field settings” item for admins. ([#20688](https://github.com/craftcms/cms/issues/20688), [#20696](https://github.com/craftcms/cms/pull/20696))
- `relatedTo` and `notRelatedTo` element query params can now match references from Link, Markdown, Table, and other reference-tracking fields. ([#20764](https://github.com/craftcms/cms/issues/20764))
- GraphQL API requests can now pass a GraphQL token via an `X-Craft-Gql-Token` header, alongside a user’s access token in the `Authorization` header. ([#20587](https://github.com/craftcms/cms/issues/20587))
- GraphQL result caches now vary by the logged-in user and their permissions. ([#20587](https://github.com/craftcms/cms/issues/20587))
- GraphQL transform arguments now accept `immediately` again. ([#20588](https://github.com/craftcms/cms/issues/20588), [#20594](https://github.com/craftcms/cms/pull/20594))
- Front-end form submissions without a CSRF token are now accepted from browsers that don’t send a `Sec-Fetch-Site` header, if their `Origin` header matches the site. ([#20429](https://github.com/craftcms/cms/pull/20429))
- `csrfInput()` now outputs nothing when origin-only request forgery checks are enabled. ([#20429](https://github.com/craftcms/cms/pull/20429))
- `csrfInput()` no longer accepts an `async` option or tag attributes. ([#20429](https://github.com/craftcms/cms/pull/20429))
- Removed the `asyncCsrfInputs` config setting. ([#20429](https://github.com/craftcms/cms/pull/20429))
- Added the `fonts()` Twig function. ([#20666](https://github.com/craftcms/cms/issues/20666), [#20667](https://github.com/craftcms/cms/pull/20667))
- The `craftCommand()` Twig function is now only available to control panel templates.
- Plugins can now build control panel pages from the components, composables, and helpers in the `@craftcms/cp` import-map module. ([#20608](https://github.com/craftcms/cms/pull/20608))
- The control panel’s import map now includes `@inertiajs/vue3`. ([#20608](https://github.com/craftcms/cms/pull/20608))
- Added dashboard widget components to the `@craftcms/cp` import-map module.
- Added `ReadOnlyElementIndex` to the `@craftcms/cp` import-map module. ([#20516](https://github.com/craftcms/cms/pull/20516))
- Added `CraftCms\Cms\Cp\Html\ElementHtml::presentation()`. ([#20608](https://github.com/craftcms/cms/pull/20608))
- Added `CraftCms\Cms\Ui\Nodes\Outlet` and `CraftCms\Cms\Ui\Controls\FieldLayoutDesigner::cardViewDesignerOutlet()`. ([#20658](https://github.com/craftcms/cms/pull/20658))
- Added `CraftCms\Cms\Element\Queries\Events\ElementQueryPreparing` and `ElementQueryPrepared`. ([#20705](https://github.com/craftcms/cms/issues/20705), [#20722](https://github.com/craftcms/cms/pull/20722))
- `craft\elements\db\ElementQuery::EVENT_BEFORE_PREPARE` and `EVENT_AFTER_PREPARE` handlers are called again when the Yii adapter is installed. ([#20705](https://github.com/craftcms/cms/issues/20705), [#20722](https://github.com/craftcms/cms/pull/20722))
- `CraftCms\Cms\Support\Str::random()` now returns mixed-case letters and digits by default. ([#20865](https://github.com/craftcms/cms/pull/20865))
- Added `CraftCms\Cms\Asset\Events\FolderActionsResolving`. ([#20689](https://github.com/craftcms/cms/issues/20689), [#20692](https://github.com/craftcms/cms/pull/20692))
- Added the `--c-nav-item-color` CSS custom property to `craft-nav-item`. ([#20663](https://github.com/craftcms/cms/pull/20663))
- `plain` `craft-button`s are now tinted rather than filled when hovered, pressed, or open. ([#20848](https://github.com/craftcms/cms/pull/20848))
- `craft-button`’s `link` variant now uses the link color in every state. ([#20897](https://github.com/craftcms/cms/pull/20897))
- `craft-badge-indicator` now defaults to the accent color. ([#20897](https://github.com/craftcms/cms/pull/20897))
- Added the `craft-media-item` component. ([#20897](https://github.com/craftcms/cms/pull/20897))
- Added the `craft-slide-picker-button` component. ([#20681](https://github.com/craftcms/cms/pull/20681))
- Added the `--c-field-group-gap` CSS custom property to `craft-field-group`.
- Added the `--c-textarea-spacing-block` CSS custom property to `craft-textarea`. ([#20403](https://github.com/craftcms/cms/pull/20403))
- `craft-action-item`s within a closed `craft-action-menu` are now rendered when the browser is idle or the menu opens. ([#20403](https://github.com/craftcms/cms/pull/20403))
- Added `whenIdle()` and `cancelIdle()` to `@craftcms/ui/utilities/idle`. ([#20403](https://github.com/craftcms/cms/pull/20403))
- Added `CraftCms\Cms\Http\Middleware\PreventRequestForgery`. ([#20429](https://github.com/craftcms/cms/pull/20429))
- `craft-icon` now defaults to the `--c-size-icon-sm` size.
- Added `CraftCms\Cms\Dashboard\Widgets\RecentEntries::getCondition()` and `setCondition()`, replacing `$siteId` and `$section`.
- Added `CraftCms\Cms\Dashboard\Widgets\RecentEntries::$customTitle`.
- Removed the `error`, `errors/400`, `errors/403`, `errors/404`, `errors/500`, `errors/503`, `_special/emailtaken`, `_special/licensing-issues`, `_special/login`, and `_special/updater` control panel templates. ([#19931](https://github.com/craftcms/cms/pull/19931))
- Standalone control panel pages that extend `_layouts/base`, such as `_layouts/message`, now give their `<body>` the `cp-legacy-screen` class, like legacy screens within the control panel, in place of `cp-legacy-reset` and `cp-legacy`. ([#19931](https://github.com/craftcms/cms/pull/19931))
- Added `EmbeddedElementIndex` to the `@craftcms/cp` import-map module, for embedding an element index in a plugin’s screens, such as a list of a customer’s orders. It takes `elementType`, `criteria`, and optional `storageKey` and `readOnly` props, and links each element to its edit page. Its elements can be exported, and selected for element actions and edited inline unless it’s read-only. The `element-selector-modals/body` action now accepts `readOnly`, which lists elements without selecting them, linking each to its edit page. ([#20516](https://github.com/craftcms/cms/pull/20516))
- Added `CraftCms\Cms\Element\EmbeddedElementIndex`, for embedding an element index that lists elements matching fixed criteria, such as a customer’s orders, in a control panel UI screen without an owner element. Its elements can be exported, and selected for element actions and edited inline unless `readOnly()` is called. Its `uiNode()` returns a `CraftCms\Cms\Ui\Nodes\ElementIndex` node, and the custom fields of the element type’s field layouts are available as columns, sort options, and filters, or those of the saved field layouts passed to its `fieldLayouts()` method.
- Element type indexes shown with `CraftCms\Cms\Http\Controllers\Elements\ElementTypeIndexController` can now open their “New” button’s route in a new tab, with an external link icon, by setting the `newElementExternal` route default to `true`, for elements that are created outside the control panel. ([#20735](https://github.com/craftcms/cms/pull/20735))
- `CraftCms\Cms\Dashboard\Data\WidgetData` and `WidgetTypeData` now have a `$hasSettings` property in place of `$settingsUi`. The dashboard loads a widget’s settings UI when its settings are opened, from the `dashboard/refresh-widget-settings` action, which now also accepts a saved widget’s `widgetId`.
- Removed `CraftCms\Cms\Http\Controllers\Dashboard\Widgets\CraftSupportController` and the `dashboard/send-support-request` action.
- The `updates/check` action’s response now includes `dateFetched`.
- Added `craft\helpers\HtmlPurifier::enableDefinitionCache()` and `craft\services\Path::getHtmlPurifierCachePath()`. ([#20861](https://github.com/craftcms/cms/pull/20861))
- Added the `DB::commitSchemaChanges()` connection macro. ([#20784](https://github.com/craftcms/cms/pull/20784))
- Added `CraftCms\Cms\Database\Claim`. ([#20792](https://github.com/craftcms/cms/pull/20792))
- Added `CraftCms\Cms\Asset\Models\AssetIndexData::processingClaim()` and `claim()`, `CraftCms\Cms\Image\ImageTransformer::inProgressClaim()`, and `CraftCms\Cms\Image\Data\ImageTransformIndex::markGenerating()`, `markGenerated()`, and `markFailed()`. ([#20792](https://github.com/craftcms/cms/pull/20792))
- Added `CraftCms\Cms\Queue\Enums\JobStatus::canTransitionTo()` and `CraftCms\Cms\Release\Enums\ReleaseStatus::canTransitionTo()`. ([#20792](https://github.com/craftcms/cms/pull/20792), [#20793](https://github.com/craftcms/cms/pull/20793))
- Added `CraftCms\Cms\Release\Models\Release::transitionTo()`. ([#20793](https://github.com/craftcms/cms/pull/20793))
- Added `CraftCms\Cms\User\Enums\UserAccountTransition`. ([#20794](https://github.com/craftcms/cms/pull/20794))
- Added `CraftCms\Cms\User\Elements\User::isLocked()` and `CraftCms\Cms\User\Validation\UserRules::unique()`. ([#20794](https://github.com/craftcms/cms/pull/20794))
- Added `CraftCms\Cms\Update\Maintenance::startUpdate()` and `finishUpdate()`. ([#20797](https://github.com/craftcms/cms/pull/20797))
- Added `CraftCms\Cms\Twig\Twig::with()` and `CraftCms\Cms\View\TemplateCaches::abortTemplateCache()`. ([#20798](https://github.com/craftcms/cms/pull/20798))
- Added `CraftCms\Cms\Field\Field::tableAttributeAlignment()`. ([#20782](https://github.com/craftcms/cms/pull/20782))
- `CraftCms\Cms\Element\Queries\Concerns\QueriesNestedElements::owner()` now accepts an array of owner elements. ([#20806](https://github.com/craftcms/cms/pull/20806))
- Renamed `craft-tab`’s `--c-tab-spacing-inline`, `--c-tab-spacing-block`, and `--c-tab-border-active` custom properties to `--c-tab-padding-inline`, `--c-tab-padding-block`, and `--c-tab-indicator-fill-active`. ([#20836](https://github.com/craftcms/cms/pull/20836))
- Added `CraftCms\Cms\Cp\Cp::iconHtml()` and `logoHtml()`, and `craft.cp.iconHtml()`. ([#20647](https://github.com/craftcms/cms/issues/20647))
- Removed `cpLogoUrl` from the control panel’s JavaScript config. ([#20647](https://github.com/craftcms/cms/issues/20647))
- `Craft.publishableSections` is now only available when the Yii adapter is installed. `Craft.creatableSections` should be used instead. ([#20704](https://github.com/craftcms/cms/pull/20704))
- `CraftCms\Cms\Cp\Events\CpDataResolving` listeners that set `publishableSections` should set `creatableSections` instead. ([#20704](https://github.com/craftcms/cms/pull/20704))
- `CraftCms\Cms\t()` now only falls back to Laravel’s translator for `group.key` messages, JSON translation keys, and messages with `:placeholder` parameters. ([#20704](https://github.com/craftcms/cms/pull/20704))
- Removed `CraftCms\Cms\Http\ViewModels\EntryIndexViewModel::publishableSections()`. ([#20704](https://github.com/craftcms/cms/pull/20704))
- Removed `craft\web\Controller::registerCsrfValidationExclusion()`. ([#20864](https://github.com/craftcms/cms/pull/20864))
- `CraftCms\Cms\Element\Elements::__construct()` no longer has a `$placeholders` argument. ([#20641](https://github.com/craftcms/cms/pull/20641))
- Added `CraftCms\Cms\Asset\Data\AssetTransformRequest::$immediately` and `$namedTransform`. ([#20588](https://github.com/craftcms/cms/issues/20588), [#20594](https://github.com/craftcms/cms/pull/20594))
- Added `CraftCms\Cms\Asset\AssetTransformers::withImmediateTransforms()`, `immediateTransforms()`, and `IMMEDIATE_TRANSFORMS_CONTEXT`. ([#20588](https://github.com/craftcms/cms/issues/20588), [#20594](https://github.com/craftcms/cms/pull/20594))
- Asset transform drivers now receive `$request->immediately`. ([#20588](https://github.com/craftcms/cms/issues/20588), [#20594](https://github.com/craftcms/cms/pull/20594))
- Element details panels can now pass `iconSvg`. ([#20615](https://github.com/craftcms/cms/pull/20615))
- Element editors’ custom action menu items and footer buttons can now have an `event` behavior. ([#20688](https://github.com/craftcms/cms/issues/20688), [#20696](https://github.com/craftcms/cms/pull/20696))
- Deprecated `CraftCms\Cms\Image\CraftAssetTransformDriver::withImmediateTransforms()` and `IMMEDIATE_TRANSFORMS_CONTEXT`. ([#20588](https://github.com/craftcms/cms/issues/20588), [#20594](https://github.com/craftcms/cms/pull/20594))
- Deprecated `CraftCms\Cms\Entry\Elements\Entry::metaFieldsHtml()`. `metaFieldsNodes()` should be used instead. ([#20846](https://github.com/craftcms/cms/issues/20846))
- Added `CraftCms\Cms\Dashboard\Dashboard::isWidgetTypeAvailable()`.
- Added `CraftCms\Cms\Console\Commands\UpCommand::add()`. ([#20584](https://github.com/craftcms/cms/pull/20584))
- Added `CraftCms\Cms\Dashboard\Contracts\WidgetInterface::$color`, `CraftCms\Cms\Dashboard\Dashboard::changeWidgetColor()`, and the `dashboard/change-widget-color` action. ([#20662](https://github.com/craftcms/cms/pull/20662))
- Added the `swatch-only` property to `<craft-select-color>`. ([#20662](https://github.com/craftcms/cms/pull/20662))
- Added `CraftCms\Cms\Http\RequestBodyLogProcessor`.
- Fixed a bug where OAuth providers’ `clientId` and `clientSecret` settings weren’t parsed for environment variables. ([#20882](https://github.com/craftcms/cms/issues/20882), [#20890](https://github.com/craftcms/cms/pull/20890))
- Fixed a bug where signing in with an OAuth provider returned a 404 error on sites whose base URL has a path. ([#20884](https://github.com/craftcms/cms/issues/20884), [#20889](https://github.com/craftcms/cms/pull/20889))
- Fixed a bug where OAuth providers’ “Sign in with …” buttons on the control panel login page didn’t work. ([#20913](https://github.com/craftcms/cms/issues/20913), [#20914](https://github.com/craftcms/cms/pull/20914))
- Fixed a bug where users could disconnect their last sign-in provider when they had no password or passkey. ([#20883](https://github.com/craftcms/cms/issues/20883), [#20891](https://github.com/craftcms/cms/pull/20891))
- Fixed a bug where element editors with legacy relation fields autosaved a provisional draft as soon as they loaded. ([#20869](https://github.com/craftcms/cms/issues/20869), [#20871](https://github.com/craftcms/cms/pull/20871))
- Fixed a bug where Live Preview kept showing discarded changes. ([#20839](https://github.com/craftcms/cms/issues/20839), [#20858](https://github.com/craftcms/cms/pull/20858))
- Fixed a bug where the web installer’s Port field was too narrow.
- Fixed a bug where installing failed if the web installer’s database step was skipped. ([#20819](https://github.com/craftcms/cms/issues/20819), [#20824](https://github.com/craftcms/cms/pull/20824))
- Fixed a bug where the web installer showed “[object Object]” when installing failed. ([#20819](https://github.com/craftcms/cms/issues/20819), [#20824](https://github.com/craftcms/cms/pull/20824))
- Fixed a bug where the web installer’s success screen didn’t show its icon. ([#20943](https://github.com/craftcms/cms/pull/20943))
- Fixed a bug where front-end login, logout, set password, and verify email paths returned a 404 error on sites whose base URL has a path. ([#20892](https://github.com/craftcms/cms/pull/20892))
- Fixed a bug where the web installer’s “Language” options didn’t include the languages’ names. ([#20818](https://github.com/craftcms/cms/issues/20818), [#20824](https://github.com/craftcms/cms/pull/20824))
- Fixed layout bugs in the web installer. ([#20817](https://github.com/craftcms/cms/issues/20817), [#20824](https://github.com/craftcms/cms/pull/20824))
- Fixed an error that occurred when installing Craft from the web installer with a blank Base URL. ([#20824](https://github.com/craftcms/cms/pull/20824))
- Fixed a bug where the web installer’s primary buttons were gray. ([#20824](https://github.com/craftcms/cms/pull/20824))
- Fixed an error that occurred when batched queue jobs queued their next batch on non-sync queues. ([#20791](https://github.com/craftcms/cms/issues/20791), [#20812](https://github.com/craftcms/cms/pull/20812))
- Fixed a bug where clicking a draggable item didn’t close open menus and popovers. ([#20681](https://github.com/craftcms/cms/pull/20681))
- Fixed bugs with slide pickers’ hover previews. ([#20681](https://github.com/craftcms/cms/pull/20681))
- Fixed a bug where Matrix fields’ “New entry” button did nothing in Blocks view mode when there were multiple entry types. ([#20750](https://github.com/craftcms/cms/pull/20750))
- Fixed a bug where Matrix fields’ “Create Button Label” setting wasn’t applied in Blocks view mode. ([#20750](https://github.com/craftcms/cms/pull/20750))
- Fixed a bug where sibling element query params and methods didn’t work for elements that have a parent. ([#20748](https://github.com/craftcms/cms/issues/20748), [#20761](https://github.com/craftcms/cms/pull/20761))
- Fixed a bug where some control panel screens failed to load when served over plain HTTP from a hostname other than `localhost`. ([#20680](https://github.com/craftcms/cms/issues/20680), [#20695](https://github.com/craftcms/cms/pull/20695))
- Fixed a bug where Assets fields restricted to a single location without subfolders could find and select files in its subfolders.
- Fixed a bug where stroke-based icons were shown as filled shapes on legacy control panel screens. ([#20613](https://github.com/craftcms/cms/issues/20613))
- Fixed a bug where “New entry” menus showed section and entry type names untranslated. ([#20704](https://github.com/craftcms/cms/pull/20704))
- Fixed a bug where images cropped against the left or top edge in the Image Editor could be saved with a sliver of padding. ([#20601](https://github.com/craftcms/cms/issues/20601))
- Fixed a bug where entry selection modals didn’t have a “New entry” button. ([#20598](https://github.com/craftcms/cms/issues/20598), [#20652](https://github.com/craftcms/cms/pull/20652))
- Fixed a bug where relation fields’ “Show the search input” setting had no effect. ([#20598](https://github.com/craftcms/cms/issues/20598), [#20654](https://github.com/craftcms/cms/pull/20654))
- Fixed a bug where relation fields’ selection modals allowed selecting the element being edited, even when self relations weren’t allowed. ([#20654](https://github.com/craftcms/cms/pull/20654))
- Fixed a bug where new nested entries in Matrix fields turned into spinners when their owner was saved with <kbd>Command</kbd>/<kbd>Ctrl</kbd> + <kbd>S</kbd>. ([#20616](https://github.com/craftcms/cms/issues/20616), [#20657](https://github.com/craftcms/cms/pull/20657))
- Fixed a bug where focus was lost after closing a relation field’s selection modal. ([#20653](https://github.com/craftcms/cms/pull/20653))
- Fixed a bug where focus was lost after choosing elements in an element select input that became full. ([#20659](https://github.com/craftcms/cms/pull/20659))
- Fixed a bug where pressing <kbd>Esc</kbd> while a toggletip was open closed its slideout or modal. ([#20642](https://github.com/craftcms/cms/pull/20642))
- Fixed a bug where linked chips didn’t show their full focus ring. ([#20642](https://github.com/craftcms/cms/pull/20642))
- Fixed a bug where typing lagged on entries with many fields. ([#20637](https://github.com/craftcms/cms/issues/20637))
- Fixed a bug where element chips in the Compare screen’s heading overflowed on narrow screens. ([#20668](https://github.com/craftcms/cms/pull/20668))
- Fixed a bug where open control panel tabs kept running a plugin’s old JavaScript after it was updated. ([#20683](https://github.com/craftcms/cms/issues/20683), [#20687](https://github.com/craftcms/cms/pull/20687))
- Fixed a bug where truncated element chips cut off the wrong end of bidirectional text. ([#20668](https://github.com/craftcms/cms/pull/20668))
- Fixed a bug where the New Users widget’s chart was unstyled. ([#20608](https://github.com/craftcms/cms/pull/20608))
- Fixed a bug where invalid Icon inputs showed an extra “error” message. ([#20608](https://github.com/craftcms/cms/pull/20608))
- Fixed a bug where card view designers’ settings were capped at 500px tall. ([#20596](https://github.com/craftcms/cms/issues/20596), [#20658](https://github.com/craftcms/cms/pull/20658))
- Fixed bugs with admin tables’ View menus. ([#20711](https://github.com/craftcms/cms/issues/20711), [#20720](https://github.com/craftcms/cms/pull/20720))
- Fixed a bug where web components in dragged items’ previews were drawn incorrectly.
- Fixed a bug where keys in info icons’ tooltips were hard to read in the light theme.
- Fixed a bug where rounded element chips didn’t have circular thumbnails for non-square images.
- Fixed a bug where text expander menus always opened below the cursor, even when there was more room above.
- Fixed a bug where long linked element chip labels were cut off without an ellipsis.
- Fixed a bug where context chips in Ask AI prompts could overflow the prompt’s bubble.
- Fixed a bug where the user menu showed a “Permissions” item on Craft Solo. ([#20621](https://github.com/craftcms/cms/issues/20621), [#20635](https://github.com/craftcms/cms/pull/20635))
- Fixed a bug where control panel forms could show the wrong fields after a failed save. ([#20632](https://github.com/craftcms/cms/pull/20632), [#20636](https://github.com/craftcms/cms/pull/20636))
- Fixed a bug where provisional drafts were saved twice on each autosave. ([#20639](https://github.com/craftcms/cms/issues/20639), [#20649](https://github.com/craftcms/cms/pull/20649))
- Fixed styling issues on legacy plugin control panel screens. ([#20591](https://github.com/craftcms/cms/pull/20591))
- Fixed a bug where plugin stylesheets and scripts shared between control panel screens could go missing after navigating between them. ([#20665](https://github.com/craftcms/cms/issues/20665))
- Fixed a bug where saving a plugin’s settings stored values from its config file in the project config. ([#20624](https://github.com/craftcms/cms/pull/20624))
- Fixed a bug where Yii HTTP exceptions thrown by legacy site controller actions resulted in 500 errors. ([#20614](https://github.com/craftcms/cms/issues/20614), [#20617](https://github.com/craftcms/cms/pull/20617))
- Fixed a bug where `edit/{id}` control panel URLs returned a 500 error rather than a 404 for elements without edit pages. ([#20698](https://github.com/craftcms/cms/pull/20698))
- Fixed a bug where fields could be saved with the same handle as another field. ([#20600](https://github.com/craftcms/cms/issues/20600), [#20607](https://github.com/craftcms/cms/pull/20607))
- Fixed an error that occurred when loading relation fields’ settings if a custom element source had a blank label. ([#20723](https://github.com/craftcms/cms/issues/20723), [#20734](https://github.com/craftcms/cms/pull/20734))
- Fixed an error that occurred when saving an entry via the `entries/save-entry` action with an `entryId` param submitted as form data. ([#20643](https://github.com/craftcms/cms/pull/20643))
- Fixed an error that occurred when changing a password from **My Account** → **Password**. ([#20585](https://github.com/craftcms/cms/pull/20585))
- Fixed an error that occurred when running `php artisan passport:purge`. ([#20676](https://github.com/craftcms/cms/pull/20676))
- Fixed an infinite recursion when calling `craft\console\User::setIdentity()` with `null`. ([#20602](https://github.com/craftcms/cms/issues/20602), [#20606](https://github.com/craftcms/cms/pull/20606))
- Fixed a bug where asset indexing included the default asset transformer’s volume directories. ([#20589](https://github.com/craftcms/cms/pull/20589))
- Fixed a bug where subclasses of core element types were authorized by the generic element policy. ([#20603](https://github.com/craftcms/cms/issues/20603), [#20605](https://github.com/craftcms/cms/pull/20605))
- Fixed a bug where named image transforms were stored and indexed by their parameters rather than their handle. ([#20588](https://github.com/craftcms/cms/issues/20588), [#20594](https://github.com/craftcms/cms/pull/20594))
- Fixed an error that occurred when transforming an asset that its asset transformer can’t transform. ([#20588](https://github.com/craftcms/cms/issues/20588), [#20594](https://github.com/craftcms/cms/pull/20594))
- Fixed a bug where `asset.getUrl()` returned `null` for assets that their asset transformer can’t transform, when a transform was set. ([#20588](https://github.com/craftcms/cms/issues/20588), [#20594](https://github.com/craftcms/cms/pull/20594))
- Fixed a bug where saving plugin settings with “Save and continue editing” could redirect to the front-end homepage. ([#20619](https://github.com/craftcms/cms/pull/20619))
- Fixed a bug where validation errors for environment-variable-aware settings ignored custom attribute labels and messages. ([#20620](https://github.com/craftcms/cms/pull/20620))
- Fixed a bug where element indexes’ Link columns showed links for non-live elements. ([#20604](https://github.com/craftcms/cms/issues/20604))
- Fixed a bug where uploaded PNGs could be saved uncompressed when GD was used. ([#20618](https://github.com/craftcms/cms/pull/20618))
- Fixed an error that occurred when uploading a sanitized image to a volume whose filesystem closes the file stream after writing it. ([#20710](https://github.com/craftcms/cms/pull/20710))
- Fixed a bug where saving the Team user group’s permissions programmatically could cause `project-config/apply` to fail. ([#20595](https://github.com/craftcms/cms/issues/20595))
- Fixed a bug where global nav icons shifted when the sidebar was expanded or collapsed. ([#20612](https://github.com/craftcms/cms/pull/20612))
- Fixed a bug where folder breadcrumbs had extra space after each separator. ([#20612](https://github.com/craftcms/cms/pull/20612))
- Fixed a bug where the “Saved” status in element editors’ footers wasn’t vertically centered.
- Fixed a bug where element editors with relation fields kept running code on every animation frame while idle. ([#20650](https://github.com/craftcms/cms/pull/20650))
- Fixed a bug where CSS selectors within SVGs output by `svg()` didn’t always match their elements.
- Fixed a bug where the System Messages utility suggested `user` variables for every message. ([#20623](https://github.com/craftcms/cms/pull/20623))
- Fixed a bug where Preview never loaded in legacy element editors for users who could view the element but not save it. ([#20572](https://github.com/craftcms/cms/issues/20572))
- Fixed a bug where element selector modals didn’t show structure levels in the “Display in a structured table” view mode. ([#20664](https://github.com/craftcms/cms/pull/20664))
- Fixed a bug where revalidating a model or element could skip attributes or check stale values. ([#20690](https://github.com/craftcms/cms/issues/20690), [#20693](https://github.com/craftcms/cms/pull/20693))
- Fixed a bug where cloned models and elements were validated with the original’s values. ([#20691](https://github.com/craftcms/cms/issues/20691), [#20693](https://github.com/craftcms/cms/pull/20693))
- Fixed an error that could occur when creating a revision of an element with invalid custom field values. ([#20693](https://github.com/craftcms/cms/pull/20693))
- Fixed an error that occurred when an `EVENT_DEFINE_ACTION_MENU_ITEMS` handler added an item with an `action` array. ([#20688](https://github.com/craftcms/cms/issues/20688), [#20696](https://github.com/craftcms/cms/pull/20696))
- Fixed a bug where page titles set with `craft\web\View::$title` weren’t output. ([#20706](https://github.com/craftcms/cms/pull/20706))
- Fixed an error that occurred when validating an element with eager-loaded Assets field values. ([#20707](https://github.com/craftcms/cms/issues/20707), [#20712](https://github.com/craftcms/cms/pull/20712))
- Fixed a bug where POST requests to legacy controllers with CSRF validation disabled were rejected when routed via site URL rules. ([#20709](https://github.com/craftcms/cms/issues/20709), [#20715](https://github.com/craftcms/cms/pull/20715))
- Fixed a bug where legacy controllers’ `beforeAction()` methods were called twice on POST requests. ([#20854](https://github.com/craftcms/cms/issues/20854), [#20864](https://github.com/craftcms/cms/pull/20864))
- Fixed a bug where legacy controllers’ per-action CSRF exclusions could leak into later requests on long-running processes. ([#20864](https://github.com/craftcms/cms/pull/20864))
- Fixed a bug where POST requests to legacy controllers with CSRF validation disabled were rejected when routed via control panel URL rules. ([#20864](https://github.com/craftcms/cms/pull/20864))
- Fixed an error that occurred when calling `column()` on an element query. ([#20708](https://github.com/craftcms/cms/issues/20708), [#20716](https://github.com/craftcms/cms/pull/20716))
- Fixed a bug where project config handlers for a path weren’t called when a nested value was set before the path existed. ([#20714](https://github.com/craftcms/cms/pull/20714))
- Fixed errors that occurred when writing to volumes via legacy APIs. ([#20725](https://github.com/craftcms/cms/issues/20725), [#20729](https://github.com/craftcms/cms/pull/20729))
- Fixed a bug where popovers whose content rendered after they opened could open toward the side with less room.
- Fixed a bug where the dropdown arrows in multi-select comboboxes and rich selects didn’t line up with other selects’.
- Fixed a bug where clicking empty space in an expanded global sidebar subnav went to the parent item’s page. ([#20713](https://github.com/craftcms/cms/issues/20713), [#20721](https://github.com/craftcms/cms/pull/20721))
- Fixed an error that occurred when calling `craft\helpers\Markdown::process()` or `processParagraph()` with flavors other than `original`. ([#20726](https://github.com/craftcms/cms/issues/20726), [#20730](https://github.com/craftcms/cms/pull/20730))
- Fixed a bug where some `craft\services\Assets` event handlers weren’t called. ([#20746](https://github.com/craftcms/cms/issues/20746), [#20759](https://github.com/craftcms/cms/pull/20759))
- Fixed a bug where cloned entries could lose their authors. ([#20724](https://github.com/craftcms/cms/issues/20724), [#20732](https://github.com/craftcms/cms/pull/20732))
- Fixed a bug where cloned elements could lose their Content Block field values. ([#20732](https://github.com/craftcms/cms/pull/20732))
- Fixed a bug where `relatedTo` element query params only matched relations for the first site, when querying multiple sites. ([#20747](https://github.com/craftcms/cms/issues/20747), [#20758](https://github.com/craftcms/cms/pull/20758))
- Fixed a bug where input placeholder text in colored cards wasn’t tinted to match the card.
- Fixed a bug where live-updating settings sometimes didn’t update after a change.
- Fixed a bug where screen readers announced the “Confirm your identity” modal as a nested dialog. ([#20590](https://github.com/craftcms/cms/pull/20590))
- Fixed a bug where typing over a selected negative amount in a money input dropped the minus sign. ([#20064](https://github.com/craftcms/cms/pull/20064))
- Fixed a bug where queue workers couldn’t find control panel templates after their first loop. ([#20741](https://github.com/craftcms/cms/issues/20741), [#20757](https://github.com/craftcms/cms/pull/20757))
- Fixed a bug where Link fields’ element references weren’t tracked after upgrading from Craft 5. ([#20749](https://github.com/craftcms/cms/issues/20749), [#20760](https://github.com/craftcms/cms/pull/20760))
- Fixed a bug where user emails sent from the front end always linked to the primary site. ([#20743](https://github.com/craftcms/cms/issues/20743), [#20763](https://github.com/craftcms/cms/pull/20763))
- Fixed an error that occurred when calling `craft\web\User::setIdentity()` with a user element. ([#20762](https://github.com/craftcms/cms/issues/20762), [#20768](https://github.com/craftcms/cms/pull/20768))
- Fixed bugs with `craft\services\Sites::saveSite()` and `saveGroup()`. ([#20787](https://github.com/craftcms/cms/issues/20787), [#20811](https://github.com/craftcms/cms/pull/20811))
- Fixed a bug where element index status menus showed custom statuses defined with a label and color as JSON. ([#20736](https://github.com/craftcms/cms/pull/20736))
- Fixed a bug where `craft\services\Fields` layout methods didn’t find field layouts by Craft 5 element class names. ([#20788](https://github.com/craftcms/cms/issues/20788), [#20815](https://github.com/craftcms/cms/pull/20815))
- Fixed a bug where dashboard widgets could shrink when their settings were opened. ([#20771](https://github.com/craftcms/cms/pull/20771))
- Fixed a bug where running pending migrations from the control panel on MySQL restored the database backup even when the migrations succeeded. ([#20784](https://github.com/craftcms/cms/pull/20784))
- Fixed a bug where `afterCommit` callbacks could stop running on MySQL after installing or uninstalling a plugin, or running migrations. ([#20784](https://github.com/craftcms/cms/pull/20784))
- Fixed a bug where Craft didn’t recheck its requirements after an install was moved.
- Fixed a bug where Craft checked its requirements on every control panel request when `cacheDuration` was `0`.
- Fixed a bug where `storeLocalSource()` did nothing when no destination was passed. ([#20775](https://github.com/craftcms/cms/pull/20775))
- Fixed a bug where queue jobs whose worker died stayed reserved. ([#20792](https://github.com/craftcms/cms/pull/20792))
- Fixed a bug where one failed queue job stopped control panel requests from running the queue. ([#20792](https://github.com/craftcms/cms/pull/20792))
- Fixed a bug where image transforms, search index updates, and asset indexing entries were never finished if their worker died. ([#20792](https://github.com/craftcms/cms/pull/20792))
- Fixed a bug where two requests could generate the same image transform at once. ([#20792](https://github.com/craftcms/cms/pull/20792))
- Fixed a bug where image transforms that failed once kept their error after they were generated. ([#20792](https://github.com/craftcms/cms/pull/20792))
- Fixed a bug where a late progress update could mark a finished queue job as running again. ([#20792](https://github.com/craftcms/cms/pull/20792))
- Fixed a bug where queue jobs pushed with a delay of 0 seconds didn’t show in the queue status. ([#20792](https://github.com/craftcms/cms/pull/20792))
- Fixed a bug where records of cancelled queue jobs were never pruned. ([#20792](https://github.com/craftcms/cms/pull/20792))
- Fixed a bug where `craft\queue\Queue::status()` and `isFailed()` read a nonexistent `queue` table. ([#20792](https://github.com/craftcms/cms/pull/20792))
- Fixed a bug where releases could get stuck in the “Publishing” status. ([#20793](https://github.com/craftcms/cms/pull/20793))
- Fixed a bug where deactivated, suspended, and pending users stayed signed in. ([#20794](https://github.com/craftcms/cms/pull/20794))
- Fixed a bug where concurrent failed login attempts could be miscounted. ([#20794](https://github.com/craftcms/cms/pull/20794))
- Fixed a bug where loading a user whose lockout had expired unlocked them in the database. ([#20794](https://github.com/craftcms/cms/pull/20794))
- Fixed a bug where verifying a new email address could save an address that another account already had. ([#20794](https://github.com/craftcms/cms/pull/20794))
- Fixed bugs where `CraftCms\Cms\Plugin\Plugins::getPlugin()` and `getPluginInfo()` didn’t reflect plugins enabled earlier in the request. ([#20795](https://github.com/craftcms/cms/pull/20795))
- Fixed a bug where forcing a project config sync from the control panel kept forcing changes for the rest of the request. ([#20796](https://github.com/craftcms/cms/pull/20796))
- Fixed a bug where project config events could stay muted, or changes stay forced, after a failure. ([#20796](https://github.com/craftcms/cms/pull/20796))
- Fixed a bug where finishing an update from the control panel turned off maintenance mode that an admin had turned on. ([#20797](https://github.com/craftcms/cms/pull/20797))
- Fixed a bug where the Laravel app’s own views could resolve to Craft’s control panel views. ([#20798](https://github.com/craftcms/cms/pull/20798))
- Fixed a bug where control panel templates could render with a front-end Twig environment after a system message was sent. ([#20798](https://github.com/craftcms/cms/pull/20798))
- Fixed a bug where CSS and JavaScript registered after an exception within a `{% cache %}` tag weren’t output. ([#20798](https://github.com/craftcms/cms/pull/20798))
- Fixed a bug where applying a draft in a queue job or MCP stdio call recorded changed fields too late, or when applying failed. ([#20799](https://github.com/craftcms/cms/pull/20799))
- Fixed a bug where bulk operations spread over several queue jobs could skip deferred work. ([#20799](https://github.com/craftcms/cms/pull/20799))
- Fixed a bug where queue workers and the MCP stdio server didn’t store deprecation warnings correctly. ([#20799](https://github.com/craftcms/cms/pull/20799))
- Fixed a bug where concurrent autosaves could create duplicate provisional drafts. ([#20800](https://github.com/craftcms/cms/pull/20800))
- Fixed an error that occurred when the Craft API returned an update with a missing or unknown status. ([#20801](https://github.com/craftcms/cms/pull/20801))
- Fixed a bug where icon sets deferred after icon sets were first read were never registered. ([#20801](https://github.com/craftcms/cms/pull/20801))
- Fixed an n+1 query bug when working with Content Block fields. ([#20776](https://github.com/craftcms/cms/issues/20776))
- Fixed a bug where renaming an asset folder didn’t update subfolders’ paths if their case differed. ([#20773](https://github.com/craftcms/cms/issues/20773))
- Fixed a bug where unitless editable table column widths weren’t treated as pixels. ([#20781](https://github.com/craftcms/cms/issues/20781), [#20808](https://github.com/craftcms/cms/pull/20808))
- Fixed a bug where element chips were hard to see in highlighted options. ([#20778](https://github.com/craftcms/cms/issues/20778), [#20807](https://github.com/craftcms/cms/pull/20807))
- Fixed a bug where `EntryMetaFieldsResolving` listeners and `EVENT_DEFINE_META_FIELDS` handlers didn’t affect the entry edit screen. ([#20846](https://github.com/craftcms/cms/issues/20846))
- Fixed a bug where PHP scripts that booted Craft with the Yii2 adapter exited with status 0 on uncaught exceptions. ([#20822](https://github.com/craftcms/cms/issues/20822), [#20830](https://github.com/craftcms/cms/pull/20830))
- Fixed a bug where applying an outdated draft could delete other sites’ nested entries. ([#20838](https://github.com/craftcms/cms/issues/20838))
- Fixed a bug where changing a Link field’s label in a draft could cause autosave to run repeatedly. ([#20870](https://github.com/craftcms/cms/pull/20870))
- Fixed a bug where `craft-tooltip` text didn’t always wrap. ([#20891](https://github.com/craftcms/cms/pull/20891))
- Fixed a bug where nested element fields on initially hidden tabs didn’t collapse their “Add {type}” buttons into a menu. ([#20893](https://github.com/craftcms/cms/pull/20893))
- Fixed an error that occurred when saving an element from a front-end form with a file uploaded to an Assets field. ([#20881](https://github.com/craftcms/cms/issues/20881))
- Fixed a bug where menus, popovers, and tooltips opened toward the wrong side in right-to-left languages. ([#20900](https://github.com/craftcms/cms/pull/20900))
- Fixed a bug where some icons weren’t mirrored in right-to-left languages. ([#20900](https://github.com/craftcms/cms/pull/20900))
- Fixed a bug where Markdown fields didn’t track ref tags that look like emoji shortcodes. ([#20901](https://github.com/craftcms/cms/pull/20901))
- Fixed bugs with the global sidebar when closed on smaller screens. ([#20897](https://github.com/craftcms/cms/pull/20897))
- Fixed a bug where garbage collection could block other requests’ database writes. ([#20885](https://github.com/craftcms/cms/issues/20885))
- Fixed a bug where uploading an indexed PNG with Imagick merged similar palette colors. ([#20916](https://github.com/craftcms/cms/issues/20916))
- Fixed a bug where uploading a 16-bit greyscale PNG with Imagick merged its grey levels and saved it as a color image. ([#20926](https://github.com/craftcms/cms/pull/20926))
- Fixed a bug where the `entrify/categories` and `entrify/tags` commands deleted custom entry sources restricted to user groups. ([#20875](https://github.com/craftcms/cms/issues/20875))
- Fixed a bug where element indexes didn’t show the “Edit inline” button in Structure view. ([#20867](https://github.com/craftcms/cms/issues/20867), [#20909](https://github.com/craftcms/cms/pull/20909))
- Fixed a bug where deleting a global set deleted every field layout. ([#20915](https://github.com/craftcms/cms/issues/20915))
- Fixed a bug where the updater’s page title was “updater/Index”. ([#20925](https://github.com/craftcms/cms/pull/20925))
- Fixed a bug where asset indexes didn’t preload thumbnails when a thumbnail URL listener was registered. ([#20831](https://github.com/craftcms/cms/discussions/20831), [#20927](https://github.com/craftcms/cms/pull/20927))
- Fixed a bug where the “globe” icon was blank in some places. ([#20931](https://github.com/craftcms/cms/issues/20931), [#20939](https://github.com/craftcms/cms/pull/20939))
- Fixed a bug where element cards’ titles, chip attributes, and status badges had no space between them, and chip attributes were cut off on cover cards. ([#20947](https://github.com/craftcms/cms/pull/20947))
- Fixed a bug where entry cards in element indexes didn’t show entries’ statuses. ([#20932](https://github.com/craftcms/cms/issues/20932), [#20942](https://github.com/craftcms/cms/pull/20942))
- Fixed a bug where the card layout preview showed a status when the entry type’s “Show the Status field” setting was off. ([#20932](https://github.com/craftcms/cms/issues/20932), [#20945](https://github.com/craftcms/cms/pull/20945))
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) SSRF vulnerability. (GHSA-53c3-ggrg-m3hg)
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) RCE vulnerability. (GHSA-2xwp-6jjc-hfmm)
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) authorization bypass vulnerability. (GHSA-r4pw-6wr6-6rm8)
- Fixed a [low-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) information disclosure vulnerability.

## 6.0.0-beta.1 - 2026-11-10

### Control Panel
- Added a command palette, opened from the search button in the global header or with <kbd>Command</kbd>/<kbd>Ctrl</kbd> + <kbd>K</kbd>. It finds fields, tabs, and Matrix blocks on the current page, control panel pages and settings, entries, assets, users, and releases, and runs actions such as creating entries and settings, publishing releases, clearing caches, and changing preferences, with the same permission checks as the screens they stand in for. It also searches the Craft CMS documentation, and lists recently visited pages when nothing has been typed. ([#20081](https://github.com/craftcms/cms/pull/20081))
- Added Ask AI, an AI assistant chat beside every control panel screen, opened from the sparkles button in the global header, with <kbd>Command</kbd>/<kbd>Ctrl</kbd> + <kbd>I</kbd>, or from the command palette. It answers with Craft’s MCP tools as the signed-in user, works with the element being edited, shows elements, settings, and fields in its replies, asks questions with answers to choose from, and proposes changes that users review and apply to the form. MCP tools that change anything need the user’s approval, and chats are saved for each user. Users can add fields, elements, and other items to a message as context, or mention them by typing `@` or `{`. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Links to fields, such as those in Ask AI’s replies, now open the tab or details panel the field is in. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Readable text, such as Ask AI’s replies, now styles ordered lists, task lists, blockquotes, and inline code. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Modified fields on drafts and revisions now have a “Compare changes” action, which shows how the field’s value differs from the current entry or the previous revision. Matrix fields that show their entries as cards or in an index show them as cards, with the edited and new ones marked, and each card can be opened in a new tab. ([#8135](https://github.com/craftcms/cms/discussions/8135), [#20307](https://github.com/craftcms/cms/pull/20307))
- Entries now have a Compare screen, at `compare/{id}`, which shows two versions side by side: a draft and the current entry, two revisions, the user’s unsaved changes and the entry as it’s saved, or the entry in two sites. Two separate entries can be compared too, at `compare/{fromId}/{toId}`, from element indexes’ “Compare” action, which is offered when two elements with the same field layout are selected, with the heading “Compare [entry] with [entry]” and each side’s own version menu. It’s opened from the Versions panel (formerly “Revisions”), which has a compare button beside each draft and revision, from the Sites panel, from the “Compare changes” item atop the editor’s action menu, and from the “Showing your unsaved changes” notice. The two versions are shown as editor panes with their fields lined up in their tabs, including sidebar tabs, and changed fields are marked on the side that made the change, or on both when neither did. Selecting a tab on either side selects it on both. Either version, or both, can be edited in place when the user can save it, with autosave and its own Save button, unless it’s a revision, and fields are marked as they’re edited. Arrow buttons between the panes copy a field’s value from one version into the other, with an “Undo” option. Each pane has a menu for choosing another version or another site, for whichever differs between the two panes, and a button between them swaps the two sides. On narrow screens, each field’s two versions are stacked, marked A and B. Between sites, translatable fields are marked when their values differ, and fields that aren’t translated aren’t. Nested and related elements, such as Matrix entries and relations, keep each version’s own order, with faint lines connecting the elements that moved, which are highlighted when either end is hovered or focused, and that follow the element when it’s reordered on the editable side. “Compare changes” draws the same lines. ([#20384](https://github.com/craftcms/cms/pull/20384), [#20474](https://github.com/craftcms/cms/pull/20474))
- Removed the “Copy value from site” field action. Field values can be copied between sites from the Compare screen instead. ([#20384](https://github.com/craftcms/cms/pull/20384))
- Fields whose values can be copied between versions on the Compare screen, such as text, number, date, option, relation, Link, Table, and Color fields, now have a “Copy value” action while they have a value, which copies the field’s value to the clipboard and shows a preview of it, such as the related elements’ chips, the table’s first rows, the selected options with their icons and colors, a color’s swatch, the icon, or color-coded JSON and Markdown. Other apps get it as text, with tables as rows that spreadsheets split into cells, links as their URLs (linked from their labels in apps that take rich text), amounts with their currency, and dates as the user’s locale writes them. Fields that can take the copied value then have a “Paste value” action, which fills them with it. Values are only pasted into fields that could have been given them by hand, such as text within the field’s length limit and without line breaks for single-line fields, or options the field has, and relations only into the same field, such as on another entry. Pressing <kbd>Ctrl</kbd>/<kbd>Command</kbd> + <kbd>V</kbd> within a field that takes the value, outside its text inputs, pastes it too, as long as the clipboard still holds what was copied. ([#20449](https://github.com/craftcms/cms/pull/20449))
- Element cards can now be cover cards, where the thumbnail image fills the card, with the header and content laid over it on a blurred bar, backing, or scrim that keeps them legible over any image: white on black, or black on white over light images. Cover cards’ attribute previews are limited to one line. Card view designers have a new “Thumb Style” setting, with “Normal”, “Cover”, and “Auto” options, which defaults to “Auto” for asset volumes. Other element types’ cards can be covered too, when their thumbnail is an asset’s image, such as a user’s photo, or an image from the first of their “Thumb Sources” that has a thumbnail, including fields within Content Blocks and related elements’ own thumbnails. Only images from assets can cover a card. With “Auto”, images smaller than 480×360, narrower than 3:4, wider than 2:1, or possibly transparent keep the normal card. ([#20148](https://github.com/craftcms/cms/pull/20148), [#20152](https://github.com/craftcms/cms/pull/20152), [#20181](https://github.com/craftcms/cms/pull/20181))
- Element cards whose header has no label, such as asset cards, now show just their checkbox and action button over the card, without a header bar, and cards whose header has nothing in it no longer show one at all. Entry cards keep their header bar, with their entry type’s label and icon. ([#20148](https://github.com/craftcms/cms/pull/20148))
- Plain links to control panel pages, such as those in elements’ metadata and other server-rendered HTML, now open with Inertia rather than reloading the page. ([#20118](https://github.com/craftcms/cms/pull/20118))
- Added a “Theme” user preference, with “Light”, “Dark”, and “System” options. “System” is the default. Pages shown to logged-out users, such as the login page, always follow the system’s light or dark setting. ([#19966](https://github.com/craftcms/cms/pull/19966))
- Added a control panel notification center.
- Added flyout menus to the global control panel nav, for accessing sub-pages of non-selected sections. ([#19648](https://github.com/craftcms/cms/pull/19648))
- Added Settings → System → CP Navigation, where administrators can customize the control panel’s navigation: reorder items and move them between sections, rename them, change their icons, hide them, and add sections and links, such as links straight to a single’s entry, which can be limited to users who match a condition. ([#20247](https://github.com/craftcms/cms/pull/20247))
- User groups can now have their own control panel navigations, which build on the default navigation and save only what they change, so changes to the default carry through to them. People in more than one group get the first of their groups’ navigations, in the order administrators put them in. (Craft Pro and Enterprise only.) ([#20247](https://github.com/craftcms/cms/pull/20247))
- Control panel success, notice, and error messages now stack, newest first, and can be swiped away. Errors and messages with actions stay until dismissed.
- Admin table links and create actions can now open in a slideout with a custom width, via the `slideoutWidth` link option and new `slideout` and `slideoutWidth` arguments on `CraftCms\Cms\Ui\Nodes\Table::createAction()`.
- Double-clicking an admin table row now opens its link's slideout, if it has one.
- Sortable checkbox selects, such as “Card Attributes”, “Table Columns”, and “Default Table Columns”, now list only the selected options, with an “Add item” menu for the rest. ([#20001](https://github.com/craftcms/cms/pull/20001), [#20036](https://github.com/craftcms/cms/pull/20036))
- Slideouts can now be resized horizontally, and remember their width. ([#19978](https://github.com/craftcms/cms/pull/19978))
- Slideouts’ details panes that were folded away for lack of room now reopen once the slideout is wide enough again. ([#19978](https://github.com/craftcms/cms/pull/19978))
- Content within black cards, chips, and badges, such as buttons, badges, and links, is now styled as in the dark theme.
- Card view designers now preview users with a sample user’s name, default avatar, and active status.
- The control panel now warns users a couple of minutes before their session expires, with options to stay signed in or sign out, and lets them sign back in without leaving the page once it has. ([#20086](https://github.com/craftcms/cms/pull/20086))
- The global nav now groups Entries and Assets under a “Content” heading, and Users, GraphQL, Utilities, Settings, and Plugin Store under an “Administration” heading. ([#19903](https://github.com/craftcms/cms/pull/19903))
- The Plugin Store is now part of the control panel rather than a standalone app, with the store’s categories in the secondary nav, plugin pages whose Overview, Reviews, Editions, and Changelog tabs each have their own URL, and a cart that opens in a dialog from the store’s toolbar.
- Plugins in the Plugin Store whose latest compatible release requires or suggests `craftcms/yii2-adapter` now show a “Requires the Yii2 adapter” notice, and installing them also installs the adapter, unless `composer.json` already requires it.
- Dates are now shown in the calendar of the user’s formatting locale, such as the Persian calendar for Persian or the Buddhist calendar for Thai. Named and ICU date formats in Twig, such as `|date('short')`, follow the site locale’s calendar too. ([#8741](https://github.com/craftcms/cms/discussions/8741), [#20085](https://github.com/craftcms/cms/pull/20085))
- Element editor slideouts now have the full Save menu, including “Save and continue editing”, as well as an action menu and an “Open in a new tab” button. ([#19748](https://github.com/craftcms/cms/pull/19748), [#19854](https://github.com/craftcms/cms/pull/19854))
- Modals, including the Customize Sources modal and element selection modals, can now be resized. ([#20008](https://github.com/craftcms/cms/pull/20008))
- Pressing <kbd>Ctrl</kbd>/<kbd>Command</kbd> + <kbd>Return</kbd> in a text input or textarea now submits its form. ([#20025](https://github.com/craftcms/cms/pull/20025))
- The control panel now uses the Inter typeface, bundled with Craft, rather than the operating system’s UI font, so it looks the same on every platform. Languages whose scripts Inter doesn’t cover, such as Arabic, Hebrew, Thai, Chinese, Japanese, and Korean, still use the system font for those characters.
- Control panel text is now drawn with grayscale antialiasing on macOS, figures in tables and times line up in columns, shadows have a cool tint that matches the interface, and keyboard shortcuts share one keycap style. ([#20544](https://github.com/craftcms/cms/pull/20544))
- Refreshed the control panel’s styling, including modals, buttons, form inputs, editable tables, chips, Matrix blocks, status badges, and file and folder icons. ([#19942](https://github.com/craftcms/cms/pull/19942), [#20008](https://github.com/craftcms/cms/pull/20008), [#20085](https://github.com/craftcms/cms/pull/20085))
- Updated the control panel’s icons to Font Awesome 7. Parts of some icons now extend a little beyond their icon’s box, rather than being clipped. ([#20520](https://github.com/craftcms/cms/pull/20520))
- Icons that Font Awesome 7 renamed, such as `user-large`, `film-simple`, and `grid-horizontal` (now `user`, `film`, and `grip`), no longer show when referenced by their Font Awesome 6 names, including in Icon field values, entry type and option icons, and plugins’ icon names. ([#20520](https://github.com/craftcms/cms/pull/20520))
- “Pending” statuses are now blue rather than orange, and “Edited” badges and modified-field indicators are now violet rather than blue. ([#20258](https://github.com/craftcms/cms/pull/20258))
- Link and Email field values in element indexes and cards now stay on one line, cut off with an ellipsis, after a button that shows the full address with options to open or copy it. Hovering over the link shows the same details. ([#20123](https://github.com/craftcms/cms/pull/20123))
- The “View Mode” (Matrix, relation, Addresses, and Content Block fields), “Thumb Style”, “Section Type”, and image transforms’ “Mode” settings now show their options as joined, illustrated buttons, with each option’s label inside the button, below its illustration, and the selected option’s illustration drawn in blue. When there isn’t room for them in one row, they wrap as separate buttons. ([#20233](https://github.com/craftcms/cms/pull/20233), [#20285](https://github.com/craftcms/cms/pull/20285))
- Dashboard widgets, such as Recent Entries and My Drafts, now update when elements are saved, in the same browser tab or another one. ([#20485](https://github.com/craftcms/cms/pull/20485))
- Fixed a bug where date pickers within slideouts could open far away from their inputs at some browser zoom and display scaling levels. ([#20399](https://github.com/craftcms/cms/issues/20399))

### Workflows
- Added publishing workflows, which control when drafts may be applied to entries. Workflows are configured from Settings → Workflows and assigned to sections. (Craft Pro and Enterprise only.) ([#19667](https://github.com/craftcms/cms/pull/19667))
- Changes to enabled entries in sections with a workflow are now saved as drafts, which must be submitted for review and approved by each workflow stage before they can be applied. ([#19667](https://github.com/craftcms/cms/pull/19667))
- Added a “Workflow” element details tab, for submitting drafts for review, reviewing them, and viewing workflow activity history. ([#19667](https://github.com/craftcms/cms/pull/19667))
- Added the “User Review” workflow stage type, which supports per-group approval requirements, carried-over approvals, change requests, and email notifications for reviewers. ([#19667](https://github.com/craftcms/cms/pull/19667))
- Added releases, which group saved drafts of entries and other top-level elements so they can be scheduled and published together, atomically. A release’s drafts can be stepped through in a Live Preview–style view, opened from the release screen’s Preview button, with warnings on any drafts that are blocking the release, and edited beside their preview. Drafts in a release can be queried with the `releaseId` element query param and GraphQL argument, and the “Query for releases” GraphQL schema permission adds `releases` and `release` queries.

### Elements
- Added Markdown comments to element activity timelines, with support for editing, removing, structured user mentions, syntax-highlighted code blocks, and email notifications.
- Element index searches now update results as users type. ([#19754](https://github.com/craftcms/cms/pull/19754))
- Clicking anywhere on an element index table row or card (other than an interactive control) now selects it. ([#19351](https://github.com/craftcms/cms/pull/19351))
- Element index selections now carry across pages, and bulk actions apply to all of them. Selections are cleared when the search, status, filters, source, or site change. ([#10295](https://github.com/craftcms/cms/discussions/10295), [#20262](https://github.com/craftcms/cms/pull/20262))
- Selecting every result on an element index page now shows a banner under the header that offers to select all of the index’s results, on every page. Bulk actions apply to them all, other than any deselected afterwards. The page controls now stay in the element index footer while elements are selected. ([#10295](https://github.com/craftcms/cms/discussions/10295), [#11833](https://github.com/craftcms/cms/discussions/11833), [#20262](https://github.com/craftcms/cms/pull/20262))
- Bulk element actions on more than 100 elements now run from a queue job. Actions that can’t, such as downloads and duplicating with descendants, are hidden once more than 100 elements are selected. ([#11833](https://github.com/craftcms/cms/discussions/11833), [#20262](https://github.com/craftcms/cms/pull/20262))
- Element index View menus now have a “Thumb Size” setting in table, structure, and thumbnail views, with “Small”, “Medium”, and “Large” options, plus “XL” and “2XL” in thumbnail view. Each view remembers its own size, and chips take a size to suit their thumbnails. ([#20083](https://github.com/craftcms/cms/discussions/20083), [#20124](https://github.com/craftcms/cms/pull/20124))
- Element indexes now show placeholders while their results load, rather than a spinner. Placeholders match the view mode and thumbnail size the results will be shown at, and the source’s card thumbnail style and alignment, so results no longer show at the default thumbnail size before switching to the chosen one. ([#20199](https://github.com/craftcms/cms/pull/20199), [#20142](https://github.com/craftcms/cms/issues/20142))
- Thumbnail views in element indexes and relational fields now show each element as a chip, with its thumbnail above its label. ([#20083](https://github.com/craftcms/cms/discussions/20083), [#20124](https://github.com/craftcms/cms/pull/20124))
- Element index sources can now show a count of their elements in the control panel nav, via a new “Show count” setting in the “Customize sources” modal. Entries, assets, and users support it.
- Apps can now manage their own Eloquent models as elements in the control panel, with an element index and nav item, an element editor, permissions or model policies, search, activity history, relation fields, and Twig element queries. Elements are kept in sync with their models in both directions, and the models and their tables are left unchanged. ([#19971](https://github.com/craftcms/cms/pull/19971))
- Element edit pages now have a “Sites” pane in their details sidebars on multi-site installs, in place of the “Status” pane. It lists the sites the element is saved to, with status toggles and links to the element in each site, and lets authors add the element to other sites, or remove it from them. Element editor slideouts can be switched to other sites from it. ([#20061](https://github.com/craftcms/cms/pull/20061))
- Deleting an element for the only site it exists in now soft-deletes it, unless it’s a draft or nested element. ([#20060](https://github.com/craftcms/cms/pull/20060))
- Element editor slideouts now have a “Preview” button, which opens Live Preview with the slideout’s editor beside the preview. ([#14298](https://github.com/craftcms/cms/discussions/14298), [#19964](https://github.com/craftcms/cms/pull/19964))
- Live Preview no longer flickers when it reloads. The updated page loads behind the current one and is swapped in once it’s ready, keeping the scroll position. ([#19964](https://github.com/craftcms/cms/pull/19964))
- Live Preview now fades between device sizes, rather than re-laying out the previewed page throughout the animation. ([#19964](https://github.com/craftcms/cms/pull/19964))
- Live Preview now reloads once after a run of quick edits, rather than after every autosave. ([#19964](https://github.com/craftcms/cms/pull/19964))
- Live Preview no longer uses iFrame Resizer. The previewed page always scrolls within its iframe.
- Live Preview’s editor is now docked to the right of the preview, with the element’s details panels beside it. Slideouts opened from the editor now cover it as nested views, with a Back button.
- Entries and assets can no longer be deleted for the only site they exist in, via the `elements/delete-for-site` action or the “Delete for site” element action, and “Delete for this site” is no longer offered for provisional drafts whose canonical entry only exists in that site.
- Field values submitted for nested entries, Content Block fields, and addresses are now ignored if the user isn’t permitted to see or edit the fields, per their field layout conditions. ([#20391](https://github.com/craftcms/cms/pull/20391))
- Fixed an error that occurred when editing an address within a draft, if the owner element wasn’t saved in the primary site. ([#20413](https://github.com/craftcms/cms/issues/20413))
- United Kingdom administrative areas (counties) now come from `commerceguys/addressing`, and are stored by their ISO codes rather than their names. Existing UK addresses are migrated automatically, and Administrative Area condition rules that reference county names are normalized to the new codes. ([#19488](https://github.com/craftcms/cms/pull/19488))

#### Entries
- Added support for disabling Matrix entries for individual sites. ([#19686](https://github.com/craftcms/cms/pull/19686))
- Added the “Show the Post Date field” and “Show the Expiry Date field” entry type settings. Single and nested entries now have Post Date and Expiry Date fields too, unless their entry type hides them. ([#17675](https://github.com/craftcms/cms/pull/17675))
- Added support for controller actions and named Laravel routes in section and Matrix site settings, via a single “Route To” setting in place of Craft 5’s template setting, which suggests the app’s named routes and controller actions as well as templates. ([#19762](https://github.com/craftcms/cms/pull/19762), [#19942](https://github.com/craftcms/cms/pull/19942))
- Collapsed Matrix blocks are now remembered per site, like their enabled status. ([#20119](https://github.com/craftcms/cms/pull/20119))
- Nested entry cards in revisions now have a violet “modified” bar when the entry was edited or added in that revision, as they already did in drafts.
- “New entry” buttons now only offer the entry types and sections that `CraftCms\Cms\Entry\Events\EntryTypesResolving` listeners leave available for the site, instead of ones that then fail with a 400 error. ([#20322](https://github.com/craftcms/cms/issues/20322))

### Assets
- Assets in more than one site can be compared between sites from the Sites panel, on the Compare screen, where field values can be copied from one site to the other. ([#20384](https://github.com/craftcms/cms/pull/20384))
- Added background uploads in the Assets index, which continue during control panel navigation, with persistent progress, retry, cancellation, and filename-conflict controls.
- Images uploaded from the Assets index that look like copies of images that are already uploaded, even resized or recompressed, now wait within their upload notification, which shows the existing images’ chips and offers to cancel the upload, keep both, or replace the existing image’s file, like filename conflicts. ([#20113](https://github.com/craftcms/cms/pull/20113))
- Added Undo/Redo support and a “Revert to original” button to the image editor. ([#19600](https://github.com/craftcms/cms/pull/19600))
- The image editor now asks for confirmation in a dialog before discarding unsaved changes when it’s closed or reset to the original. ([#20466](https://github.com/craftcms/cms/pull/20466))
- Image thumbnails and previews in the control panel now show a blurred placeholder based on the image’s colors while they load. ([#19750](https://github.com/craftcms/cms/pull/19750))
- Asset previews now have “Download” and “Close” buttons, and text file previews have a “Copy” button. Image previews’ focal point toggle is now a “Focal Point” toggle button beside them, rather than a button laid over the image that only appeared on hover. ([#20229](https://github.com/craftcms/cms/pull/20229))
- Volumes now have a “Propagation Method” setting, which can be set to “Let each asset choose which sites it should be saved to”. New volumes default to it, as do existing volumes on single-site installs, while existing volumes on multi-site installs continue to save assets to all sites. Assets are now initially saved to the site they were uploaded from, and can be deleted for individual sites. ([#20060](https://github.com/craftcms/cms/pull/20060))
- Added the `trashedAssetDisk` config setting. When it’s set, soft-deleting an asset moves its file to that disk, and restoring the asset moves it back. Otherwise, soft-deleting an asset deletes its file, and the asset can’t be restored, unless it was deleted along with its volume. ([#8745](https://github.com/craftcms/cms/discussions/8745), [#20093](https://github.com/craftcms/cms/pull/20093))
- Images now keep the metadata embedded in their files when they’re uploaded, replaced, or indexed, such as their title, description, alt text, creator, copyright notice, keywords, date taken, camera, and location. Uploaded images are titled and given alt text from it, in each site’s language when the file has alt text in several, embedded keywords and descriptions are searchable, and asset edit pages’ Info panels show it along with the image’s type, its main colors, and a map of where it was taken. ([#20103](https://github.com/craftcms/cms/pull/20103))
- Asset indexes can now show “Image Type”, “Colors”, “Creator”, “Credit”, “Copyright”, “Date Taken”, “Camera”, and “Embedded Keywords” columns and card attributes. Asset indexes’ “Location” column and card attribute, which show an asset’s folder, are now “Folder”. ([#20103](https://github.com/craftcms/cms/pull/20103))
- Images uploaded straight to a remote filesystem, such as an S3 bucket, are no longer downloaded to be sampled, and uploads staged on an S3 disk are copied into their volume within S3 when the disks share credentials and an endpoint. ([#20103](https://github.com/craftcms/cms/pull/20103))
- Asset conditions, such as for index filters and Assets fields’ sources, now have an “Orientation” rule, which filters images by whether they’re landscape, portrait, or square. Images whose width and height differ by up to 2% count as square. ([#20114](https://github.com/craftcms/cms/pull/20114))
- Assets fields’ selector modals now list Temporary Uploads after the field’s restricted location, including when it’s a subfolder. ([#20521](https://github.com/craftcms/cms/pull/20521))
- Removed Craft-managed filesystems and their control panel settings. Volumes now reference Laravel filesystem disks configured in `config/filesystems.php`, and each defines whether its assets have public URLs. Existing filesystem references are migrated to matching disks automatically, with an actionable error if a disk isn’t configured, which suggests an equivalent disk for Local, Amazon S3, Google Cloud Storage, Azure Blob Storage, DigitalOcean Spaces, Linode Object Storage, and Cloudflare R2 filesystems. ([#19650](https://github.com/craftcms/cms/pull/19650), [#20471](https://github.com/craftcms/cms/pull/20471))
- Added asset transformers, which are chosen per filesystem disk with an `asset_transformer` key on disks in `config/filesystems.php`, set to a transform driver name such as `craft`, or to an array with a `driver` key and inline settings. Disks without the key use the `craft` transformer, and `scoped` disks without it use the disk they wrap.
- The `craft` asset transformer’s output disk, whether transforms have public URLs, and whether transforms are generated before page load can be set per disk, with `output_disk`, `has_urls`, and `generate_transforms_before_page_load` keys in its `asset_transformer` array. To store transforms below a path, set `output_disk` to a `scoped` disk. Without `output_disk`, transforms are stored at the root of the volume’s disk rather than below the volume’s subpath. Volumes’ “Transform Filesystem” and “Transform Subpath” settings aren’t carried over, so after upgrading from Craft 5, transforms are stored on the volume’s own disk unless its `asset_transformer` sets `output_disk`. Upgrading also clears the transform index, so transforms are generated again as they’re requested. Transform files generated by Craft 5 aren’t reused or deleted.
- Moved the `generateTransformsBeforePageLoad` config setting to the `craft` asset transformer’s `generate_transforms_before_page_load` disk setting.
- Added support for the libvips image driver via the optional `intervention/image-driver-vips` package.
- Added BMP, HEIC, ICO, JPEG 2000, JPEG XL, and TIFF image transform formats, when supported by the active image driver.
- Added the `uploadSessionDisk` config setting, which determines the disk used to stage upload sessions. ([#19650](https://github.com/craftcms/cms/pull/19650))
- Renamed the `tempAssetUploadFs` config setting to `tempAssetUploadDisk`, which now references a Laravel filesystem disk. ([#19650](https://github.com/craftcms/cms/pull/19650))
- Image assets now have [BlurHash](https://blurha.sh) strings, available via `asset.blurhash` in templates. ([#19755](https://github.com/craftcms/cms/pull/19755))
- `<img>` tags returned by `asset.getImg()` now have a blurred placeholder as their background, unless the image has transparent regions. ([#19750](https://github.com/craftcms/cms/pull/19750))
- Added the `blurhash`, `analysis`, and `placeholderDataUrl` fields to assets in GraphQL queries. `analysis` holds what was found in an image, such as its colors, embedded metadata, and type. ([#19740](https://github.com/craftcms/cms/pull/19740), [#19750](https://github.com/craftcms/cms/pull/19750), [#19755](https://github.com/craftcms/cms/pull/19755), [#20103](https://github.com/craftcms/cms/pull/20103))
- Images can now be queried by orientation via the `orientation` asset query param and GraphQL argument, and image assets’ orientations are available via `asset.orientation` in templates and the `orientation` GraphQL field. ([#20114](https://github.com/craftcms/cms/pull/20114))
- Fixed a bug where files uploaded to Assets fields when saving an element, such as from front-end forms, weren’t held to the `maxUploadFileSize` config setting, and were left behind as assets when the element couldn’t be saved because a file wasn’t allowed in the field.
- Users can now save their own assets in their temporary upload folder.
- Uploads to Assets fields with selection conditions are now checked against the asset’s final filename and location, and keep their custom field values once moved to the upload location.

#### Users & Auth
- Users can now connect their accounts to one or more Laravel Socialite providers, which are listed on the login page. ([#19202](https://github.com/craftcms/cms/pull/19202))
- Added the `authGuard` and `authPasswordBroker` config settings, allowing Craft authentication to use a dedicated Laravel guard, provider, and password broker. ([#19598](https://github.com/craftcms/cms/issues/19598))
- The `loginPath` config setting is now `false` by default.
- Added a **My Account → Tokens** screen, where users can create Laravel Passport personal access tokens with the scopes they choose from any of the APIs offered, behind an elevated session, rename them, and revoke them along with the apps they’ve authorized. It’s shown when an API offers personal access token scopes the user may grant, or when the user has authorized an app.
- The **My Account** → **Tokens** screen is now only shown to admins when OAuth signing keys haven’t been set up yet, and explains how to set them up, rather than failing with a server error when a token is created. Requests to create tokens are rejected with a 400 error until the keys are set up. ([#20357](https://github.com/craftcms/cms/issues/20357))
- Fixed a bug where revoking the last token or authorized app on the **My Account** → **Tokens** screen led to a 403 error when the screen was no longer available, such as when GraphQL was disabled. ([#20531](https://github.com/craftcms/cms/issues/20531))
- Fixed a bug where password reset and email verification URLs generated from the console, such as with `users/password-reset-url`, always pointed to the front end, even for users with control panel access. ([#16340](https://github.com/craftcms/cms/issues/16340))

### Conditions
- Added support for nested condition groups. ([#19587](https://github.com/craftcms/cms/pull/19587))

### Fields & Field Layouts
- Added sidebar field layout tabs, whose fields are shown in element edit forms’ details sidebar. ([#20005](https://github.com/craftcms/cms/pull/20005))
- Field layout tabs can now have icons. ([#20005](https://github.com/craftcms/cms/pull/20005))
- Added a new core Markdown field type. ([#18960](https://github.com/craftcms/cms/pull/18960))
- Added a “Selectable {Type} Condition” setting to Link and Markdown fields’ Entry and Asset link types. ([#19622](https://github.com/craftcms/cms/pull/19622))
- Added a “Default Row Values” setting to Table fields. ([#3621](https://github.com/craftcms/cms/issues/3621))
- Table field columns are now configured with cell settings forms rather than JSON option inputs.
- Table fields now have a “Link” column type, with the same settings as Link fields. Link cells return `CraftCms\Cms\Field\Data\LinkData` objects, and Table fields now track the elements they link to. ([#16009](https://github.com/craftcms/cms/discussions/16009), [#19998](https://github.com/craftcms/cms/pull/19998))
- Table field column settings now open in a slideout. ([#19998](https://github.com/craftcms/cms/pull/19998))
- Table fields’ Lightswitch, Checkbox, and Dropdown columns now take values pasted from a spreadsheet, and spreadsheet cells containing line breaks or tabs are pasted into a single cell.
- Table cell validation errors now name the column. ([#19998](https://github.com/craftcms/cms/pull/19998))
- Table columns with invalid settings are now flagged in the Table field’s settings, and link setting validation errors in Link, Markdown, and Table fields now name the setting. ([#19998](https://github.com/craftcms/cms/pull/19998))
- Added support for configuring field layout field instruction positions.
- Field layouts with a card view designer now show it and the content tab designer in “Content” and “Appearance” tabs, with Generated Fields in the Content tab. ([#20001](https://github.com/craftcms/cms/pull/20001)), ([#20003](https://github.com/craftcms/cms/pull/20003))
- Generated fields and entry title formats now show dates in their site’s locale, the way element cards show them, when their template outputs a date directly, such as `{postDate}` or a Date field’s `{startDate}`. Entry types’ UI label formats now show those dates the same way, in the user’s locale. Filters still get the date, so `{startDate|date('Y')}` works as before. Generated fields are now also rendered in their site’s language, like entry title formats. ([#20467](https://github.com/craftcms/cms/pull/20467), [#20526](https://github.com/craftcms/cms/pull/20526), [#20527](https://github.com/craftcms/cms/pull/20527))
- Entry types’ Icon and Color settings are now in their field layout designer’s Appearance tab, above Card Attributes. ([#20001](https://github.com/craftcms/cms/pull/20001))
- Card view designers’ previews now reflect the owner’s color, icon, and name, such as an entry type’s, as they’re edited. ([#20001](https://github.com/craftcms/cms/pull/20001))
- Entry type and user group descriptions, fields’ default instructions, tips, and warnings, and field layout elements’ instructions, tips, and warnings now have Markdown inputs. ([#20001](https://github.com/craftcms/cms/pull/20001))
- Removed the “Show unpermitted entries” setting from Entries, Link, and Markdown fields, in favor of the “Viewable” condition rule in the “Selectable Entries Condition” setting. ([#19611](https://github.com/craftcms/cms/pull/19611), [#19622](https://github.com/craftcms/cms/pull/19622))
- Removed the “Show unpermitted files” and “Allowed File Types” settings from Assets, Link, and Markdown fields, in favor of “Viewable” and “File Type” condition rules in the “Selectable Assets Condition” setting. ([#19611](https://github.com/craftcms/cms/pull/19611), [#19622](https://github.com/craftcms/cms/pull/19622))
- Card view designers’ “Thumbnail Source” setting is now “Thumb Sources”, where several fields can be chosen and ordered. Chips and cards show the thumbnail from the first one that has one. ([#20156](https://github.com/craftcms/cms/discussions/20156), [#20181](https://github.com/craftcms/cms/pull/20181))
- Entry types with an icon can now use it as a thumb source, by choosing “Entry type icon” in their “Thumb Sources” setting. The icon is shown faintly, in the entry type’s color if it has one, and sits beside the card’s content even when “Thumb Style” is set to “Cover”. ([#20208](https://github.com/craftcms/cms/discussions/20208), [#20227](https://github.com/craftcms/cms/pull/20227))
- Custom fields now have “Default Tip” and “Default Warning” settings. ([#19976](https://github.com/craftcms/cms/pull/19976))
- Relational fields now have a “Paste” button when the clipboard holds elements they could relate.
- Copied elements are now put on the system clipboard as their titles, and links to their URLs in apps that take rich text, like copied relational field values. The “Copied” notification now matches copied field values’, with the elements’ chips side by side, and copying elements replaces a copied field value, and the reverse. Pressing <kbd>Ctrl</kbd>/<kbd>Command</kbd> + <kbd>V</kbd> within a relational or nested element field that can take the copied elements pastes them, as long as the clipboard still holds what was copied. ([#20449](https://github.com/craftcms/cms/pull/20449))
- Relational fields now have a “Thumb Size” setting, like element index View menus, with “Small”, “Medium”, and “Large” options for the List and Inline list view modes, plus “XL” and “2XL” for the Thumbs view mode. ([#20257](https://github.com/craftcms/cms/pull/20257))
- Read-only Markdown fields’ values can now be focused, selected, and scrolled, rather than being disabled. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Markdown field layout elements’ content is now translated. ([#20408](https://github.com/craftcms/cms/discussions/20408))

### Mail
- Removed legacy `projectConfig.email` mail settings and mail transport adapter configuration in favor of Laravel's `mail` config and drivers.
- With the Yii adapter installed, email is still sent through the mail transport adapter saved in the project config, including ones provided by plugins such as Mailgun and Postmark, until a Laravel mailer is selected in Settings → Email, set with `MAIL_MAILER`, or made the default in `config/mail.php`. It’s available as the `craft-transport` mailer, and is listed in the Yii2 Loose Ends utility while it’s in use. ([#20502](https://github.com/craftcms/cms/pull/20502))
- With the Yii adapter installed, `Craft::$app->mailer` now sends email from the sender in Settings → Email by default, rather than Laravel’s `mail.from` config. ([#20504](https://github.com/craftcms/cms/pull/20504))

### Accessibility
- Links to other sites now show an external-link icon and tell screen readers that they open in a new window. ([#20306](https://github.com/craftcms/cms/pull/20306))
- Improved the accessibility of the control panel, including element indexes, element edit screens, and the login page. ([#19025](https://github.com/craftcms/cms/pull/19025), [#19520](https://github.com/craftcms/cms/pull/19520), [#19699](https://github.com/craftcms/cms/pull/19699), [#19749](https://github.com/craftcms/cms/pull/19749), [#19785](https://github.com/craftcms/cms/pull/19785))
- Added a “Skip to messages” link, and errors are now announced to screen readers immediately.
- Action menu buttons no longer announce a menu pop-up.
- Menu buttons without text or a label, such as the arrow half of split Save buttons on plugin screens, are now named “More actions” for screen readers. ([#20576](https://github.com/craftcms/cms/pull/20576))
- Error summaries now receive focus when a form fails validation, and each error links to its field, switching tabs if needed. ([#20044](https://github.com/craftcms/cms/issues/20044))
- The current user’s own First Name and Last Name fields, and the Full Name, First Name, Last Name, and Organization fields of their own addresses, now have `autocomplete` tokens, so browsers and password managers can fill them in. ([#20407](https://github.com/craftcms/cms/pull/20407))

### Administration

#### AI
- Added Settings → Extend → Connections, where administrators choose the providers and models that plugins’ AI features use. Providers come from the `ai.providers` config, with keys set through environment variables. AI features stay off until a provider is chosen. ([#20006](https://github.com/craftcms/cms/pull/20006))
- Added the “AI assistant” and “Generate chat titles” AI tasks, and the “Use the AI assistant” user permission. Ask AI is available to users with the permission, once the “AI assistant” task has a provider. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added AI guidance: instructions the AI assistant and MCP clients follow when they work with content. Guidance for every site and for each site is edited in the new “AI Guidance & Skills” utility, and users can add their own on their account’s “AI Assistant” screen. ([#20109](https://github.com/craftcms/cms/pull/20109))
- The AI assistant can now see the image of an asset open in the editor, when its model supports vision. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added AI assistant skills: instructions for kinds of tasks, which are managed in the “AI Guidance & Skills” utility. The assistant follows a skill when a request matches it, or when the user chooses it by typing `/` in the chat. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added command palette actions for creating, editing, and deleting AI skills, for users who can use the AI Guidance & Skills utility. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added image analysis AI tasks: “Generate alt text”, “Generate titles”, “Detect focal points”, “Tag images”, and “Classify images”. Images are analyzed by the tasks that are set up when they’re uploaded or replaced, or when asset indexing finds a new or changed file, filling in only what they’re missing. Alt text that’s missing in some of an image’s sites is written as a translation of the alt text it already has. ([#20103](https://github.com/craftcms/cms/pull/20103))
- Added the “Analyze images” asset action, and an “Analyze images” option to the Asset Indexes utility and `index-assets` commands, which queue images to be analyzed. ([#20103](https://github.com/craftcms/cms/pull/20103))
- Alternative Text fields now have a “Generate alt text” action, which fills in suggested alt text for editors to review before saving. ([#20103](https://github.com/craftcms/cms/pull/20103))
- Assets can now be filtered by what kind of image they are, as found by the “Classify images” AI task, with the “Image Type” asset condition rule. ([#20103](https://github.com/craftcms/cms/pull/20103))

#### MCP
- Added authenticated and public Model Context Protocol (MCP) servers for inspecting and managing Craft sites, content, assets, users, plugins, and project config. Each can be enabled and given its own endpoint in Settings → MCP, and any active user can use the authenticated server. ([#19846](https://github.com/craftcms/cms/pull/19846))
- Added the `mcp:read`, `mcp:write`, and `mcp:admin` OAuth scopes for the authenticated MCP server. Users choose an access level when they authorize an MCP client, and it defaults to read only. ([#20080](https://github.com/craftcms/cms/pull/20080))
- MCP clients that users have authorized are listed on their My Account → Tokens screen, where they can be revoked. ([#20291](https://github.com/craftcms/cms/pull/20291))
- The OAuth authorization page now shows where the user will be redirected, and can no longer be displayed in a frame. ([#20105](https://github.com/craftcms/cms/pull/20105))
- The OAuth authorization page now names the client in its title, and shows the host the user will be redirected to. ([#20296](https://github.com/craftcms/cms/pull/20296))
- Names of dynamically-registered OAuth clients are now limited to 64 characters, with invisible, private-use, and unassigned characters removed, and names that look like “Craft”, “Craft CMS”, the system name, or a site name are rejected. ([#20296](https://github.com/craftcms/cms/pull/20296))
- Dynamic OAuth client registration is now limited to 10 clients per IP address per hour, via the `oauth-registration` rate limiter. ([#20303](https://github.com/craftcms/cms/pull/20303))
- Garbage collection now deletes expired and revoked OAuth authorization codes and tokens, and registered OAuth clients that were revoked or never authorized. ([#20303](https://github.com/craftcms/cms/pull/20303))
- The HTTP MCP servers are discoverable via `/.well-known/ai-catalog.json` and a Server Card at `<endpoint>/server-card`, per [SEP-2127](https://modelcontextprotocol.io/seps/2127-mcp-server-cards). Servers on control panel URLs are never advertised, and the authenticated server is only advertised when public registration is enabled. Discovery requests are subject to the `defaultRateLimit` config setting. ([#20283](https://github.com/craftcms/cms/pull/20283))
- Added the `mcp:serve` command, which serves the authenticated MCP server over stdio as a named user. ([#19846](https://github.com/craftcms/cms/pull/19846))
- Added the `guidance_get`, `skills_list`, and `skills_get` MCP tools, which return the AI guidance and skills. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added the `guidance_update`, `skills_create`, `skills_update`, and `skills_delete` MCP tools, which save the AI guidance for the sites the user can edit and manage skills, for users who can use the AI Guidance & Skills utility. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added the `guidance_update_personal` MCP tool, which saves the user’s own AI guidance. ([#20109](https://github.com/craftcms/cms/pull/20109))
- The MCP server’s `elements_field_schema` tool now says that Markdown fields take Markdown, rather than HTML. ([#20109](https://github.com/craftcms/cms/pull/20109))
- The `elements_*` MCP tools no longer list draft, revision, or structure criteria and attributes for element types that don’t support them, such as structure params for assets and users. ([#20254](https://github.com/craftcms/cms/pull/20254))
- MCP tools that set Matrix field values now add new entries after the existing ones when `sortOrder` is omitted, and reject a `sortOrder` that doesn’t list every new entry. ([#20292](https://github.com/craftcms/cms/pull/20292))
- MCP tools now accept times of day for Time fields within nested entries, and reject times they can’t parse. ([#20319](https://github.com/craftcms/cms/issues/20319))
- MCP tool input schemas now declare the items of `relatedTo` and `notRelatedTo` element query criteria, so strict MCP clients such as VS Code accept the `search_query` tool. ([#20329](https://github.com/craftcms/cms/issues/20329))
- The MCP server’s configuration tools can now manage control panel navigations, via the `cp-navigations` configuration type, which reads and writes each navigation as the tree the navigation builder edits. ([#20247](https://github.com/craftcms/cms/pull/20247))
- Added the `user_permissions_user_update` and `user_permissions_group_update` MCP tools, which add and remove specific permissions without resending complete lists. ([#20437](https://github.com/craftcms/cms/pull/20437))
- The `configuration_get`, `configuration_list`, `configuration_create`, and `configuration_update` MCP tools now return each record’s revision, and `configuration_update` and `configuration_delete` accept it as `expectedRevision`, failing without changing anything if the record has changed since it was read. Without `expectedRevision`, they can still overwrite changes made since the read. ([#20438](https://github.com/craftcms/cms/pull/20438))
- The `assets_create` and `assets_replace` MCP tools accept base64-encoded file data and local file paths (stdio server only, limited to project directories where a local volume could be located), in addition to download URLs. Download URLs don’t require a `file_id`, and follow up to 3 redirects, each validated against SSRF.
- The `assets_create` and `assets_upload_prepare` MCP tools can upload files to an Assets field’s default upload location, via their `fieldId` and `elementId` arguments.
- The `assets_upload_prepare` MCP tool is now available over stdio. Its uploads go to action URLs on `APP_URL`, authorized by a token returned for each upload, so stdio clients can upload files the server can’t read, such as files on the host of a container it runs in. ([#20493](https://github.com/craftcms/cms/pull/20493))
- The `configuration_update` MCP tool accepts field settings in the form that `configuration_get` returns them, such as Matrix fields’ entry types. ([#20406](https://github.com/craftcms/cms/issues/20406))
- MCP tools now return CKEditor field values, rather than empty arrays. Fields can implement `CraftCms\Cms\Field\Contracts\McpOutputFieldInterface` to control how their values are returned by MCP tools.
- MCP clients can now sign in when the control panel has its own domain and no `cpTrigger`. ([#20353](https://github.com/craftcms/cms/issues/20353))
- MCP `fields` arguments accept dot paths, such as `blocks.innerBlocks`, which include nested fields of nested elements as `{type, id, status}` summaries. ([#20415](https://github.com/craftcms/cms/pull/20415))
- MCP tools return users’ addresses when `addresses` is included in `fields`. ([#20415](https://github.com/craftcms/cms/pull/20415))
- The `elements_list`, `drafts_list`, `revisions_list`, `search_query`, and `craft_query` MCP tools return all non-nested custom fields when `fields` is `null`. ([#20463](https://github.com/craftcms/cms/pull/20463))
- The `asset_folders_list` MCP tool accepts `null` for `criteria.parentId`, which lists volumes’ root folders. ([#20464](https://github.com/craftcms/cms/pull/20464))
- The authenticated MCP server returns an OAuth challenge to requests without an access token when OAuth signing keys haven’t been set up, so MCP clients can tell that it requires signing in, and Settings → MCP explains how to set up the keys. ([#20455](https://github.com/craftcms/cms/pull/20455))
- Updated `mcp/sdk` to 0.9. MCP tools that declare an `outputSchema` now return an error if their structured content doesn’t match it.

#### General
- Replaced Craft’s system status with Laravel maintenance mode, including an admin-only Maintenance Mode control in General Settings.
- Added support for Markdown-based custom Dashboard widgets in the application's `resources/widgets/` directory. ([#19319](https://github.com/craftcms/cms/pull/19319))
- Added support for SQLite databases, including backups and restores. ([#18803](https://github.com/craftcms/cms/pull/18803), [#19149](https://github.com/craftcms/cms/pull/19149))
- Added support for configuring the system time zone during installation. ([#18794](https://github.com/craftcms/cms/pull/18794))
- Added the Yii2 Loose Ends utility, which the Yii adapter registers. It lists what in the project still depends on the adapter, including configuration, content, project code that has run the adapter’s compatibility features, and plugins and packages that require or suggest it, along with any updates that no longer need it. Items can be fixed in place, updated, or copied as a prompt for an AI agent, and once nothing is left, the utility lists the steps to uninstall the adapter. ([#20501](https://github.com/craftcms/cms/pull/20501))
- Added the `autoEagerLoadElements` config setting (`true` by default), which determines whether element queries should be automatically lazy eager-loaded. ([#19637](https://github.com/craftcms/cms/pull/19637))
- Added the `compiledTemplatesPath` config setting. ([#18861](https://github.com/craftcms/cms/pull/18861))
- Added the `defaultRateLimit` and `defaultRateLimitDuration` config settings, which configure the rate limits for login, password reset, and two-step verification requests. ([#20054](https://github.com/craftcms/cms/pull/20054))
- Environment variable and alias settings fields now show suggestions after typing `$` or `@`.
- Terminal commands shown in the control panel and console output for the current environment now use the local development environment’s wrappers: `ddev craft` and `ddev composer` in DDEV, and `valet php craft` and `valet composer` for Laravel Valet sites isolated to a PHP version. This includes the Plugin Store’s installation instructions, which no longer have separate “Shell” and “DDEV” tabs, and the OAuth signing key instructions on the **Settings** → **MCP** and **My Account** → **Tokens** screens. ([#20492](https://github.com/craftcms/cms/pull/20492))
- The “Assets” settings nav item is now listed under “Content”, and “Globals”, “Categories”, and “Tags” are now listed under a new “Deprecated” heading, if those concepts are supported for the project. ([#19670](https://github.com/craftcms/cms/pull/19670))
- The System Messages utility now shows each message in a card, and edits messages in a slideout with a Markdown editor. Typing `{{` in a message’s subject or body suggests the Twig variables it can use. ([#19946](https://github.com/craftcms/cms/pull/19946))
- Removed the `isSystemLive` config setting. Laravel maintenance mode should be used instead. With the Yii adapter installed, the deprecated `craft:on` and `craft:off` commands still work, and run `up` and `down`.
- Removed the `allowedGraphqlOrigins`, `disableGraphqlTransformDirective`, `enableBasicHttpAuth`, `enableTwigSandbox`, `omitScriptNameInUrls`, `pathParam`, `permissionsPolicyHeader`, `previewIframeResizerOptions`, `purgeStaleUserSessionDuration`, `requireMatchingUserAgentForSession`, `requireUserAgentAndIpForSession`, `useFileLocks`, `useIframeResizer`, and `usePathInfo` config settings, which no longer have any effect.
- Craft 5 config settings that were deprecated or removed are still accepted when the Yii adapter is installed, including from array-based general configs and environment variables, and are listed in the Yii2 Loose Ends utility when they’re set.

### Development

#### Routing & URLs
- Logging out now requires a CSRF-protected POST request. ([#19252](https://github.com/craftcms/cms/pull/19252))
- Base site URLs, including `url('')`, `siteUrl('')`, and homepage URLs, now respect the `addTrailingSlashesToUrls` config setting, so they no longer end with a trailing slash by default. The `siteUrl` Twig variable still always ends with a trailing slash. ([#19723](https://github.com/craftcms/cms/pull/19723))
- Updated paginated requests to resolve the current page from the configured `pageTrigger` query parameter rather than path-style pagination segments.
- Craft no longer supports routes defined in a `routes.php` config file. Register routes using [Laravel's routing](https://laravel.com/docs/12.x/routing) instead. With the Yii adapter installed, site routes in `config/craft/routes.php` still work, but are deprecated.
- Routes outside the `craft` middleware group can now use `Route::allowDuringMaintenance()` to stay reachable during maintenance mode. ([#20095](https://github.com/craftcms/cms/pull/20095))
- Requests to Craft’s site routes no longer start a session or send `laravel_session` and `XSRF-TOKEN` cookies for visitors without one, unless something writes to the session or puts its CSRF token in the response. Responses that don't need a session can then be stored by shared caches, such as CDNs. Requests that arrive with a session cookie are unaffected. For visitors without a session, `back()` and `url()->previous()` rely on the `Referer` header, so sites should send a `Referrer-Policy` such as `same-origin` or `strict-origin-when-cross-origin` (the browser default), not `no-referrer`.
- Added `Route::withLazySession()`, which gives any route, such as a plugin’s or the host app’s own, the same lazy session as Craft’s site routes. Middleware that reads the session must come after `StartSession` in the middleware priority list, as lazy routes run their session middleware at that position rather than at its place in the `web` group. A `StartSession` subclass in the `web` group is still used.

#### Templates
- It’s now possible to load Blade views within Twig templates. ([#19148](https://github.com/craftcms/cms/pull/19148))
- Craft now registers several Blade directives, bringing near feature parity with Twig templating. ([#19148](https://github.com/craftcms/cms/pull/19148))
- Improved Twig attribute access on Eloquent models to resolve missing and null attributes, casts, accessors, and relations through Eloquent property access, while preserving explicit method calls. ([#20165](https://github.com/craftcms/cms/pull/20165))
- Reference tags now support fallback values when no attribute is specified. ([#17688](https://github.com/craftcms/cms/pull/17688))
- Added the `craftCommand()` Twig function, which returns a Craft console command as it should be run for the current environment, such as `ddev craft`. ([#20492](https://github.com/craftcms/cms/pull/20492))
- Elements no longer include custom field values when iterated over. ([#19004](https://github.com/craftcms/cms/issues/19004))
- Element queries’ `orderBy()`, `select()`, and `groupBy()` now quote strings as column names, except `rand()` and `random()`, which use the database’s random function on MySQL, PostgreSQL, and SQLite alike. Any other SQL expression must be passed with `expression()` in Twig or `DB::raw()` in PHP; strings containing `(` throw an exception explaining this. ([#20190](https://github.com/craftcms/cms/pull/20190))
- Element save requests no longer enable the element when no status is posted. Craft 5 resolved the status as `enabled ?? (setEnabled ? true : null)`, so a POST carrying none of `enabled`, `setEnabled`, or `enabledForSite` force-enabled the element, and posting `setEnabled=0` was how a request opted out of that. A posted status now decides on its own, and a save that doesn’t carry one leaves the element’s status untouched — which is what lets partial/delta saves keep a disabled element disabled. The `setEnabled` param has nothing left to suppress and is ignored.
- Updated Twig `{% paginate %}` queries to use Laravel paginators and generate query-string pagination URLs based on the `pageTrigger` general config setting.
- Added the `|hexdec` Twig filter, which converts a hexadecimal string to a decimal number. It replaces the Hexdec plugin, which can be uninstalled.
- Added the `|anchors` Twig filter and `@anchors` GraphQL directive, which add linkable anchors to HTML headings, and the `anchors` config setting. They replace the Anchors plugin, which keeps working with the Yii adapter installed. To switch to core, uninstall the plugin, then remove its `craftcms/anchors` package. With the Yii adapter installed, the plugin’s `config/craft/anchors.php` file and `craft\anchors\Plugin::getInstance()->parser` API keep working afterward, but are deprecated.
- Added `|sanitize` Twig filter for sanitizing HTML with `CraftCms\Cms\Support\Facades\HtmlSanitizers`.
- Renamed the `|money` Twig filter’s `formatLocale` argument to `locale`.
- Added the `{% render %}` Twig tag. `{% render %}` tags and `render()` methods are allowed within the Twig sandbox. ([#19988](https://github.com/craftcms/cms/pull/19988))
- Dates can now be output and passed to filters such as `|date` within the Twig sandbox.
- Templates can now choose white or black text for legibility over an image or one of its edges, with `asset.analysis.colors.textColor()`, which also gives the text’s contrast ratio. ([#20103](https://github.com/craftcms/cms/pull/20103))

#### GraphQL
- GraphQL schemas can now include read-only components for sites, sections, entry types, volumes, and user groups, which add `site` fields to elements, `volume` fields to assets, and `groups` fields to users. ([#20055](https://github.com/craftcms/cms/pull/20055))
- Added the `hasUrls` field to volumes in GraphQL queries.
- The GraphQL API now accepts Passport access tokens with the `graphql:read` or `graphql:write` scope, from personal access tokens created on My Account → Tokens or OAuth clients that users authorize. Requests made with them can query and change only the content that the token’s user has permission to access, and `graphql:read` tokens can’t run mutations. ([#20231](https://github.com/craftcms/cms/pull/20231))
- OAuth clients can discover and register for the GraphQL API on their own, and users choose “Read only” or “Read and write” access when they authorize one. ([#20231](https://github.com/craftcms/cms/pull/20231))
- Added the `currentUser` GraphQL query, which returns the user that authenticated the request with an access token. ([#20231](https://github.com/craftcms/cms/pull/20231))
- The `level` GraphQL argument is now a `[QueryArgument]`, so it accepts the same values as the `level` element query param, such as `">= 2"` or `[1, 2]`. Queries that pass it from an `Int` variable must declare the variable as `[QueryArgument]`. ([#20209](https://github.com/craftcms/cms/pull/20209))
- Address queries in GraphQL now accept the `addressLine1`, `addressLine2`, `addressLine3`, `dependentLocality`, `field`, `fieldId`, `firstName`, `fullName`, `lastName`, `locality`, `organization`, `organizationTaxId`, `postalCode`, `primaryOwnerId`, and `sortingCode` arguments, like the matching address query params. ([#20251](https://github.com/craftcms/cms/pull/20251))
- Added the `canonicalId`, `canonicalUid`, `draftId`, `draftName`, `draftNotes`, `fieldId`, `isDraft`, `isUnpublishedDraft`, `ownerId`, and `sortOrder` fields to addresses, and the `sortOrder` field to content blocks, in GraphQL queries. ([#20251](https://github.com/craftcms/cms/pull/20251))
- Element query argument descriptions in GraphQL, and the `elements_*` MCP tools’ query criteria descriptions, now name the element type, such as “the entries’ statuses”, rather than referring to “elements”. ([#20250](https://github.com/craftcms/cms/pull/20250))
- GraphQL mutations now return an error when new Matrix entries aren’t listed in `sortOrder`, rather than ignoring them, and each Matrix entry input can only specify one entry type. ([#19965](https://github.com/craftcms/cms/pull/19965))
- Authenticated GraphQL requests now respect field layout conditions. Fields that are hidden from the user are excluded from the schema, or resolve to `null` when their conditions are element-specific. Fields the user can’t edit are excluded from mutation arguments, or result in an error when set if their conditions are element-specific. ([#20391](https://github.com/craftcms/cms/pull/20391))
- OAuth discovery metadata for the GraphQL API no longer includes the request’s site token.

#### Debugging
- Removed support for the Debug Toolbar. [Laravel Debugbar](https://laraveldebugbar.com) can be used instead. ([#18812](https://github.com/craftcms/cms/pull/18812))
- Added “Elements” and “Deprecations” panels to Laravel Debugbar. ([#18897](https://github.com/craftcms/cms/pull/18897))

#### Migrations
- Craft and Yii's migrations have been removed in favor of [Laravel migrations](https://laravel.com/docs/12.x/migrations).
- The `php craft fields:merge` and `php craft entry-types:merge` commands will now generate Laravel migrations.
- Added `CraftCms\Cms\Database\Migration::archiveTableIfExists()`, the native equivalent of `craft\db\Migration::archiveTableIfExists()`. It also renames the archived table’s indexes and PostgreSQL sequence, and drops its foreign keys on MySQL, so install migrations can create the table again. Archived names are kept within the database’s identifier length limit, including the table prefix.
- `craft\db\Migration::archiveTableIfExists()` no longer truncates archived table names to 10 characters, such as `webhoo_old` instead of `webhookgroups_old`.

#### Deprecations
- Deprecated support for categories, global sets, and tags. ([#18009](https://github.com/craftcms/cms/pull/18009))
- Deprecated the `elevatedSessionDuration` general config setting. The `auth.password_timeout` config value should be used instead. To disable password confirmation (elevated sessions), you now set this value to `-1` instead of `0`.
  - Elevated sessions now work through [Laravel's password confirmation](https://laravel.com/docs/12.x/authentication#password-confirmation) system.
- Deprecated the `errorTemplatePrefix` general config setting. Error templates now go in an `errors/` folder within the site templates, such as `errors/404.twig`, `errors/_404.twig`, or `errors/404.blade.php`, with `errors/offline` and `errors/error` as fallbacks, and a site’s own template folder takes precedence, such as `resources/views/siteHandle/errors/404.twig`. ([#20448](https://github.com/craftcms/cms/pull/20448))
- Deprecated the `testToEmailAddress` general config setting. `Illuminate\Support\Facades\Mail::alwaysTo()` should be used instead.
- Deprecated the `blowfishHashCost` general config setting in favor of Laravel's `hashing.bcrypt.rounds` config or the `BCRYPT_ROUNDS` environment variable.
- Deprecated the `csrfTokenName`, `enableCsrfCookie`, and `enableCsrfProtection` general config settings. ([#18806](https://github.com/craftcms/cms/pull/18806))
- Deprecated the `defaultCookieDomain`, `phpSessionName`, `sameSiteCookieValue`, `useSecureCookies`, and `userSessionDuration` general config settings. Laravel’s `session` config should be used instead.
- Deprecated the `rememberedUserSessionDuration` and `verificationCodeDuration` general config settings. Laravel’s `auth.guards.craft.remember` and `auth.passwords.craft.expire` config values should be used instead.
- Deprecated the `secureHeaders`, `secureProtocolHeaders`, and `trustedHosts` general config settings. [Laravel’s trusted proxies](https://laravel.com/docs/13.x/requests#configuring-trusted-proxies) should be configured instead.
- Deprecated the `devMode` and `securityKey` general config settings. Laravel’s `app.debug` and `app.key` config values should be used instead.
- Deprecated `craft.app.config.general` in Twig. `app.config.craft.general` should be used instead.
- Deprecated `craft.app.userPermissions`. `craft.userPermissions` should be used instead.
- Deprecated `asset.setTransform()`. `asset.transform()` should be used instead. With the Yii adapter installed, `setTransform()` still works on assets returned by Assets fields and asset queries, but the transform only applies to the asset’s URL, not its width, height, or `getImg()` output. ([#20191](https://github.com/craftcms/cms/pull/20191))

### System
- The database table prefix is now set with the `DB_PREFIX` environment variable. When `craftcms/yii2-adapter` is installed, Craft 5’s `CRAFT_DB_TABLE_PREFIX` and `DB_TABLE_PREFIX` environment variables are still applied, with a trailing underscore. ([#20192](https://github.com/craftcms/cms/pull/20192))
- Replaced `pixelandtonic/imagine` with `intervention/image` for image manipulation.
- Image assets now store color data sampled from their file when it’s uploaded, replaced, or indexed, including the image’s dominant color, a grid of the average colors of its regions, its main colors and how much of the image each covers, and how light its regions are. Control panel uploads sample it in the browser. ([#19740](https://github.com/craftcms/cms/pull/19740), [#19750](https://github.com/craftcms/cms/pull/19750), [#20103](https://github.com/craftcms/cms/pull/20103))
- Control panel resources are now provided by a `craftcms/cms-assets` package. ([#19162](https://github.com/craftcms/cms/pull/19162))
- Login attempts are now rate limited.
- Two-factor authentication recovery codes are now encrypted at rest. ([#19252](https://github.com/craftcms/cms/pull/19252))
- MySQL database backups and restores now carry over SSL/TLS settings from the system’s MySQL option files, if the database connection doesn’t have any `PDO::MYSQL_ATTR_SSL_*` attributes set, and respect the `PDO::MYSQL_ATTR_SSL_CAPATH` and `PDO::MYSQL_ATTR_SSL_CIPHER` attributes. ([#19366](https://github.com/craftcms/cms/pull/19366))
- Fixed a bug where multi-instance fields’ search keywords were indexed per field rather than per instance, so searching by one instance’s handle could match other instances’ values. ([#13991](https://github.com/craftcms/cms/pull/13991))
- Garbage collection now always re-enables foreign key checks, even if it doesn’t finish. ([#20386](https://github.com/craftcms/cms/issues/20386))
- Fixed a bug where the PostgreSQL password could be included in the error message when a database backup or restore command failed. ([#20503](https://github.com/craftcms/cms/issues/20503))
- Fixed a bug where a failed project config YAML write left the `config/project/` folder empty. Existing files are now only replaced as new ones are written, and the error now includes its underlying cause. ([#20519](https://github.com/craftcms/cms/issues/20519))

### Extensibility

#### Plugins
- Added `CraftCms\Cms\Utility\Utility::contentMaxWidth()`, which utilities can override to cap their page’s content at the control panel’s readable width and center it, as the System Messages and Yii2 Loose Ends utilities now do.
- Any element type’s elements can be shown on the Compare screen, by linking to the `craft.cp.elements.compare` route. Each side gets a site menu when the element type is localized and a version menu when it supports drafts or revisions, listing only the sites and versions the user can view; with neither, it shows the element’s UI label. Each side can be edited when the user can save it. Two separate elements can be compared by linking to the `craft.cp.elements.compare-elements` route, and element indexes have a “Compare” action for them. ([#20384](https://github.com/craftcms/cms/pull/20384), [#20474](https://github.com/craftcms/cms/pull/20474))
- Added the `appearance` property to `craft-radio-group`, and `CraftCms\Cms\Cp\Components\RadioGroup::appearance()`. `buttons` and `button-group` draw its radios as separate or joined buttons, and `cards` and `card-group` as separate or joined cards, with each radio’s icon drawn large above its label. Added the `icon` slot to `craft-radio`, shown before its label. Options wrap when they don’t fit in one row, and a joined group comes apart as it wraps. `Choice` options and `CraftCms\Cms\Cp\Components\Radio` with a `thumbnail` use this automatically. A thumbnail can be inline `svg` markup colored with the `--c-illustration-*` tokens, so it follows the theme and its outlines turn blue when selected; `CraftCms\Cms\Cp\Cp::illustration()` inlines one from `resources/public`. ([#20233](https://github.com/craftcms/cms/pull/20233), [#20285](https://github.com/craftcms/cms/pull/20285))
- Plugins can add asset transform drivers with `CraftCms\Cms\Asset\AssetTransformers::extend()`, which disks can then select with their `asset_transformer` key. Drivers implement `CraftCms\Cms\Asset\Contracts\AssetTransformDriver` and receive the disk’s inline settings in `$request->transformer->settings`. See `docs/asset-transformers.md`.
- Added `CraftCms\Cms\Element\Contracts\ElementActionInterface::supportsQueue()`, which determines whether an element action can be performed on more than `CraftCms\Cms\Element\ElementActions::SYNC_LIMIT` elements from a queue job. `CraftCms\Cms\Element\Actions\ElementAction` returns `true` unless the action is a download. ([#20262](https://github.com/craftcms/cms/pull/20262))
- Added the `craft:ui-value-change` DOM event and `Cp.$ui.active()` for plugins to observe canonical values from Craft 6 UI-rendered fields. ([#19920](https://github.com/craftcms/cms/discussions/19920))
- Added `CraftCms\Cms\Ui\Controls\Control::valueScope()`, and `Cp.$ui.registerValueAcceptor()` and `Cp.$ui.registerValuePreview()`, which let UI controls limit which copied field values they take, and draw the previews of values copied from them. ([#20449](https://github.com/craftcms/cms/pull/20449))
- Links to control panel pages in plugins’ server-rendered HTML now open with Inertia. Pages that aren’t Inertia pages still load in full, after an Inertia request. Links to files or other responses that aren’t HTML need `download` or `data-inertia="false"`, on the link or an element around it, as Inertia can’t open them. ([#20118](https://github.com/craftcms/cms/pull/20118))
- Plugins should no longer define `extra.laravel.providers` in `composer.json`. ([#19263](https://github.com/craftcms/cms/pull/19263))
- Added support for defining standard plugin settings pages with the control panel UI system, via `CraftCms\Cms\Plugin\Plugin::settingsUi()`. ([#19439](https://github.com/craftcms/cms/pull/19439))
- Added support for plugins to register Laravel scheduled tasks that run via `php artisan schedule:run`.
- Added support for custom publishing workflow stage types. ([#19667](https://github.com/craftcms/cms/pull/19667))
- Plugins can register their element types, field types, link types, widgets, utilities, GraphQL types, queries, mutations, and directives, and site template roots, via `CraftCms\Cms\Plugin\Plugin` properties such as `$elementTypes` and `$fieldTypes`, or with the `register()` methods of registries such as `CraftCms\Cms\Field\FieldTypes`. ([#19270](https://github.com/craftcms/cms/pull/19270), [#19307](https://github.com/craftcms/cms/pull/19307))
- Plugin settings are now persisted based on the settings model’s public properties, via `CraftCms\Cms\Plugin\PluginSettings::configData()`. Settings stored in private properties with getter and setter methods must be redeclared as public properties, or included by overriding `configData()`.
- Plugins’ control panel nav items can now be shown as groups, by calling `group(true)` on the item returned by `getCpNavItem()` and passing its items to `subnav()`. ([#19903](https://github.com/craftcms/cms/pull/19903))
- Plugin bundles can now import the control panel’s components and composables from the `@craftcms/cp` import-map module, including `ElementIndexPage`, `ElementEditor`, `AdminTable`, and `useCraftTable`. ([#19912](https://github.com/craftcms/cms/issues/19912))
- Added `HtmlFragmentRenderer`, `MetadataDetails`, `ScreenPanel`, `ActivityTimeline`, `ElementActionMenu`, `openUiModal()`, and `useInertiaUiRenderer()` to the `@craftcms/cp` import-map module, for plugin pages that build their own screens. `ScreenPanel`’s default slot now receives an `active` prop, which is true while its panel is open. ([#20570](https://github.com/craftcms/cms/pull/20570))
- Added `CraftCms\Cms\Element\Contracts\ElementInterface::supportsSourceBadgeCounts()`, `sourceSupportsBadgeCount()`, and `sourceBadgeCount()`, and the `defaultBadgeCount` source key, for element types whose sources can show a count of their elements.
- Added `CraftCms\Cms\Cp\Data\ActionItem::$badgeLabel`. Element sources’ `badgeLabel` keys are now passed to screen readers in the control panel nav.
- `<craft-badge-indicator>` now has a `max` property, which sets the largest count shown before it’s shortened to “99+”. Set it to `Infinity` to show the whole count. Counts are now formatted for the page’s language.
- Added the `thumbSize` config option to `CraftCms\Cms\Cp\Html\ElementHtml::chipHtml()` and `elementChipHtml()`, which sizes a chip’s thumbnail independently of the chip (`sm`, `md`, `lg`, `xl`, or `2xl`), and a `medium` chip size (`ElementHtml::CHIP_SIZE_MEDIUM`). Chips without a `size` take the one that suits their thumbnail. ([#20083](https://github.com/craftcms/cms/discussions/20083), [#20124](https://github.com/craftcms/cms/pull/20124))
- Plugins can now make their element types available through the `elements_*` MCP tools.
- Added `CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam`, which element query setters can use to describe their params. Described params are included in the `elements_*` MCP tools’ query criteria, and GraphQL argument classes can build arguments from them with `CraftCms\Cms\Gql\Arguments\Arguments::queryParamArguments()`. Element argument classes that override `CraftCms\Cms\Gql\Arguments\ElementArguments::elementType()` get arguments for their element type’s query params automatically, unless `CraftCms\Cms\Gql\Attributes\Gql` excludes them. ([#20209](https://github.com/craftcms/cms/pull/20209), [#20255](https://github.com/craftcms/cms/pull/20255))
- Added `CraftCms\Cms\Element\Attributes\ElementProperty`, which element properties, setters, and getters can use to describe the values they accept and return. The `elements_*` MCP tools’ create and update attributes, GraphQL mutation arguments, and GraphQL element interface fields are built from them, and element mutation argument classes that override `CraftCms\Cms\Gql\Arguments\ElementMutationArguments::elementType()` get arguments for their element type’s writable properties automatically, unless `CraftCms\Cms\Gql\Attributes\Gql` excludes them. ([#20216](https://github.com/craftcms/cms/pull/20216), [#20218](https://github.com/craftcms/cms/pull/20218), [#20255](https://github.com/craftcms/cms/pull/20255))
- Added `CraftCms\Cms\Gql\Attributes\Gql`, which controls how GraphQL exposes element query params and element properties. Params become query arguments, readable properties become element interface fields, and writable properties become mutation arguments, with no list to update, unless `#[Gql(exclude: true)]` keeps them out. A gate closure decides which element types and schemas get each one. Element interface classes that override `CraftCms\Cms\Gql\Interfaces\Element::elementType()` get fields for their element type’s readable properties automatically. ([#20255](https://github.com/craftcms/cms/pull/20255))
- Element types whose `hasRevisions()` method returns `true` now get revisions when they’re saved, like entries. They can override `CraftCms\Cms\Element\Concerns\Revisionable::initialRevisionCreatorId()` to choose who an element’s first revision is credited to. ([#20577](https://github.com/craftcms/cms/pull/20577))
- Added `CraftCms\Cms\Element\Contracts\ElementInterface::supportsRevisions()` and `hasStructures()`, and `CraftCms\Cms\Element\Enums\ElementCapability`. Element properties and query params can require a capability with `requires:`, so GraphQL and the `elements_*` MCP tools only expose them for element types that have drafts, revisions, or structures. Both return `false` by default, like `hasDrafts()`, so element types that support revisions or structures should override them. ([#20254](https://github.com/craftcms/cms/pull/20254), [#20255](https://github.com/craftcms/cms/pull/20255))
- Added `CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam::forElementType()`. `CraftCms\Cms\Element\Attributes\ElementProperty::readable()` now leaves out properties that require a capability the element type lacks. ([#20254](https://github.com/craftcms/cms/pull/20254))
- GraphQL element argument classes no longer have `getDraftArguments()`, `getRevisionArguments()`, or `getStatusArguments()` methods. Draft, revision, status, and structure arguments now depend on the element type that `elementType()` returns and on the schema. Legacy argument classes that extend `craft\gql\base\ElementArguments` or `craft\gql\base\StructureElementArguments` keep their Craft 5 behavior. ([#20255](https://github.com/craftcms/cms/pull/20255))
- Added `CraftCms\Cms\Mcp\Attributes\Mcp`, which controls whether the `elements_*` MCP tools accept an element property when creating or updating elements, and adds guidance to the description of an element property or query param. Writable properties that an element type declares are accepted automatically. ([#20255](https://github.com/craftcms/cms/pull/20255))
- Plugins can offer Passport scopes for personal access tokens on the Tokens screen by registering a `CraftCms\Cms\Auth\PersonalAccessTokens\ScopeGroup` with `CraftCms\Cms\Auth\PersonalAccessTokens\PersonalAccessTokens::registerScopeGroup()`. Registered scopes are added to `Passport::tokensCan()`.
- Plugins can offer their APIs to OAuth clients, with discovery metadata, dynamic client registration, and access levels that users choose when they authorize a client, by registering a `CraftCms\Cms\Auth\OAuthServer\OAuthResource` with `CraftCms\Cms\Auth\OAuthServer\OAuthResources`. ([#20231](https://github.com/craftcms/cms/pull/20231))
- GraphQL schema components can support requests made with access tokens via an `authenticated` key on their config, set to `true` or a closure that’s passed the user and returns whether the component is available to them. ([#20231](https://github.com/craftcms/cms/pull/20231))
- Action menu items added via `craft\base\Element::EVENT_DEFINE_ACTION_MENU_ITEMS`, or by plugin element types’ `safeActionMenuItems()` and `destructiveActionMenuItems()` overrides, are only shown in the Inertia element editor and element chips if they define a `url` or `action`. ([#19783](https://github.com/craftcms/cms/pull/19783))
- Plugins can no longer register custom Craft filesystem types. Filesystem types registered through `craft\base\Fs` remain supported for legacy plugins via the Yii adapter. ([#19650](https://github.com/craftcms/cms/pull/19650))
- The `list-flip`, `list-tree-flip`, `share-flip`, `sidebar-nav-flip`, and `sidebar-nav-flip-light` icons are now drawn by mirroring the `list`, `list-tree`, `share`, `sidebar-nav`, and `sidebar-nav-light` icons, so paths to them, such as the deprecated `@appicons/listrtl.svg` alias, no longer point to a file. They still show when referenced by name. ([#20520](https://github.com/craftcms/cms/pull/20520))
- `Garnish.uiLayerManager.registerShortcut()` now accepts `description` and `group` keys on its shortcut definition, which list the shortcut in the command palette’s “Keyboard shortcuts” view. ([#20263](https://github.com/craftcms/cms/pull/20263))

##### Added
- The base `CraftCms\Cms\Plugin\Plugin` class is now a [Laravel ServiceProvider](https://laravel.com/docs/12.x/providers) which provides a new way to register components for your plugins.

##### Deprecations
- Deprecated `craft\base\PluginInterface`. `CraftCms\Cms\Plugin\Contracts\PluginInterface` should be used instead.
- Deprecated `craft\base\PluginTrait`.
- Deprecated `craft\base\Plugin`. `CraftCms\Cms\Plugin\Plugin` should be used instead.
- Deprecated `craft\base\Plugin::getVersion()` and `setVersion()`. The `$version` property should be used instead, since Craft 6 plugins don’t have these methods. ([#19850](https://github.com/craftcms/cms/pull/19850))
- Deprecated `craft\errors\InvalidLicenseKeyException`. `CraftCms\Cms\Plugin\Exceptions\InvalidLicenseKeyException` should be used instead.
- Deprecated `craft\errors\InvalidPluginException`. `CraftCms\Cms\Plugin\Exceptions\InvalidPluginException` should be used instead.
- Deprecated `craft\errors\InvalidSubpathException`. `CraftCms\Cms\Filesystem\Exceptions\InvalidSubpathException` should be used instead.
- Deprecated `craft\services\Plugins`. `CraftCms\Cms\Plugin\Plugins` should be used instead.

##### Controllers
- Removed `craft\controllers\PluginsController`. Use `CraftCms\Cms\Http\Controllers\PluginsController` instead.

##### Commands
- Removed `craft\console\controllers\PluginController` in favor of:
  - `CraftCms\Cms\Plugin\Commands\DisableCommand` -> `php craft plugin:disable`
  - `CraftCms\Cms\Plugin\Commands\EnableCommand` -> `php craft plugin:enable`
  - `CraftCms\Cms\Plugin\Commands\InstallCommand` -> `php craft plugin:install`
  - `CraftCms\Cms\Plugin\Commands\UninstallCommand` -> `php craft plugin:uninstall`
  - `CraftCms\Cms\Plugin\Commands\ListCommand` -> `php craft plugin:list`

##### Events
- Deprecated `craft\events\PluginEvent` in favor of the following new events:
  - `craft\base\Plugin::EVENT_BEFORE_SAVE_SETTINGS` => `CraftCms\Cms\Component\Events\ComponentEvent`
  - `craft\base\Plugin::EVENT_AFTER_SAVE_SETTINGS` => `CraftCms\Cms\Component\Events\ComponentEvent`
  - `craft\services\Plugins::EVENT_BEFORE_DISABLE_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginDisabling`;
  - `craft\services\Plugins::EVENT_BEFORE_ENABLE_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginEnabling`;
  - `craft\services\Plugins::EVENT_BEFORE_INSTALL_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginInstalling`;
  - `craft\services\Plugins::EVENT_BEFORE_LOAD_PLUGINS` => `CraftCms\Cms\Plugin\Events\PluginsLoading`;
  - `craft\services\Plugins::EVENT_BEFORE_SAVE_PLUGIN_SETTINGS` => `CraftCms\Cms\Plugin\Events\SavingPluginSettings`;
  - `craft\services\Plugins::EVENT_BEFORE_UNINSTALL_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginUninstalling`;
  - `craft\services\Plugins::EVENT_AFTER_DISABLE_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginDisabled`;
  - `craft\services\Plugins::EVENT_AFTER_ENABLE_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginEnabled`;
  - `craft\services\Plugins::EVENT_AFTER_INSTALL_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginInstalled`;
  - `craft\services\Plugins::EVENT_AFTER_LOAD_PLUGINS` => `app()->booted(fn() => …)`;
  - `craft\services\Plugins::EVENT_AFTER_SAVE_PLUGIN_SETTINGS` => `CraftCms\Cms\Plugin\Events\PluginSettingsSaved`;
  - `craft\services\Plugins::EVENT_AFTER_UNINSTALL_PLUGIN` => `CraftCms\Cms\Plugin\Events\PluginUninstalled`;

#### Field Layouts & Forms
- Added `CraftCms\Cms\FieldLayout\FieldLayoutComponent::settingsUi()`.
- Added `CraftCms\Cms\FieldLayout\FieldLayoutComponent::settingsNodes()`.
- Added `CraftCms\Cms\FieldLayout\FieldLayoutComponent::conditionalSettingsNodes()`.
- Added `CraftCms\Cms\Ui\Nodes\Action`.
- Added `CraftCms\Cms\Ui\Nodes\Field::actions()`.
- Added `CraftCms\Cms\Ui\Controls\Checkbox`.
- Added `CraftCms\Cms\Ui\Controls\FieldSelect`.
- Added `CraftCms\Cms\Ui\Controls\ConditionBuilder::fieldLayouts()`.
- Added `CraftCms\Cms\Ui\Controls\Choice::autocomplete()`, which sets a select’s `autocomplete` attribute. ([#20407](https://github.com/craftcms/cms/pull/20407))
- Added `CraftCms\Cms\Cp\Components\Field::actions()`.
- Added `CraftCms\Cms\FieldLayout\Events\FieldLayoutElementControlResolving`, which is fired when a field layout field has no UI control of its own, so a listener can provide one. ([#20508](https://github.com/craftcms/cms/pull/20508))
- Added `CraftCms\Cms\Cp\Components\ElementSelect` and `CraftCms\Cms\Cp\Components\SelectRich`, available as the `element-select` and `select-rich` `ui()` components. ([#20275](https://github.com/craftcms/cms/pull/20275))
- Added `CraftCms\Cms\Field\BaseRelationField::elementSelectHtml()`, which renders relation fields’ editable inputs. ([#20275](https://github.com/craftcms/cms/pull/20275))
- The `_includes/forms.twig` macros and the `_includes/forms/*.twig` templates are now provided by `craftcms/yii2-adapter`. Core templates render form controls with `ui()` components instead. ([#20275](https://github.com/craftcms/cms/pull/20275))
- Relation fields’ `$inputTemplate` and `$settingsTemplate` properties are now only supported by relation fields that extend `craft\fields\BaseRelationField` through the Yii adapter. Other relation fields should override `elementSelectHtml()` instead. ([#20275](https://github.com/craftcms/cms/pull/20275))
- Field layout elements that implement Craft 5’s `inputHtml()` or `formHtml()` rather than `uiControl()` or `uiNode()` are still shown in element edit screens when the Yii adapter is installed. ([#20508](https://github.com/craftcms/cms/pull/20508))
- Added `CraftCms\Cms\Cp\FormFields::fieldSelectHtml()`.
- Added the `actions` slot to `<craft-field>`.
- Added the `<craft-checkbox-select>` web component, which replaces checkbox selects and sortable checkbox selects. It has an “All” option, independent `sortable` and `presentation="add-menu"` options, and an `options` property along with `addOption()`, `updateOption()`, and `removeOption()` methods for changing its options at runtime. ([#20036](https://github.com/craftcms/cms/pull/20036))
- Added the `presentation` option to the `forms.checkboxSelect` and `forms.checkboxSelectField` macros and `Craft.ui.createCheckboxSelect()`. Set it to `checkboxes` to make a sortable checkbox select list every option rather than an “Add item” menu. ([#20036](https://github.com/craftcms/cms/pull/20036))
- While a checkbox select's “All” option is checked, its other options are now left checked but unnamed, rather than disabled. ([#20036](https://github.com/craftcms/cms/pull/20036))
- The `storageKey` checkbox select option no longer has any effect. The order of a sortable checkbox select's options is posted with its value. ([#20036](https://github.com/craftcms/cms/pull/20036))
- Added `CraftCms\Cms\FieldLayout\FieldLayout::$thumbSources` and `thumbSources()`, and the `thumbSources` field layout config key, which replaces `thumbFieldKey`. ([#20156](https://github.com/craftcms/cms/discussions/20156), [#20181](https://github.com/craftcms/cms/pull/20181))
- Added `CraftCms\Cms\Element\Data\Thumb`, `CraftCms\Cms\Element\Contracts\ElementInterface::getThumb()`, `CraftCms\Cms\FieldLayout\FieldLayout::getThumbForElement()`, `CraftCms\Cms\FieldLayout\LayoutElements\BaseField::thumb()`, `CraftCms\Cms\Field\BaseRelationField::getThumb()`, and `CraftCms\Cms\Asset\Elements\Asset::canCoverCard()`. Element types with their own thumbnails can override the protected `thumb()` method, and native layout fields can override `thumb()`, so their thumbnails are known without being rendered. ([#20181](https://github.com/craftcms/cms/pull/20181))
- Deprecated `CraftCms\Cms\Cp\Components\Field::labelExtra()`. `actions()` should be used instead.
- Deprecated `CraftCms\Cms\FieldLayout\FieldLayout::$thumbFieldKey` and `thumbFieldKey()`. `$thumbSources` and `thumbSources()` should be used instead. ([#20156](https://github.com/craftcms/cms/discussions/20156), [#20181](https://github.com/craftcms/cms/pull/20181))
- Deprecated the `labelExtra` field config option. `actions` should be used instead.
- Deprecated `<craft-field>`’s `label-extra` slot. The `actions` slot should be used instead.
- Removed `CraftCms\Cms\FieldLayout\FieldLayoutComponent::settingsHtml()`.
- Removed `CraftCms\Cms\FieldLayout\FieldLayoutComponent::renderSettingsHtml()`.

##### Added
- Added `CraftCms\Cms\FieldLayout\FieldLayoutServiceProvider`.
- Added `CraftCms\Cms\FieldLayout\Concerns\HasFieldLayout` trait.

##### Deprecations
- Deprecated `craft\models\FieldLayout`. `CraftCms\Cms\FieldLayout\FieldLayout` should be used instead.
- Deprecated `craft\models\FieldLayoutTab`. `CraftCms\Cms\FieldLayout\FieldLayoutTab` should be used instead.
- Deprecated `craft\base\FieldLayoutComponent`. `CraftCms\Cms\FieldLayout\FieldLayoutComponent` should be used instead.
- Deprecated `craft\base\FieldLayoutElement`. `CraftCms\Cms\FieldLayout\FieldLayoutElement` should be used instead.
- Deprecated `craft\base\FieldLayoutProviderInterface`. `CraftCms\Cms\FieldLayout\Contracts\FieldLayoutProviderInterface` should be used instead.
- Deprecated `craft\records\FieldLayout`. `CraftCms\Cms\FieldLayout\Models\FieldLayout` should be used instead.
- Deprecated `craft\fieldlayoutelements\BaseField`. `CraftCms\Cms\FieldLayout\LayoutElements\BaseField` should be used instead.
- Deprecated `craft\fieldlayoutelements\BaseNativeField`. `CraftCms\Cms\FieldLayout\LayoutElements\BaseNativeField` should be used instead.
- Deprecated `craft\fieldlayoutelements\BaseUiElement`. `CraftCms\Cms\FieldLayout\LayoutElements\BaseUiElement` should be used instead.
- Deprecated `craft\fieldlayoutelements\CustomField`. `CraftCms\Cms\FieldLayout\LayoutElements\CustomField` should be used instead.
- Deprecated `craft\fieldlayoutelements\Heading`. `CraftCms\Cms\FieldLayout\LayoutElements\Heading` should be used instead.
- Deprecated `craft\fieldlayoutelements\HorizontalRule`. `CraftCms\Cms\FieldLayout\LayoutElements\HorizontalRule` should be used instead.
- Deprecated `craft\fieldlayoutelements\Html`. `CraftCms\Cms\FieldLayout\LayoutElements\Html` should be used instead.
- Deprecated `craft\fieldlayoutelements\LineBreak`. `CraftCms\Cms\FieldLayout\LayoutElements\LineBreak` should be used instead.
- Deprecated `craft\fieldlayoutelements\Markdown`. `CraftCms\Cms\FieldLayout\LayoutElements\Markdown` should be used instead.
- Deprecated `craft\fieldlayoutelements\Template`. `CraftCms\Cms\FieldLayout\LayoutElements\Template` should be used instead.
- Deprecated `craft\fieldlayoutelements\TextField`. `CraftCms\Cms\FieldLayout\LayoutElements\TextField` should be used instead.
- Deprecated `craft\fieldlayoutelements\TextareaField`. `CraftCms\Cms\FieldLayout\LayoutElements\TextareaField` should be used instead.
- Deprecated `craft\fieldlayoutelements\Tip`. `CraftCms\Cms\FieldLayout\LayoutElements\Tip` should be used instead.
- Deprecated `craft\fieldlayoutelements\TitleField`. `CraftCms\Cms\FieldLayout\LayoutElements\TitleField` should be used instead.
- Deprecated `craft\fieldlayoutelements\FullNameField`. `CraftCms\Cms\FieldLayout\LayoutElements\FullNameField` should be used instead.
- Deprecated `craft\fieldlayoutelements\addresses\AddressField`. `CraftCms\Cms\FieldLayout\LayoutElements\Addresses\AddressField` should be used instead.
- Deprecated `craft\fieldlayoutelements\addresses\CountryCodeField`. `CraftCms\Cms\FieldLayout\LayoutElements\Addresses\CountryCodeField` should be used instead.
- Deprecated `craft\fieldlayoutelements\addresses\LabelField`. `CraftCms\Cms\FieldLayout\LayoutElements\Addresses\LabelField` should be used instead.
- Deprecated `craft\fieldlayoutelements\addresses\LatLongField`. `CraftCms\Cms\FieldLayout\LayoutElements\Addresses\LatLongField` should be used instead.
- Deprecated `craft\fieldlayoutelements\addresses\OrganizationField`. `CraftCms\Cms\FieldLayout\LayoutElements\Addresses\OrganizationField` should be used instead.
- Deprecated `craft\fieldlayoutelements\addresses\OrganizationTaxIdField`. `CraftCms\Cms\FieldLayout\LayoutElements\Addresses\OrganizationTaxIdField` should be used instead.
- Deprecated `craft\fieldlayoutelements\assets\AssetTitleField`. `CraftCms\Cms\FieldLayout\LayoutElements\Assets\AssetTitleField` should be used instead.
- Deprecated `craft\fieldlayoutelements\assets\AltField`. `CraftCms\Cms\FieldLayout\LayoutElements\Assets\AltField` should be used instead.
- Deprecated `craft\fieldlayoutelements\entries\EntryTitleField`. `CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField` should be used instead.
- Deprecated `craft\fieldlayoutelements\users\UsernameField`. `CraftCms\Cms\FieldLayout\LayoutElements\Users\UsernameField` should be used instead.
- Deprecated `craft\fieldlayoutelements\users\FullNameField`. `CraftCms\Cms\FieldLayout\LayoutElements\Users\FullNameField` should be used instead.
- Deprecated `craft\fieldlayoutelements\users\EmailField`. `CraftCms\Cms\FieldLayout\LayoutElements\Users\EmailField` should be used instead.
- Deprecated `craft\fieldlayoutelements\users\AffiliatedSiteField`. `CraftCms\Cms\FieldLayout\LayoutElements\Users\AffiliatedSiteField` should be used instead.
- Deprecated `craft\fieldlayoutelements\users\PhotoField`. `CraftCms\Cms\FieldLayout\LayoutElements\Users\PhotoField` should be used instead.
- Deprecated `craft\events\CreateFieldLayoutFormEvent`. `CraftCms\Cms\FieldLayout\Events\FieldLayoutUiResolving` should be used instead.
- `craft\models\FieldLayoutForm` and `craft\models\FieldLayoutFormTab` are now provided by the Yii adapter. Field layouts now render through the renderer-neutral control panel UI system.
- Deprecated `craft\events\DefineFieldLayoutCustomFieldsEvent`. `CraftCms\Cms\FieldLayout\Events\FieldLayoutCustomFieldsResolving` should be used instead.
- Deprecated `craft\events\DefineFieldLayoutElementsEvent`. `CraftCms\Cms\FieldLayout\Events\FieldLayoutUIElementsResolving` should be used instead.
- Deprecated `craft\events\DefineFieldLayoutFieldsEvent`. `CraftCms\Cms\FieldLayout\NativeFields` should be used instead.
- Deprecated `craft\events\DefineShowFieldLayoutComponentInFormEvent`. `CraftCms\Cms\FieldLayout\Events\FieldLayoutComponentShowInFormResolving` should be used instead.
- Deprecated `craft\events\DefineFieldActionsEvent`. `CraftCms\Cms\FieldLayout\Events\FieldLayoutComponentActionMenuItemsResolving` should be used instead.

#### Helpers
- Added `CraftCms\Cms\Support\Str::areConfusable()`.
- Added `CraftCms\Cms\Support\Str::stripPrivateAndUnassignedChars()`.
- `CraftCms\Cms\Support\Str::invisibleCharsPattern()` now also matches bidirectional embedding, override, and isolate characters; non-whitespace control characters; the word joiner, function application, combining grapheme joiner, and Mongolian vowel separator characters; and blank Hangul filler and braille characters, so uploaded file names and search keywords no longer keep them.
- Removed `CraftCms\Cms\FieldLayout\FieldLayoutComponent::conditionalSettingsHtml()`.
- Added `CraftCms\Cms\Support\Arr`.
- Added `CraftCms\Cms\Support\DateTimeHelper`.
- Added `CraftCms\Cms\Support\File`.
- Added `CraftCms\Cms\Support\Facades\Path`.
- Added `CraftCms\Cms\Support\Facades\Markdown`.
- Added `CraftCms\Cms\Support\Path`.
- Added `CraftCms\Cms\Support\Str`.
- Added `CraftCms\Cms\Support\Url`.
- Added `CraftCms\Cms\action_url()`, `CraftCms\Cms\cp_url()`, and `CraftCms\Cms\site_url()` helper functions.
- Added `CraftCms\Cms\Support\HtmlSanitizer\HtmlSanitizerManager::config()`, which returns the `Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig` for a sanitizer defined as an array, so it can be extended. ([#20328](https://github.com/craftcms/cms/pull/20328))
- `craft\services\Elements::stopCollectingCacheInfo()` no longer sets the returned duration to the `cacheDuration` config setting if a duration wasn’t explicitly declared. ([#16796](https://github.com/craftcms/cms/pull/16796))
- Deprecated `craft\helpers\ArrayHelper`. `CraftCms\Cms\Support\Arr` should be used instead.
- Deprecated `craft\helpers\ConfigHelper`. `CraftCms\Cms\Support\Config` should be used instead.
- Deprecated `craft\helpers\DateTimeHelper`. `CraftCms\Cms\Support\DateTimeHelper` should be used instead.
- Deprecated `craft\helpers\Diff`. `CraftCms\Cms\Support\Diff` should be used instead.
- Deprecated `craft\helpers\ElementHelper`. `CraftCms\Cms\Element\ElementHelper` should be used for core element helper APIs, `CraftCms\Cms\Element\ElementSources` for source lookup, `CraftCms\Cms\Element\ElementAttributeRenderer` for attribute rendering, `CraftCms\Cms\Element\Drafts` for provisional draft helpers, `CraftCms\Cms\Field\Enums\TranslationMethod` for translation helpers, and `Illuminate\Support\Facades\Context` with `CraftCms\Cms\Element\Drafts::CONTEXT_PREVIEW_USER_ID` for preview-user context.
- Deprecated `craft\helpers\Html`. `CraftCms\Cms\Support\Html` should be used instead.
- Deprecated `craft\helpers\HtmlPurifier`. `CraftCms\Cms\Support\Facades\HtmlSanitizers` should be used for HTML sanitization, and `CraftCms\Cms\Support\Str` should be used for UTF-8 cleanup instead.
- Deprecated `craft\helpers\HtmlPurifier::process()`. `CraftCms\Cms\Support\Facades\HtmlSanitizers::sanitize()` should be used instead.
- Deprecated `craft\helpers\HtmlPurifier::cleanUtf8()`.
- Deprecated `craft\helpers\HtmlPurifier::convertToUtf8()`. `CraftCms\Cms\Support\Str::convertToUtf8()` should be used instead.
- Deprecated `craft\helpers\HtmlPurifier::configure()`. `CraftCms\Cms\Support\Facades\HtmlSanitizers::defaults()` or a custom sanitizer registration should be used instead.
- Deprecated `config/craft/htmlpurifier/*.json` sanitizer config files. Sanitizers should be registered as Symfony-style array config files in `config/craft/sanitizers/`, or on `CraftCms\Cms\Support\Facades\HtmlSanitizers` instead.
- Deprecated `craft\services\Path`. `CraftCms\Cms\Support\Path` should be used instead.
- Deprecated `craft\helpers\Session`. `Illuminate\Support\Facades\Session` should be used instead.
- Deprecated `craft\helpers\Sequence`. `CraftCms\Cms\Support\Sequence` should be used instead.
- Deprecated `craft\helpers\StringHelper`. `CraftCms\Cms\Support\Str` should be used instead.
- Deprecated `Craft::$app->getConfig()->getGeneral()`. `CraftCms\Cms\Config\GeneralConfig` should be used instead. This can be used through dependency injection or through `app(CraftCms\Cms\Config\GeneralConfig::class)`.
- Deprecated `craft\helpers\App::env()`, `CraftCms\Cms\Support\Env::get()` should be used instead.
- Deprecated `craft\markdown\Markdown`, `craft\markdown\GithubMarkdown`, `craft\markdown\MarkdownExtra`, and `craft\markdown\PreEncodedMarkdown`. `CraftCms\Cms\Support\Facades\Markdown` should be used instead.
- Deprecated `craft\helpers\DateRange`. `CraftCms\Cms\Shared\Enums\DateRangeType` and `CraftCms\Cms\Shared\Enums\DateRangePeriod` should be used instead.
- Deprecated `craft\helpers\Cp`. One of the following classes should be used instead:
  - `CraftCms\Cms\Cp\Alerts`
  - `CraftCms\Cms\Cp\FormFields`
  - `CraftCms\Cms\Cp\Html\ContentHtml`
  - `CraftCms\Cms\Cp\Html\ElementHtml`
  - `CraftCms\Cms\Cp\Html\MenuHtml`
  - `CraftCms\Cms\Cp\Html\PreviewHtml`
  - `CraftCms\Cms\Cp\Html\StatusHtml`
  - `CraftCms\Cms\Cp\Icons`
  - `CraftCms\Cms\Cp\RequestedSite`
- Deprecated `craft\helpers\Json`. `CraftCms\Cms\Support\Json` should be used instead.
- Deprecated `craft\enums\Color`. `CraftCms\Cms\Shared\Enums\Color` should be used instead.
- Deprecated `craft\enums\AttributeStatus`. `CraftCms\Cms\Element\Enums\AttributeStatus` should be used instead.
- Deprecated `craft\enums\CmsEdition`. `CraftCms\Cms\Edition` should be used instead.
- Deprecated `craft\enums\ElementIndexViewMode`. `CraftCms\Cms\Element\Enums\ElementIndexViewMode` should be used instead.
- Deprecated `craft\enums\LicenseKeyStatus`. `CraftCms\Cms\Shared\Enums\LicenseKeyStatus` should be used instead.
- Deprecated `craft\enums\MenuItemType`. `CraftCms\Cms\Element\Enums\MenuItemType` should be used instead.
- Deprecated `craft\enums\PropagationMethod`. `CraftCms\Cms\Element\Enums\PropagationMethod` should be used instead.
- Deprecated `craft\enums\TimePeriod`. `CraftCms\Cms\Shared\Enums\TimePeriod` should be used instead.
- Deprecated `craft\services\Gc`. `CraftCms\Cms\GarbageCollection\GarbageCollection` should be used instead.
- Deprecated `craft\nameparsing\CustomLanguage`. `CraftCms\Cms\Shared\Nameparser\CustomLanguage` should be used instead.
- Deprecated `craft\helpers\App`. The following classes/methods should be used instead:
  - #### General helpers
  - `App:devMode()` -> `app()->hasDebugModeEnabled()`
  - `App:parseBooleanEnv()` --> `\CraftCms\Cms\Support\Env::parseBoolean()`
  - `App:normalizeValue()` --> `\CraftCms\Cms\normalizeValue()`
  - `App:maxPowerCaptain()` --> `\CraftCms\Cms\maxPowerCaptain()`
  - `App:silence()` --> `\CraftCms\Cms\silence()`
  - `App:backtrace()` --> `\CraftCms\Cms\backtraceAsString()`
  - #### Env
  - `App:env()` --> `\CraftCms\Cms\Support\Env::get()`
  - `App:parseEnv()` --> `\CraftCms\Cms\Support\Env::parse()`
  - #### PHP
  - `App:phpVersion()` --> `\CraftCms\Cms\Support\PHP::version()`
  - `App:extensionVersion()` --> `\CraftCms\Cms\Support\PHP::extensionVersion()`
  - `App:phpConfigValueAsBool()` --> `\CraftCms\Cms\Support\PHP::configValueAsBool()`
  - `App:phpConfigValueInBytes()` --> `\CraftCms\Cms\Support\PHP::configValueInBytes()`
  - `App:phpSizeToBytes()` --> `\CraftCms\Cms\Support\PHP::sizeToBytes()`
  - `App:phpConfigValueAsPaths()` --> `\CraftCms\Cms\Support\PHP::configValueAsPaths()`
  - `App:normalizePhpPaths()` --> `\CraftCms\Cms\Support\PHP::normalizePaths()`
  - `App:isPathAllowed()` --> `\CraftCms\Cms\Support\PHP::isPathAllowed()`
  - `App:phpExecutable()` --> `\CraftCms\Cms\Support\PHP::executable()`
  - `App:testIniSet()` --> `\CraftCms\Cms\Support\PHP::testIniSet()`
  - `App:checkForValidIconv()` --> `\CraftCms\Cms\Support\PHP::checkForValidIconv()`
  - `App:supportsIdn()` --> `\CraftCms\Cms\Support\PHP::supportsIdn()`
  - #### License
  - `App:licenseKey()` --> `app(\CraftCms\Cms\License\License::class)->key()`
  - `App:licensingIssues()` --> `app(\CraftCms\Cms\License\License::class)->issues()`
  - `App:licenseShunCookieName()` --> `app(\CraftCms\Cms\License\License::class)->shunCookieName()`
  - `App:licensingIssuesHash()` --> `app(\CraftCms\Cms\License\License::class)->issuesHash()`
  - #### Terminal commands
  - `App:isDdev()` --> `app(\CraftCms\Cms\Console\TerminalCommands::class)->environment() === 'ddev'`
  - `App:craftCommand()` --> `app(\CraftCms\Cms\Console\TerminalCommands::class)->craft()`
  - `App:composerCommand()` --> `app(\CraftCms\Cms\Console\TerminalCommands::class)->composer()`
  -
- Deprecated `Craft::createGuzzleClient()`. `Illuminate\Support\Facades\Http::create()` should be used instead.
- Deprecated `craft\helpers\FileHelper`. `CraftCms\Cms\Support\File` should be used instead.
- Deprecated `craft\helpers\UrlHelper`. `CraftCms\Cms\Support\Url` should be used instead.
- Removed `craft\services\Composer`. `CraftCms\Cms\Support\Composer` should be used instead.
- Removed `craft\services\Api`. `CraftCms\Cms\Support\Api` should be used instead.
- Removed `craft\helpers\Api`. `CraftCms\Cms\Support\Api` should be used instead.

#### Deprecator
- Added `CraftCms\Cms\Support\Facades\Deprecator`.
- Added `CraftCms\Cms\Deprecator\Commands\ClearDeprecationsCommand`.
- Removed `craft\console\controllers\ClearDeprecationsController.php`.
- Deprecated `craft\services\Deprecator`. `CraftCms\Cms\Deprecator\Deprecator` should be used instead.
- Deprecated `craft\models\DeprecationError`. `CraftCms\Cms\Deprecator\Models\DeprecationError` should be used instead.
- Deprecated `craft\errors\DeprecationException`. `CraftCms\Cms\Deprecator\Exceptions\DeprecationException` should be used instead.

#### Console commands
- Added `CraftCms\Cms\Console\TerminalCommands`, which returns Craft and Composer commands as they should be run for the current environment, such as `ddev craft` in DDEV. ([#20492](https://github.com/craftcms/cms/pull/20492))
- Added `php craft twig:cache` - Precompile Twig views
- Added `php craft twig:clear` - Clear precompiled Twig views
- Added `php craft project-config:check` - Check project config schema compatibility without applying changes
- Removed the `setup:cloud` command (`setup/cloud`). To prepare a project for Craft Cloud, run `composer require craftcms/cloud` and then `php craft cloud:setup`.
- `craft\console\controllers\EnvController` has been removed in favor of the classes below:
  - `CraftCms\Cms\Console\Commands\Env\EnvRemoveCommand` => `php craft env:remove`
  - `CraftCms\Cms\Console\Commands\Env\EnvSetCommand` => `php craft env:set`
  - `CraftCms\Cms\Console\Commands\Env\EnvShowCommand` => `php craft env:show`
- `craft\console\controllers\IndexAssetsController` has been removed in favor of the classes below:
  - `CraftCms\Cms\Asset\Commands\CleanupAssetIndexesCommand` => `php craft index-assets:cleanup`
  - `CraftCms\Cms\Asset\Commands\IndexAllAssetsCommand` => `php craft index-assets:all`
  - `CraftCms\Cms\Asset\Commands\IndexOneAssetCommand` => `php craft index-assets:one`
- `craft\console\controllers\BaseSystemStatusController`, `craft\console\controllers\OnController`, and `craft\console\controllers\OffController` have been removed in favor of Laravel’s `php craft up` and `php craft down` commands. With the Yii adapter installed, these deprecated classes provide the old commands:
  - `CraftCms\Yii2Adapter\Console\OnCommand` => `php craft craft:on`
  - `CraftCms\Yii2Adapter\Console\OffCommand` => `php craft craft:off`
- `craft\console\controllers\ElementsController` has been removed in favor of the classes below:
  - `CraftCms\Cms\Element\Commands\DeleteCommand` => `php craft elements:delete`
  - `CraftCms\Cms\Element\Commands\DeleteAllOfTypeCommand` => `php craft elements:delete-all-of-type`
  - `CraftCms\Cms\Element\Commands\RestoreCommand` => `php craft elements:restore`
- `craft\console\controllers\UpdateStatusesController` has been removed in favor of the class below:
  - `CraftCms\Cms\Entry\Commands\UpdateStatusesCommand` => `php craft update-statuses`
- `craft\console\controllers\utils\FixElementUidsController` has been removed in favor of the class below:
  - `CraftCms\Cms\Console\Commands\Utils\FixElementUidsCommand` => `php craft utils:fix-element-uids`
- `craft\console\controllers\utils\FixFieldLayoutUidsController` has been removed in favor of the class below:
  - `CraftCms\Cms\Console\Commands\Utils\FixFieldLayoutUidsCommand` => `php craft utils:fix-field-layout-uids`
- `craft\console\controllers\utils\PruneOrphanedEntriesController` has been removed in favor of the class below:
  - `CraftCms\Cms\Console\Commands\Utils\PruneOrphanedEntriesCommand` => `php craft utils:prune-orphaned-entries`
- `craft\console\controllers\utils\PruneProvisionalDraftsController` has been removed in favor of the class below:
  - `CraftCms\Cms\Console\Commands\Utils\PruneProvisionalDraftsCommand` => `php craft utils:prune-provisional-drafts`
- `craft\console\controllers\utils\PruneRevisionsController` has been removed in favor of the class below:
  - `CraftCms\Cms\Console\Commands\Utils\PruneRevisionsCommand` => `php craft utils:prune-revisions`
- `craft\console\controllers\utils\RepairController::actionProjectConfig()` has been removed in favor of the class below:
  - `CraftCms\Cms\ProjectConfig\Commands\RepairCommand` => `php craft project-config:repair`

#### Mutex
Craft's Mutex classes have been deprecated. [Laravel's atomic locking](https://laravel.com/docs/12.x/cache#atomic-locks) should be used instead.

- Deprecated `craft\mutex\Mutex`
- Deprecated `craft\mutex\MutexTrait`
- Deprecated `Craft::$app->getMutex()`

#### Components
- Deprecated `craft\base\ComponentInterface`. `CraftCms\Cms\Component\Contracts\ComponentInterface` should be used instead.
- Deprecated `craft\base\ConfigurableComponentInterface`. `CraftCms\Cms\Component\Contracts\ConfigurableComponentInterface` should be used instead.
- Deprecated `craft\base\SavableComponentInterface`. `CraftCms\Cms\Component\Contracts\SavableComponentInterface` should be used instead.
- Added `CraftCms\Cms\Component\Component` base class, replacing Yii2's `BaseObject`/`Component` with config hydration, magic getters/setters, and `Arrayable` support.
- Added `CraftCms\Cms\Component\Exceptions\InvalidCallException`, replacing `yii\base\InvalidCallException`.
- Added `CraftCms\Cms\Component\Exceptions\UnknownPropertyException`, replacing `yii\base\UnknownPropertyException`.

#### Dashboard & Widgets

##### Controllers
- Removed `craft\controllers\DashboardController`. The following controllers now implement this functionality:
  - `CraftCms\Cms\Http\Controllers\Dashboard\DashboardController`
  - `CraftCms\Cms\Http\Controllers\Dashboard\WidgetsController`
  - `CraftCms\Cms\Http\Controllers\Dashboard\Widgets\CraftSupportController`
  - `CraftCms\Cms\Http\Controllers\Dashboard\Widgets\FeedController`

##### Deprecations
- Deprecated `Craft::$app->getDashboard()`. `app(\CraftCms\Cms\Dashboard\Dashboard::class)` should be used instead.
- Deprecated `craft\services\Dashboard`. `CraftCms\Cms\Dashboard\Dashboard` should be used instead.
- Deprecated `craft\base\Widget`. `CraftCms\Cms\Dashboard\Widgets\Widget` should be used instead.
- Deprecated `craft\base\WidgetInterface`. `CraftCms\Cms\Dashboard\Contracts\WidgetInterface` should be used instead.
- Deprecated `craft\base\WidgetTrait`.
- Deprecated `craft\widgets\CraftSupport`. `CraftCms\Cms\Dashboard\Widgets\CraftSupport` should be used instead.
- Deprecated `craft\widgets\Feed`. `CraftCms\Cms\Dashboard\Widgets\Feed` should be used instead.
- Deprecated `craft\widgets\MissingWidget`. `CraftCms\Cms\Dashboard\Widgets\MissingWidget` should be used instead.
- Deprecated `craft\widgets\MyDrafts`. `CraftCms\Cms\Dashboard\Widgets\MyDrafts` should be used instead.
- Deprecated `craft\widgets\NewUsers`. `CraftCms\Cms\Dashboard\Widgets\NewUsers` should be used instead.
- Deprecated `craft\widgets\QuickPost`. `CraftCms\Cms\Dashboard\Widgets\QuickPost` should be used instead.
- Deprecated `craft\widgets\RecentEntries`. `CraftCms\Cms\Dashboard\Widgets\RecentEntries` should be used instead.
- Deprecated `craft\widgets\Updates`. `CraftCms\Cms\Dashboard\Widgets\Updates` should be used instead.
- Deprecated `craft\records\Widget`. `CraftCms\Cms\Dashboard\Models\Widget` should be used instead.

##### Events
- Deprecated `craft\services\Dashboard::EVENT_REGISTER_WIDGET_TYPES`. `CraftCms\Cms\Dashboard\WidgetTypes::register()` should be used instead.
- Deprecated `craft\events\WidgetEvent` in favor of the following new events:
  - `craft\services\Dashboard::EVENT_BEFORE_SAVE_WIDGET` => `CraftCms\Cms\Dashboard\Events\WidgetSaving`
  - `craft\services\Dashboard::EVENT_AFTER_SAVE_WIDGET` => `CraftCms\Cms\Dashboard\Events\WidgetSaved`
  - `craft\services\Dashboard::EVENT_BEFORE_DELETE_WIDGET` => `CraftCms\Cms\Dashboard\Events\WidgetDeleting`
  - `craft\services\Dashboard::EVENT_AFTER_DELETE_WIDGET` => `CraftCms\Cms\Dashboard\Events\WidgetDeleted`

#### Addresses
- Added `CraftCms\Cms\Support\Facades\Addresses`.
- `CraftCms\Cms\Address\Addresses::getUsedFields()` and `getUsedSubdivisionFields()` remove duplicate fields added by event handlers. ([#19488](https://github.com/craftcms/cms/pull/19488))

#### AI
- Added `CraftCms\Cms\Ai\Task` and `CraftCms\Cms\Ai\AiTasks`, for registering AI tasks. ([#20006](https://github.com/craftcms/cms/pull/20006))
- Added `CraftCms\Cms\Ai\Task::optionalCapabilities()` and `CraftCms\Cms\Ai\Ai::supports()`, for AI tasks that use model capabilities, such as vision, when their model has them. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added `CraftCms\Cms\Ai\ModelImages`, which prepares asset images for AI models. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added `CraftCms\Cms\Ai\Contracts\AssistantContextTypeInterface` and `CraftCms\Cms\Ai\AssistantContextTypes`, for adding context types to Ask AI. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added `CraftCms\Cms\Support\Facades\Ai`, which plugins use to run `laravel/ai` agents and requests with the provider and model administrators choose for each task. ([#20006](https://github.com/craftcms/cms/pull/20006))
- Added `CraftCms\Cms\Ai\Events\TaskRunning`, `TaskCompleted`, and `TaskFailed`, which plugins can use to track AI usage and failures, and cancel requests. ([#20006](https://github.com/craftcms/cms/pull/20006))

#### Assets
- Added `CraftCms\Cms\Asset\AssetsHelper`.
- Added `CraftCms\Cms\Support\Facades\Assets`.
- Added `CraftCms\Cms\Support\Facades\AssetIndexer` facade.
- Added `CraftCms\Cms\Support\Facades\Folders`.
- Added `CraftCms\Cms\Asset\Enums\ImageOrientation` and `CraftCms\Cms\Asset\Conditions\OrientationConditionRule`. ([#20114](https://github.com/craftcms/cms/pull/20114))
- Deprecated `craft\helpers\Assets`. `CraftCms\Cms\Asset\AssetsHelper` should be used instead.
- Deprecated `craft\services\Assets`. `CraftCms\Cms\Asset\Assets` and `CraftCms\Cms\Asset\Folders` should be used instead.
- Deprecated `\craft\records\Asset`. `\CraftCms\Cms\Asset\Models\Asset` should be used instead.
- Deprecated `\craft\records\AssetIndexData`. `\CraftCms\Cms\Asset\Models\AssetIndexData` should be used instead.
- Deprecated `\craft\records\AssetIndexingSession`. `\CraftCms\Cms\Asset\Models\AssetIndexingSession` should be used instead.
- Deprecated `\craft\records\Volume`. `\CraftCms\Cms\Asset\Models\Volume` should be used instead.
- Deprecated `\craft\records\VolumeFolder`. `\CraftCms\Cms\Asset\Models\VolumeFolder` should be used instead.
- Deprecated `craft\services\AssetIndexer`. `CraftCms\Cms\Asset\AssetIndexer` should be used instead.
- Deprecated `craft\models\AssetIndexData`. `CraftCms\Cms\Asset\Models\AssetIndexData` should be used instead.
- Deprecated `craft\models\AssetIndexingSession`. `CraftCms\Cms\Asset\Models\AssetIndexingSession` should be used instead.
- Deprecated `craft\errors\AssetException`. `CraftCms\Cms\Asset\Exceptions\AssetException` should be used instead.
- Deprecated `craft\errors\AssetDisallowedExtensionException`. `CraftCms\Cms\Asset\Exceptions\AssetDisallowedExtensionException` should be used instead.
- Deprecated `craft\errors\AssetNotIndexableException`. `CraftCms\Cms\Asset\Exceptions\AssetNotIndexableException` should be used instead.
- Deprecated `craft\errors\FileException`. `CraftCms\Cms\Asset\Exceptions\FileException` should be used instead.
- Deprecated `craft\errors\ImageException`. `CraftCms\Cms\Asset\Exceptions\ImageException` should be used instead.
- Deprecated `craft\errors\ImageTransformException`. `CraftCms\Cms\Asset\Exceptions\ImageTransformException` should be used instead.
- Deprecated `craft\errors\MissingAssetException`. `CraftCms\Cms\Asset\Exceptions\MissingAssetException` should be used instead.
- Deprecated `craft\errors\MissingVolumeFolderException`. `CraftCms\Cms\Asset\Exceptions\MissingVolumeFolderException` should be used instead.
- Deprecated `craft\errors\VolumeException`. `CraftCms\Cms\Asset\Exceptions\VolumeException` should be used instead.
- Removed `craft\controllers\AssetIndexesController`. `CraftCms\Cms\Http\Controllers\Utilities\AssetIndexesController` should be used instead.

##### Events
- Added `CraftCms\Cms\Asset\AssetFileKinds`. ([#19270](https://github.com/craftcms/cms/pull/19270))
- Added `CraftCms\Cms\Asset\Events\SetAssetFilename`.
- Deprecated `craft\events\SetAssetFilenameEvent`. `CraftCms\Cms\Asset\Events\SetAssetFilename` should be used instead.
- Deprecated `craft\events\RegisterAssetFileKindsEvent`. `CraftCms\Cms\Asset\AssetFileKinds::register()` should be used instead. ([#19270](https://github.com/craftcms/cms/pull/19270))
- Deprecated `craft\events\ReplaceAssetEvent` in favor of the following new events:
  - `craft\services\Assets::EVENT_BEFORE_REPLACE_ASSET` => `CraftCms\Cms\Asset\Events\AssetReplacing`
  - `craft\services\Assets::EVENT_AFTER_REPLACE_ASSET` => `CraftCms\Cms\Asset\Events\AssetReplaced`
- Deprecated `craft\events\DefineAssetThumbUrlEvent`. `CraftCms\Cms\Asset\Events\ThumbUrlResolving` should be used instead.
- Deprecated `craft\events\AssetPreviewEvent`. `CraftCms\Cms\Asset\Events\PreviewHandlerResolving` should be used instead.

#### Auth
- Refactored the authentication system to use Laravel's authentication system.
- Added `CraftCms\Cms\Auth\Events\SettingPassword`.
- Added `CraftCms\Cms\User\Notifications\ResetPasswordNotification`.
- Deprecated `craft\services\Auth`. `CraftCms\Cms\Auth\AuthMethods` and `CraftCms\Cms\Auth\Passkeys\Passkeys` should be used instead.
- Deprecated `craft\web\User`. `auth()->user()` or `CraftCms\Cms\User\Elements\User` methods should be used instead.
- Deprecated `craft\events\AuthenticateUserEvent`. `CraftCms\Cms\Auth\Events\UserAuthenticating` should be used instead.
- Deprecated `\craft\records\Authenticator`. `\CraftCms\Cms\Auth\Models\Authenticator` should be used instead.
- Deprecated `\craft\records\RecoveryCodes`. `\CraftCms\Cms\Auth\Models\RecoveryCodes` should be used instead.
- Deprecated `\craft\records\SsoIdentity`. `\CraftCms\Cms\Auth\Models\SsoIdentity` should be used instead.
- Deprecated `\craft\records\WebAuthn`. `\CraftCms\Cms\Auth\Models\WebAuthn` should be used instead.
- Deprecated `craft\behaviors\SessionBehavior::authorize`. `CraftCms\Cms\Auth\SessionAuth::authorize` should be used instead.
- Deprecated `craft\behaviors\SessionBehavior::deauthorize`. `CraftCms\Cms\Auth\SessionAuth::deauthorize` should be used instead.
- Deprecated `craft\behaviors\SessionBehavior::checkAuthorization`. `CraftCms\Cms\Auth\SessionAuth::checkAuthorization` should be used instead.
- Deprecated `craft\services\Users::isVerificationCodeValidForUser()`. `Password::broker()->tokenExists($user, $code)` should be used instead.
- Removed `craft\controllers\AuthController`. The following controllers now implement this functionality:
  - `CraftCms\Cms\Http\Controllers\Users\AuthMethodController`
  - `CraftCms\Cms\Http\Controllers\Users\PasskeysController`
  - `CraftCms\Cms\Http\Controllers\Users\RecoveryCodesController`
- Removed `verificationCode` and `verificationCodeIssuedDate` columns on the `users` table in favor of the `password_reset_tokens` table.

##### Authorization
Craft 6 now uses [Laravel's authorization system](https://laravel.com/docs/12.x/authorization) for element authorization checks.

###### Added
- Added `CraftCms\Cms\Auth\Events\ElementAuthorizing` event for customizing element authorization.
- Added `CraftCms\Cms\Element\Policies\ElementPolicy` base policy for element authorization.
- Added element-specific authorization policies:
  - `CraftCms\Cms\Address\Policies\AddressPolicy`
  - `CraftCms\Cms\Asset\Policies\AssetPolicy`
  - `CraftCms\Cms\Entry\Policies\EntryPolicy`
  - `CraftCms\Cms\User\Policies\UserPolicy`
  - `CraftCms\Cms\Field\Policies\ContentBlockPolicy`

##### Passkeys
- Added `CraftCms\Cms\Auth\Passkeys\Passkeys`.
- Deprecated `craft\services\Auth` passkey methods. The following should be used instead:
  - `Auth::hasPasskeys()` -> `app(Passkeys::class)->hasPasskeys()`
  - `Auth::getPasskeys()` -> `app(Passkeys::class)->getPasskeys()`
  - `Auth::getPasskeyCreationOptions()` -> `app(Passkeys::class)->getPasskeyCreationOptions()`
  - `Auth::verifyPasskeyCreationResponse()` -> `app(Passkeys::class)->verifyPasskeyCreationResponse()`
  - `Auth::getPasskeyRequestOptions()` -> `app(Passkeys::class)->getPasskeyRequestOptions()`
  - `Auth::verifyPasskey()` -> `app(Passkeys::class)->verifyPasskey()`
  - `Auth::deletePasskey()` -> `app(Passkeys::class)->deletePasskey()`
- Deprecated `craft\auth\passkeys\CredentialRepository`. `CraftCms\Cms\Auth\Passkeys\CredentialRepository` should be used instead.
- Deprecated `craft\auth\passkeys\WebauthnServer`. `CraftCms\Cms\Auth\Passkeys\WebauthnServer` should be used instead.

#### Conditions

##### Added
- Added `CraftCms\Cms\Support\Facades\Conditions`.

##### Controllers
- Removed `craft\controllers\ConditionsController`. `CraftCms\Cms\Http\Controllers\ConditionsController` should be used instead.

###### Service
- Deprecated `craft\services\Conditions`. `CraftCms\Cms\Condition\Conditions` should be used instead.

###### Base Conditions
- Deprecated `craft\base\conditions\ConditionInterface`. `CraftCms\Cms\Condition\Contracts\ConditionInterface` should be used instead.
- Deprecated `craft\base\conditions\ConditionRuleInterface`. `CraftCms\Cms\Condition\Contracts\ConditionRuleInterface` should be used instead.
- Deprecated `craft\base\conditions\BaseCondition`. `CraftCms\Cms\Condition\BaseCondition` should be used instead.
- Deprecated `craft\base\conditions\BaseConditionRule`. `CraftCms\Cms\Condition\BaseConditionRule` should be used instead.
- Deprecated `craft\base\conditions\BaseTextConditionRule`. `CraftCms\Cms\Condition\BaseTextConditionRule` should be used instead.
- Deprecated `craft\base\conditions\BaseNumberConditionRule`. `CraftCms\Cms\Condition\BaseNumberConditionRule` should be used instead.
- Deprecated `craft\base\conditions\BaseSelectConditionRule`. `CraftCms\Cms\Condition\BaseSelectConditionRule` should be used instead.
- Deprecated `craft\base\conditions\BaseMultiSelectConditionRule`. `CraftCms\Cms\Condition\BaseMultiSelectConditionRule` should be used instead.
- Deprecated `craft\base\conditions\BaseLightswitchConditionRule`. `CraftCms\Cms\Condition\BaseLightswitchConditionRule` should be used instead.
- Deprecated `craft\base\conditions\BaseDateRangeConditionRule`. `CraftCms\Cms\Condition\BaseDateRangeConditionRule` should be used instead.
- Deprecated `craft\base\conditions\BaseElementSelectConditionRule`. `CraftCms\Cms\Condition\BaseElementSelectConditionRule` should be used instead.

###### Elements
- Added `CraftCms\Cms\Element\Eloquent\EloquentElement`, a base class for element types that represent an app’s Eloquent models, and `CraftCms\Cms\Element\Eloquent\EloquentElements::register()`. ([#19971](https://github.com/craftcms/cms/pull/19971))
- Added `CraftCms\Cms\Element\Eloquent\EloquentElementsField`, a base class for field types that relate elements to an Eloquent element type’s elements. ([#19971](https://github.com/craftcms/cms/pull/19971))
- Added the `craft:eloquent-elements:sync` command, which creates elements for existing rows of registered Eloquent element types’ models. ([#19971](https://github.com/craftcms/cms/pull/19971))
- Deprecated `craft\elements\conditions\ElementCondition`. `CraftCms\Cms\Element\Conditions\ElementCondition` should be used instead.
- Deprecated `craft\elements\conditions\ElementConditionInterface`. `CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface` should be used instead.
- Deprecated `craft\elements\conditions\ElementConditionRuleInterface`. `CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface` should be used instead.
- Deprecated `craft\elements\conditions\HintableConditionRuleTrait`. `CraftCms\Cms\Element\Conditions\HintableConditionRuleTrait` should be used instead.
- Deprecated `craft\elements\conditions\TitleConditionRule`. `CraftCms\Cms\Element\Conditions\TitleConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\SlugConditionRule`. `CraftCms\Cms\Element\Conditions\SlugConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\UriConditionRule`. `CraftCms\Cms\Element\Conditions\UriConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\IdConditionRule`. `CraftCms\Cms\Element\Conditions\IdConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\StatusConditionRule`. `CraftCms\Cms\Element\Conditions\StatusConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\HasUrlConditionRule`. `CraftCms\Cms\Element\Conditions\HasUrlConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\HasDescendantsRule`. `CraftCms\Cms\Element\Conditions\HasDescendantsRule` should be used instead.
- Deprecated `craft\elements\conditions\LevelConditionRule`. `CraftCms\Cms\Element\Conditions\LevelConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\DateCreatedConditionRule`. `CraftCms\Cms\Element\Conditions\DateCreatedConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\DateUpdatedConditionRule`. `CraftCms\Cms\Element\Conditions\DateUpdatedConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\SiteConditionRule`. `CraftCms\Cms\Element\Conditions\SiteConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\SiteGroupConditionRule`. `CraftCms\Cms\Element\Conditions\SiteGroupConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\LanguageConditionRule`. `CraftCms\Cms\Element\Conditions\LanguageConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\RelatedToConditionRule`. `CraftCms\Cms\Element\Conditions\RelatedToConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\NotRelatedToConditionRule`. `CraftCms\Cms\Element\Conditions\NotRelatedToConditionRule` should be used instead.

###### Entries
- Deprecated `craft\elements\conditions\entries\EntryCondition`. `CraftCms\Cms\Entry\Conditions\EntryCondition` should be used instead.
- Deprecated `craft\elements\conditions\entries\PostDateConditionRule`. `CraftCms\Cms\Entry\Conditions\PostDateConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\ExpiryDateConditionRule`. `CraftCms\Cms\Entry\Conditions\ExpiryDateConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\SectionConditionRule`. `CraftCms\Cms\Entry\Conditions\SectionConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\TypeConditionRule`. `CraftCms\Cms\Entry\Conditions\TypeConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\AuthorConditionRule`. `CraftCms\Cms\Entry\Conditions\AuthorConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\AuthorGroupConditionRule`. `CraftCms\Cms\Entry\Conditions\AuthorGroupConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\ViewableConditionRule`. `CraftCms\Cms\Entry\Conditions\ViewableConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\SavableConditionRule`. `CraftCms\Cms\Entry\Conditions\SavableConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\entries\FieldConditionRule`. `CraftCms\Cms\Entry\Conditions\FieldConditionRule` should be used instead.

###### Users
- Deprecated `craft\elements\conditions\users\UserCondition`. `CraftCms\Cms\User\Conditions\UserCondition` should be used instead.
- Deprecated `craft\elements\conditions\users\UsernameConditionRule`. `CraftCms\Cms\User\Conditions\UsernameConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\EmailConditionRule`. `CraftCms\Cms\User\Conditions\EmailConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\FirstNameConditionRule`. `CraftCms\Cms\User\Conditions\FirstNameConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\LastNameConditionRule`. `CraftCms\Cms\User\Conditions\LastNameConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\GroupConditionRule`. `CraftCms\Cms\User\Conditions\GroupConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\AdminConditionRule`. `CraftCms\Cms\User\Conditions\AdminConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\CredentialedConditionRule`. `CraftCms\Cms\User\Conditions\CredentialedConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\LastLoginDateConditionRule`. `CraftCms\Cms\User\Conditions\LastLoginDateConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\users\AffiliatedSiteConditionRule`. `CraftCms\Cms\User\Conditions\AffiliatedSiteConditionRule` should be used instead.

###### Assets
- Deprecated `craft\elements\conditions\assets\AssetCondition`. `CraftCms\Cms\Asset\Conditions\AssetCondition` should be used instead.
- Deprecated `craft\elements\conditions\assets\VolumeConditionRule`. `CraftCms\Cms\Asset\Conditions\VolumeConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\FilenameConditionRule`. `CraftCms\Cms\Asset\Conditions\FilenameConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\FileTypeConditionRule`. `CraftCms\Cms\Asset\Conditions\FileTypeConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\FileSizeConditionRule`. `CraftCms\Cms\Asset\Conditions\FileSizeConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\HeightConditionRule`. `CraftCms\Cms\Asset\Conditions\HeightConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\WidthConditionRule`. `CraftCms\Cms\Asset\Conditions\WidthConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\DateModifiedConditionRule`. `CraftCms\Cms\Asset\Conditions\DateModifiedConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\HasAltConditionRule`. `CraftCms\Cms\Asset\Conditions\HasAltConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\UploaderConditionRule`. `CraftCms\Cms\Asset\Conditions\UploaderConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\SavableConditionRule`. `CraftCms\Cms\Asset\Conditions\SavableConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\assets\ViewableConditionRule`. `CraftCms\Cms\Asset\Conditions\ViewableConditionRule` should be used instead.

###### Addresses
- Deprecated `craft\elements\conditions\addresses\AddressCondition`. `CraftCms\Cms\Address\Conditions\AddressCondition` should be used instead.
- Deprecated `craft\elements\conditions\addresses\FullNameConditionRule`. `CraftCms\Cms\Address\Conditions\FullNameConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\OrganizationConditionRule`. `CraftCms\Cms\Address\Conditions\OrganizationConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\OrganizationTaxIdConditionRule`. `CraftCms\Cms\Address\Conditions\OrganizationTaxIdConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\LocalityConditionRule`. `CraftCms\Cms\Address\Conditions\LocalityConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\DependentLocalityConditionRule`. `CraftCms\Cms\Address\Conditions\DependentLocalityConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\PostalCodeConditionRule`. `CraftCms\Cms\Address\Conditions\PostalCodeConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\SortingCodeConditionRule`. `CraftCms\Cms\Address\Conditions\SortingCodeConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\CountryConditionRule`. `CraftCms\Cms\Address\Conditions\CountryConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\AdministrativeAreaConditionRule`. `CraftCms\Cms\Address\Conditions\AdministrativeAreaConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\AddressLine1ConditionRule`. `CraftCms\Cms\Address\Conditions\AddressLine1ConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\AddressLine2ConditionRule`. `CraftCms\Cms\Address\Conditions\AddressLine2ConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\AddressLine3ConditionRule`. `CraftCms\Cms\Address\Conditions\AddressLine3ConditionRule` should be used instead.
- Deprecated `craft\elements\conditions\addresses\FieldConditionRule`. `CraftCms\Cms\Address\Conditions\FieldConditionRule` should be used instead.

###### Fields
- Deprecated `craft\fields\conditions\FieldConditionRuleInterface`. `CraftCms\Cms\Field\Conditions\Contracts\FieldConditionRuleInterface` should be used instead.
- Deprecated `craft\fields\conditions\FieldConditionRuleTrait`. `CraftCms\Cms\Field\Conditions\FieldConditionRuleTrait` should be used instead.
- Deprecated `craft\fields\conditions\GeneratedFieldConditionRule`. `CraftCms\Cms\Field\Conditions\GeneratedFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\TextFieldConditionRule`. `CraftCms\Cms\Field\Conditions\TextFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\NumberFieldConditionRule`. `CraftCms\Cms\Field\Conditions\NumberFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\MoneyFieldConditionRule`. `CraftCms\Cms\Field\Conditions\MoneyFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\OptionsFieldConditionRule`. `CraftCms\Cms\Field\Conditions\OptionsFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\RelationalFieldConditionRule`. `CraftCms\Cms\Field\Conditions\RelationalFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\LightswitchFieldConditionRule`. `CraftCms\Cms\Field\Conditions\LightswitchFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\EmptyFieldConditionRule`. `CraftCms\Cms\Field\Conditions\EmptyFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\DateFieldConditionRule`. `CraftCms\Cms\Field\Conditions\DateFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\CountryFieldConditionRule`. `CraftCms\Cms\Field\Conditions\CountryFieldConditionRule` should be used instead.
- Deprecated `craft\fields\conditions\LinkFieldConditionRule`. `CraftCms\Cms\Field\Conditions\LinkFieldConditionRule` should be used instead.

###### Events
- Deprecated `craft\events\RegisterConditionRulesEvent`. `CraftCms\Cms\Condition\Events\ConditionRulesResolving` should be used instead.

#### Control Panel
- Added `Cp.$assistant`, with `addContext()`, `removeContext()`, `getContext()`, `registerContextSource()`, and `registerTextExpander()` methods, for adding items to Ask AI’s context, its “Add context” menu, and text expanders in its message box. See `docs/ask-ai.md`. ([#20109](https://github.com/craftcms/cms/pull/20109))
- `<craft-action-menu>` now spaces `<hr>` elements in its slotted content as it does the dividers it renders from its `actions`. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Removed `<craft-popover>`’s `label` property. Popover panels are now disclosure panels with no role of their own, so they can’t be named. `<craft-action-menu>`’s `label` still names its generated button.
- `<craft-action-menu>` no longer sets `aria-haspopup` on its invoker.
- `<craft-popover>`, and `<craft-action-menu>` with it, now closes when focus moves outside it.
- Renamed `<craft-callout>`’s `title` property to `label`, and `CraftCms\Cms\Cp\Components\Callout::title()` to `label()`, so the title no longer adds a native tooltip. The `title` slot is unchanged.
- Added `CraftCms\Cms\Cp\CommandPalette\CommandPaletteItem`, `PageRegistry`, `ActionRegistry`, and `SearchProviderRegistry`, which plugins can use to add pages, actions, and search providers to the command palette, and `CraftCms\Cms\Cp\CommandPalette\Contracts\SearchProvider` and `CraftCms\Cms\Cp\CommandPalette\SearchProviders\ElementSearchProvider`, for searching custom content or element types. ([#20081](https://github.com/craftcms/cms/pull/20081))
- Added `CommandPalette` to the `@craftcms/cp` import-map module, with `open()`, `close()`, `registerActions()`, `registerProvider()`, and `registerView()` methods, for opening the command palette and adding page actions, client-side search providers, and views to it. A page’s own action menus are listed as command palette actions when they’re within an element with a `data-command-palette-actions` attribute. ([#20081](https://github.com/craftcms/cms/pull/20081))
- Added a renderer-neutral control panel UI system with shared PHP and Vue rendering, extensible Nodes and Controls, nested and refreshable scopes, changed-only submission, and integration with configurable component settings, fields, and field layouts. ([#19384](https://github.com/craftcms/cms/pull/19384))
- Removed the `assets/upload` and `assets/replace-file` multipart endpoints and legacy uploader events and overrides, in favor of upload sessions. ([#19604](https://github.com/craftcms/cms/pull/19604))
- Removed HTMX from the control panel. Plugins that rely on it should bundle it themselves. ([#19836](https://github.com/craftcms/cms/pull/19836))
- Control panel screens from plugins that haven’t been updated for Craft 6 now render inside the control panel shell, with their tabs, assets, and JavaScript intact, and their element index screens use the new element index, with the element type’s sources in the secondary nav.
- Element edit page additional buttons from `getAdditionalButtons()`, `craft\base\Element::EVENT_DEFINE_ADDITIONAL_BUTTONS`, and `additionalButtonsHtml()` are now shown in the element editor’s footer when the Yii adapter is installed. ([#19910](https://github.com/craftcms/cms/issues/19910))
- The control panel no longer loads Fabric.js. `craft\web\assets\fabric\FabricAsset` is now deprecated and doesn’t register Fabric.js, so plugins that rely on it should bundle it themselves. ([#20085](https://github.com/craftcms/cms/pull/20085))
- `craft\web\assets\prismjs\PrismJsAsset` no longer registers Prism. Plugins that rely on Prism should bundle it themselves, or use `Craft.highlighter` instead. ([#20088](https://github.com/craftcms/cms/pull/20088))
- `craft\web\assets\pluginstore\PluginStoreAsset` is now deprecated and does nothing.
- The control panel no longer loads iFrame Resizer. `craft\web\assets\iframeresizer\IframeResizerAsset` and `craft\web\assets\iframeresizer\ContentWindowAsset` are now deprecated and don’t register it, so plugins that rely on it should bundle it themselves. `@craftcms/webpack` no longer treats `iframe-resizer` as an external.
- Removed the `plugin-store/craft-data` and `plugin-store/save-plugin-license-keys` actions.
- Removed `Craft.previewIframeResizerOptions`.
- `Craft.highlighter` now highlights Apache, CSS, Dockerfile, `.env`, GraphQL, HTTP, JSX, Nginx, SQL, TOML, TSX, Twig, TypeScript, and Vue code. ([#20245](https://github.com/craftcms/cms/pull/20245))
- Deprecated `Craft.AssetImageEditor`. `Craft.openAssetImageEditor()` should be used instead. Constructing it now opens the image editor dialog, and only its `onSave` setting is supported. ([#20085](https://github.com/craftcms/cms/pull/20085))
- `Craft.createElementEditor()` now opens the element editor in a Vue slideout on control panel pages that have them, rather than in the legacy `Craft.ElementEditorSlideout`. ([#20085](https://github.com/craftcms/cms/pull/20085))
- `Craft.PreviewFileModal` and `Craft.CpModal` are now built on `<craft-dialog>` rather than `Garnish.Modal`. ([#20085](https://github.com/craftcms/cms/pull/20085))
- Removed `Craft.AuthManager`, `Craft.cp.authManager`, and `Craft.UserPhotoInput`. `craft\web\assets\userphoto\UserPhotoAsset` is now deprecated and does nothing. ([#20085](https://github.com/craftcms/cms/pull/20085))
- Removed the `users/login-modal` action and the `_special/login-modal` template, and the `assets/image-editor` action now returns the image editor dialog’s settings, rather than the editor’s HTML. ([#20085](https://github.com/craftcms/cms/pull/20085))
- The `elements/recent-activity` and `queue/get-job-info` actions no longer extend the session, and the `dontExtendSession` parameter is no longer used. ([#20086](https://github.com/craftcms/cms/pull/20086))
- The control panel no longer loads the `XRegExp` library by default. Plugins that require it can register `craft\web\assets\xregexp\XregexpAsset`. ([#19621](https://github.com/craftcms/cms/pull/19621))
- The global `axios` is now only loaded in the control panel when `craftcms/yii2-adapter` is installed. `Craft.sendActionRequest()` or `actionClient` from `@craftcms/ui` should be used instead.
- `actionClient` and `apiClient` from `@craftcms/ui` are no longer axios instances. They're now built on a fetch-based HTTP client with the same request methods.
- `Craft.sendActionRequest()` and `Craft.sendApiRequest()` no longer use axios. Their errors still pass `axios.isAxiosError()` and `axios.isCancel()` checks.
- Added `createHttpClient()`, `http`, `isHttpError()`, and `isCancel()` to `@craftcms/ui`.
- Added `Craft.isCancel()`.
- Added the `<craft-link>` web component, which shows a link on one line with a details button, and the `--c-link-max-width` CSS custom property, which caps its width. ([#20123](https://github.com/craftcms/cms/pull/20123))
- Added the `appearance` property to `<craft-tabs>`, and `CraftCms\Cms\Cp\Components\Tabs::appearance()`. `line` is the default; `fill` sets the tabs on a quiet track with the selected one raised out of it.
- Added `formatDate()`, `formatCurrency()`, and `formattingLocale()` to `@craftcms/ui`, which format dates and amounts of money in the user’s formatting locale. `formatNumber()` now uses it too, rather than always formatting numbers in English.
- Added the `.cp-prose` and `.cp-group-heading` CSS classes, for long-form text and group headings in control panel screens. A table in `.cp-prose` scrolls sideways when it’s wrapped in a `.cp-prose-table` element.
- Added the `page-header` layout slot, a row atop the screen’s panel that spans the secondary nav and the content.
- Added `getActivePreview()`, `getPreviews()`, `refreshPreviews()`, `onPreviewEvent()`, and `watchPreviews()` to `@craftcms/cp`, for working with Live Preview. Its events are named in kebab-case: `before-open`, `open`, `before-close`, `close`, `switch-target`, `before-update-iframe`, `after-update-iframe`, `after-save-draft`, and `drag`. ([#19964](https://github.com/craftcms/cms/pull/19964))
- Added the `craft:refresh-previews` window event, which refreshes any open Live Preview, for code that can’t import `@craftcms/cp`. ([#19964](https://github.com/craftcms/cms/pull/19964))
- Deprecated the `cancelToken` request option for `Craft.sendActionRequest()` and `Craft.sendApiRequest()`. `signal` should be used instead.
- Removed `Cp.$axios`.
- `Craft.Preview` is now only available when `craftcms/yii2-adapter` is installed, as a shim over Live Preview that fires Craft 5’s event names. Its `elementEditor` only has `getPreviewToken()`. Constructing it no longer creates a preview; `open()` goes to the element’s standalone preview page instead. `getActivePreview()` from `@craftcms/cp` should be used instead. ([#19964](https://github.com/craftcms/cms/pull/19964), [#20494](https://github.com/craftcms/cms/pull/20494))
- Removed the `Craft.Accordion` and `Craft.EnvVarGenerator` control panel JavaScript classes. ([#19323](https://github.com/craftcms/cms/pull/19323))
- Removed the classic (pre-3.2) `Craft.LivePreview` control panel JavaScript class, which Craft hasn’t used since 3.2. ([#19964](https://github.com/craftcms/cms/pull/19964))
- Removed the `Craft.ImageUpload` control panel JavaScript class.
- `Craft.AssetImageEditor`, `Craft.charts`, `Craft.GroupedEntryTypeManager`, `Craft.RecoveryCodesSetup`, `Craft.SortableCheckboxSelect`, `Craft.TagSelectInput`, and `Craft.Uploaders` are now provided by the Yii2 adapter.
- The legacy element index is now rendered only by the Yii2 adapter, through the `elementIndex()` Twig function and `craft\helpers\Cp::elementIndexHtml()`. Templates that extend `_layouts/elementindex` always get the Vue element index.
- The legacy element index JavaScript is now provided by the Yii2 adapter: `Craft.createElementIndex()`, `Craft.registerElementIndexClass()`, `Craft.BaseElementIndex`, `Craft.BaseElementIndexView` and its subclasses, `Craft.AssetIndex`, `Craft.CategoryIndex`, `Craft.EntryIndex`, `Craft.UserIndex`, `Craft.Structure`, `Craft.StructureDrag`, `Craft.ProgressBar`, `Craft.ElementTableSorter`, `Craft.IntervalManager`, `Craft.PromptHandler`, and `Craft.openCustomizeSourcesModal()`.
- `Craft.AdminTable` and `Craft.DataTableSorter` are now provided by the Yii2 adapter.
- `Craft.ui` and `Craft.EditableTable` are now provided by the Yii2 adapter.
- `Craft.CpScreenSlideout`, `Craft.ElementActionTrigger`, `Craft.Tabs`, and `Craft.createElementEditor()` are now provided by the Yii2 adapter. `Craft.Tabs`’ `selectTab` and `deselectTab` events now include the tab element as `tab`.
- The control panel no longer loads jQuery, Garnish, jQuery Touch Events, or Velocity. The Yii2 adapter still loads them for plugins, along with `Craft.js`. Asset bundles that use jQuery should depend on `craft\web\assets\jquery\JqueryAsset` rather than relying on `craft\web\assets\cp\CpAsset` to load it.
- Server-rendered menus (the `disclosureMenu()` Twig function, screen action and context menus, and breadcrumb menus) now render as `<craft-action-menu>`. With the Yii2 adapter installed, they keep the legacy disclosure menu markup. Without it, items’ `liAttributes` and groups’ `headingTag`, `headingAttributes`, `listAttributes`, and `padded` settings no longer apply, and menus with `withButton: false` get a default button unless an `invoker` is passed.
- Element select inputs now boot through `<craft-element-select-input>`, `<craft-entry-select-input>`, and `<craft-asset-select-input>` rather than inline JavaScript. `Craft.BaseElementSelectInput`, `Craft.EntrySelectInput`, and `Craft.AssetSelectInput` are now provided by the Yii2 adapter, and a relation field’s custom `$inputJsClass` is booted by name via the element’s `input-class` attribute.
- `Craft.Slideout`, `Craft.Grid`, `Craft.PreviewFileModal`, `Craft.ElementDeletionManager`, and the `Craft.charts` classes now store plain elements (`container`, `items`, etc.) instead of jQuery collections, and no longer have `$container`, `$items`, `$outerContainer`, `$shade`, `$chart`, or other `$`-prefixed properties. `Craft.Grid` reads its items’ column spans from their `data-colspan` attributes rather than jQuery data.
- `Craft.ElementEditor` and `Craft.ElementEditorSlideout` are now provided by the Yii2 adapter. Core’s element editors, slideouts included, all use the Vue editor.
- `Craft.CP` and `Craft.cp` are now provided by the Yii2 adapter. Control panel messages, the element clipboard and screen reader announcements no longer use them. `showNotice()`, `showSuccess()`, `showError()`, `copyElements()` and `announce()` are exported from `@craftcms/cp`.
- The legacy `Craft` helpers (`Craft.t()`, `Craft.sendActionRequest()`, `Craft.getUrl()`, `Craft.initUiElements()` and the rest of `Craft.js`), its jQuery plugins (`$.fn.disclosureMenu()`, `$.fn.menubtn()`, `$.fn.formsubmit()`…) and `Craft.queue` are now provided by the Yii2 adapter. Core uses `@craftcms/cp` and `@craftcms/ui` modules instead.
- Removed the `Craft.FocalPoint` and `Craft.Updater` control panel JavaScript classes. The image preview and the updater now start themselves from their markup.
- `craft\web\assets\focalpoint\FocalPointAsset` now does nothing.
- Added `AuthChallengeForm`, `AssetSelectorController`, `ElementSelectorController`, `Uploads`, `createElementSelectorModal`, `highlighter`, and `registerElementSelectorController` to the `@craftcms/cp` import-map module. Control panel plugin code should import them from there; they’re no longer `Craft.*` globals, except `Craft.createElementSelectorModal` and `Craft.highlighter`, which the Yii2 adapter still provides.
- Added `t()`, `escapeHtml()`, `appendHeadHtml()`, `appendBodyHtml()`, `appendElementHtml()`, `actionClient`, `http`, `getUrl()`, `getCpUrl()`, `getActionUrl()`, `cpConfig()`, `openSlideout()`, `createElementEditor()`, `addActionsToChip()`, `loadElementThumbs()`, `openAssetImageEditor()`, and `Uploader` to the `@craftcms/cp` import-map module, replacing the `Craft.*` globals of the same names. Importing them from there keeps a plugin bundle on the control panel’s own instances rather than bundling second copies.
- The control panel's import map now publishes `@craftcms/garnish`, so plugin bundles can import its drag-and-drop, modals and menus rather than relying on the Yii2 adapter's `window.Garnish`.
- Removed `@craftcms/ui`’s `./factory` entry point, along with `createButton()`, `createSubmitButton()`, `createPasteButton()`, and `createCopyTextPrompt()`. `<craft-button>` and `showCopyTextPrompt()` from `@craftcms/ui` should be used instead.
- `craft\web\assets\cp\CpAsset` no longer registers `Craft.js`, so front-end pages that register it no longer get `Craft.ui`, `Craft.cp`, or the other `Craft.*` globals. The Yii2 adapter’s `CraftCms\Yii2Adapter\View\LegacyAssets\CraftJsAsset` registers them, and depends on `CpAsset` itself.
- Deprecated the `Craft.LightSwitch`, `Craft.InfoIcon`, `Craft.ColorInput`, `Craft.PasswordInput`, `Craft.IconPicker`, `Craft.SlidePicker`, `Craft.SlideRuleInput`, and `Craft.Tooltip` control panel JavaScript classes, along with the `.infoicon` jQuery plugin. The corresponding `@craftcms/ui` web components should be used instead. 
- Deprecated the `Craft.SortableCheckboxSelect` control panel JavaScript class. `<craft-checkbox-select>` should be used instead. ([#20036](https://github.com/craftcms/cms/pull/20036))
- Control panel elements with a `data-icon` attribute, such as those in plugins’ templates and scripts, now show the matching SVG icon via `<craft-icon>` when `craftcms/yii2-adapter` is installed, since the legacy icon font is no longer loaded. Core control panel markup uses `<craft-icon>` instead. ([#20179](https://github.com/craftcms/cms/pull/20179))
- Added `CraftCms\Cms\Cp\CustomNavigations`, `CraftCms\Cms\Cp\NavCustomizer`, and `CraftCms\Cms\Cp\Data\NavNode`, for reading and applying control panel navigation customizations. ([#20247](https://github.com/craftcms/cms/pull/20247))
- Added `CraftCms\Cms\Cp\Navigation::getBaseTree()` and `getBaseTreeForGroup()`, which return the control panel navigation before any customization. ([#20247](https://github.com/craftcms/cms/pull/20247))
- Added the `aligned` admin table appearance (`CraftCms\Cms\Cp\Enums\TableAppearance::Aligned`), which keeps a table’s outer cells’ content flush with its edges. ([#20247](https://github.com/craftcms/cms/pull/20247))
- Admin table rows can now set `_reorderable` to `false` to stay in place without a drag handle. ([#20247](https://github.com/craftcms/cms/pull/20247))
- Settings nav items now show a custom icon’s solid version (`custom-icons/<name>`) when a setting’s `iconName` is its light version (`custom-icons/<name>-light`). ([#20247](https://github.com/craftcms/cms/pull/20247))

#### Drafts
- Deprecated `craft\services\Drafts`. `CraftCms\Cms\Element\Drafts` should be used instead.
- Deprecated `craft\events\DraftEvent`. One of the events extending `CraftCms\Cms\Element\Events\DraftEvent` should be used instead.
- Deprecated `craft\behaviors\DraftBehavior`. `CraftCms\Cms\Element\Concerns\Draftable` should be used instead.
- Removed `craft\records\Draft`. `CraftCms\Cms\Element\Models\Draft` should be used instead.

#### Elements
- `CraftCms\Cms\Element\Element::attributes()` no longer includes elements’ internal state, such as `forceSave`, `siteSettingsId`, and `trackDraftChanges`, so it’s left out of MCP tools’ results, element responses, and exports. ([#20109](https://github.com/craftcms/cms/pull/20109))
- Added `CraftCms\Cms\Element\ElementCaches` and `CraftCms\Cms\Support\Facades\ElementCaches`.
  - Deprecated `craft\services\Elements::getIsCollectingCacheInfo()`. `CraftCms\Cms\Element\ElementCaches::isCollectingCacheInfo()` should be used instead.
  - Deprecated `craft\services\Elements::startCollectingCacheInfo()`. `CraftCms\Cms\Element\ElementCaches::startCollectingCacheInfo()` should be used instead.
  - Deprecated `craft\services\Elements::collectCacheTags()`. `CraftCms\Cms\Element\ElementCaches::collectCacheTags()` should be used instead.
  - Deprecated `craft\services\Elements::setCacheExpiryDate()`. `CraftCms\Cms\Element\ElementCaches::setCacheExpiryDate()` should be used instead.
  - Deprecated `craft\services\Elements::collectCacheInfoForElement()`. `CraftCms\Cms\Element\ElementCaches::collectCacheInfoForElement()` should be used instead.
  - Deprecated `craft\services\Elements::stopCollectingCacheInfo()`. `CraftCms\Cms\Element\ElementCaches::stopCollectingCacheInfo()` should be used instead.
  - Deprecated `craft\services\Elements::invalidateAllCaches()`. `CraftCms\Cms\Element\ElementCaches::invalidateAll()` should be used instead.
  - Deprecated `craft\services\Elements::invalidateCachesForElementType()`. `CraftCms\Cms\Element\ElementCaches::invalidateForElementType()` should be used instead.
  - Deprecated `craft\services\Elements::invalidateCachesForElement()`. `CraftCms\Cms\Element\ElementCaches::invalidateForElement()` should be used instead.
- Added `CraftCms\Cms\Element\BulkOp\BulkOps`, `CraftCms\Cms\Element\BulkOp\BulkOpDeferrals`, and `CraftCms\Cms\Support\Facades\BulkOps`.
  - Deprecated `craft\services\Elements::getBulkOpKeys()`. `CraftCms\Cms\Element\BulkOp\BulkOps::activeKeys()` should be used instead.
  - Deprecated `craft\services\Elements::beginBulkOp()`. `CraftCms\Cms\Element\BulkOp\BulkOps::start()` should be used instead.
  - Deprecated `craft\services\Elements::resumeBulkOp()`. `CraftCms\Cms\Element\BulkOp\BulkOps::resume()` should be used instead.
  - Deprecated `craft\services\Elements::endBulkOp()`. `CraftCms\Cms\Element\BulkOp\BulkOps::end()` should be used instead.
  - Deprecated `craft\services\Elements::trackElementInBulkOps()`. `CraftCms\Cms\Element\BulkOp\BulkOps::trackElement()` should be used instead.
  - Deprecated `craft\services\Elements::ensureBulkOp()`. `CraftCms\Cms\Element\BulkOp\BulkOps::ensure()` should be used instead.
  - Deprecated `craft\events\BulkOpEvent::defer()`. `CraftCms\Cms\Element\BulkOp\BulkOps::defer()` should be used instead.
- Added `CraftCms\Cms\Element\ElementActivity`, `CraftCms\Cms\Element\Data\ElementActivity`, `CraftCms\Cms\Element\Enums\ElementActivityType`, and `CraftCms\Cms\Support\Facades\ElementActivity`.
  - Deprecated `craft\services\Elements::getRecentActivity()`. `CraftCms\Cms\Element\ElementActivity::getRecentActivity()` should be used instead.
  - Deprecated `craft\services\Elements::trackActivity()`. `CraftCms\Cms\Element\ElementActivity::trackActivity()` should be used instead.
- Added `CraftCms\Cms\Element\Actions\ElementAction`, `CraftCms\Cms\Element\ElementActions`, `CraftCms\Cms\Element\Contracts\DeleteActionInterface`, `CraftCms\Cms\Element\Contracts\ElementActionInterface`, `CraftCms\Cms\Element\Events\ElementActionPerformed`, `CraftCms\Cms\Element\Events\ElementActionPerforming`, `CraftCms\Cms\Http\Controllers\Elements\PerformElementActionController`, and `CraftCms\Cms\Support\Facades\ElementActions`.
- Added Laravel-native element action classes under `CraftCms\Cms\Element\Actions`, `CraftCms\Cms\Asset\Actions`, and `CraftCms\Cms\User\Actions`.
- Added `CraftCms\Cms\Element\Actions\ClientAction`, for element actions the control panel performs in the browser by dispatching a window event. Element types’ `defineActions()` and `CraftCms\Cms\Element\Events\ElementActionsResolving` handlers can return them alongside element actions. A client action’s `selectionCount` limits it to that many selected elements, as `ClientAction::compare()` takes two. ([#20272](https://github.com/craftcms/cms/pull/20272), [#20474](https://github.com/craftcms/cms/pull/20474))
- Added `CraftCms\Cms\Element\ElementExporters`, `CraftCms\Cms\Element\Contracts\ElementExporterInterface`, `CraftCms\Cms\Element\Exporters\ElementExporter`, `CraftCms\Cms\Http\Controllers\Elements\ElementIndex\ExportElementIndexController`, and `CraftCms\Cms\Support\Facades\ElementExporters`.
- Added Laravel-native element exporter classes under `CraftCms\Cms\Element\Exporters`.
- Deprecated `craft\errors\InvalidTypeException`. `CraftCms\Cms\Element\Exceptions\InvalidTypeException` should be used instead.
- Deprecated `craft\errors\UnsupportedSiteException`. `CraftCms\Cms\Element\Exceptions\UnsupportedSiteException` should be used instead.
- Deprecated `craft\base\ElementAction`, `craft\base\ElementActionInterface`, `craft\elements\actions\DeleteActionInterface`, and the legacy `craft\elements\actions\*` classes. The corresponding `CraftCms\Cms\Element\Actions\*`, `CraftCms\Cms\Asset\Actions\*`, and `CraftCms\Cms\User\Actions\*` classes should be used instead.
- Deprecated `craft\base\ElementExporter`, `craft\base\ElementExporterInterface`, and the legacy `craft\elements\exporters\*` classes. The corresponding `CraftCms\Cms\Element\Exporters\*` classes should be used instead.
- Removed the element action classes that only had client-side behavior, including the legacy `craft\elements\actions\Copy`, `Edit`, `View`, `PreviewAsset`, `CopyUrl`, `CopyReferenceTag`, `DownloadAssetFile`, `EditImage`, `MoveAssets`, `RenameFile`, `ReplaceFile`, `ShowInFolder`, `MoveToSection`, `NewChild`, `NewSiblingBefore`, and `NewSiblingAfter` classes. `CraftCms\Cms\Element\Actions\ClientAction` objects should be used instead. ([#20272](https://github.com/craftcms/cms/pull/20272))

##### Validation
Craft 6 introduces a new validation system that uses Laravel's Validator instead of Yii2's model validation.

###### Added
- Added `CraftCms\Cms\Validation\Contracts\Validatable` interface for classes that support Laravel-style validation.
- Added `CraftCms\Cms\Validation\Ruleset` abstract class for defining validation rules, messages, and preparation logic.
- Added `CraftCms\Cms\Validation\Concerns\Validates` trait for simple validation support.
- Added `CraftCms\Cms\Element\Validation\ElementRules` abstract class for defining element-specific validation rules.
- Added `CraftCms\Cms\Validation\Events\ValidationRulesResolving` event for plugins to modify element validation rules.
- Added `CraftCms\Cms\Element\Validation\Rules\ElementUriRule` for validating element URIs.
- Added element-specific ruleset classes:
  - `CraftCms\Cms\Address\Validation\AddressRules`
  - `CraftCms\Cms\Asset\Validation\AssetRules`
  - `CraftCms\Cms\Entry\Validation\EntryRules`
  - `CraftCms\Cms\User\Validation\UserRules`
  - `CraftCms\Cms\Field\Elements\ContentBlockRules`
- Added `CraftCms\Cms\Asset\Validation\Rules\AssetLocationRule` for validating asset locations.
- Added `CraftCms\Cms\User\Validation\Rules\UserPasswordRule` for validating user passwords.
- Added `CraftCms\Cms\User\Validation\Rules\UsernameRule` for validating usernames.
- Added `CraftCms\Cms\Validation\Rules\UniqueCaseInsensitiveRule` for case-insensitive unique validation.
- Added `CraftCms\Cms\Validation\Rules\DisallowMb4` for disallowing 4-byte UTF-8 characters.
- Added `CraftCms\Cms\Validation\Rules\MoneyRule` for validating money values.

###### Changed
- `FieldInterface::getElementValidationRules()` has been replaced by `FieldInterface::getElementRules()` which returns rules in Laravel's validation format.
- Added `FieldInterface::prepareForElementValidation()` for preparing field values before validation.
- Validation rules are now defined as Laravel-style arrays (e.g., `['required', 'string', 'max:255']`).

###### Deprecations
- Deprecated `craft\base\Model::hasErrors()`. Use `->errors()->has($attribute)` or `->errors()->isNotEmpty()` instead.
- Deprecated `craft\base\Model::getErrors()`. Use `->errors()->get($attribute)` or `->errors()->getMessages()` instead.
- Deprecated `craft\base\Model::addErrors()`. Use `->errors()->add($attribute, $message)` instead.
- Deprecated `craft\base\Model::clearErrors()`. Use `->errors()->forget()` instead.
- Deprecated `\craft\records\ContentBlock`. `\CraftCms\Cms\Field\Models\ContentBlock` should be used instead.
- Deprecated `\craft\records\Element`. `\CraftCms\Cms\Element\Models\Element` should be used instead.
- Deprecated `\craft\records\Element_SiteSettings`. `\CraftCms\Cms\Element\Models\ElementSiteSettings` should be used instead.

#### ElementSources
- Deprecated `craft\services\ElementSources`. `CraftCms\Cms\Element\ElementSources` should be used instead.
- Deprecated `craft\events\DefineSourceSortOptionsEvent`. `CraftCms\Cms\Element\Events\ElementSourceSortOptionsResolving` should be used instead.
- Deprecated `craft\events\DefineSourceTableAttributesEvent`. `CraftCms\Cms\Element\Events\ElementSourceTableAttributesResolving` should be used instead.
- Element source headings can now have a `handle`, which gives their control panel navigation items stable IDs. ([#20247](https://github.com/craftcms/cms/pull/20247))

#### Element Queries
- Added `CraftCms\Cms\Element\Element::query()`. Static calls to element classes that aren’t macros, such as `Entry::section('news')`, return a new element query, as they do on Eloquent models. ([#20450](https://github.com/craftcms/cms/pull/20450))
- Added `CraftCms\Cms\Element\Queries\ElementQuery::toBase()`, which returns a base query builder with the query’s params applied. Element queries can be passed to Laravel query builder methods that take a subquery, such as `whereIn()`, `whereExists()`, and `joinSub()`. ([#20450](https://github.com/craftcms/cms/pull/20450))
- Deprecated `craft\elements\db\ElementRelationParamParser`. `CraftCms\Cms\Database\ElementRelationParamFilter` should be used instead.
- Deprecated `craft\elements\db\NestedElementQueryInterface`. `CraftCms\Cms\Element\Queries\Contracts\NestedElementQueryInterface` should be used instead.
- Deprecated `craft\elements\db\NestedElementQueryTrait`. `CraftCms\Cms\Element\Queries\Concerns\QueriesNestedElements` should be used instead.
- Deprecated `craft\elements\db\OrderByPlaceholderExpression`. `CraftCms\Cms\Database\Expressions\OrderByPlaceholderExpression` should be used instead.
- Deprecated `\craft\elements\db\AddressQuery`. `\CraftCms\Cms\Element\Queries\AddressQuery` should be used instead.
- Deprecated `\craft\elements\db\AssetQuery` `\CraftCms\Cms\Element\Queries\AssetQuery` should be used instead.
- Deprecated `\craft\elements\db\ContentBlockQuery` `\CraftCms\Cms\Element\Queries\ContentBlockQuery` should be used instead.
- Deprecated `\craft\elements\db\ElementQuery` `\CraftCms\Cms\Element\Queries\ElementQuery` should be used instead.
- Deprecated `\craft\elements\db\ElementQueryInterface`
- Deprecated `\craft\elements\db\EntryQuery` `\CraftCms\Cms\Element\Queries\EntryQuery` should be used instead.
- Deprecated `\craft\elements\db\UserQuery` `\CraftCms\Cms\Element\Queries\UserQuery` should be used instead.
- Removed `craft\elements\db\ElementQuery::beforePrepare()`. `CraftCms\Cms\Element\Queries\ElementQuery::elementQueryBeforeQuery()` should be overridden instead. ([#19838](https://github.com/craftcms/cms/pull/19838))
- Removed `craft\elements\db\ElementQuery::joinElementTable()`. Element queries should now declare their element table via the `$table` property, which is joined automatically. ([#19838](https://github.com/craftcms/cms/pull/19838))
- Removed `craft\elements\db\ElementQuery::$subQuery`. Element queries are now a single query, so joins and conditions should be applied to `$query`. ([#19838](https://github.com/craftcms/cms/pull/19838))

#### Entries & Entry Types
- Updated entry type table pagination to return Laravel-style pagination metadata and use the `pageTrigger` query parameter.
- Deprecated `craft\services\Entries`. `CraftCms\Cms\Entry\Entries` and `CraftCms\Cms\Entry\EntryTypes` should be used instead.
- Deprecated `craft\models\EntryType`. `CraftCms\Cms\Entry\Data\EntryType` should be used instead.
- Deprecated `craft\records\EntryType`. `CraftCms\Cms\Entry\Models\EntryType` should be used instead.
- Deprecated `craft\records\Entry`. `CraftCms\Cms\Entry\Models\Entry` should be used instead.
- Deprecated `craft\errors\EntryTypeNotFoundException`. `CraftCms\Cms\Entry\Exceptions\EntryTypeNotFoundException` should be used instead.
- Deprecated `craft\events\EntryTypeEvent`. One of these should be used instead:
  - `craft\services\Entries::EVENT_BEFORE_DELETE_ENTRY_TYPE` => `CraftCms\Cms\Entry\Events\EntryTypeDeleting`
  - `craft\services\Entries::EVENT_BEFORE_APPLY_ENTRY_TYPE_DELETE` => `CraftCms\Cms\Entry\Events\EntryTypeDeletionApplying`
  - `craft\services\Entries::EVENT_AFTER_DELETE_ENTRY_TYPE` => `CraftCms\Cms\Entry\Events\EntryTypeDeleted`
  - `craft\services\Entries::EVENT_BEFORE_SAVE_ENTRY_TYPE` => `CraftCms\Cms\Entry\Events\EntryTypeSaving`
  - `craft\services\Entries::EVENT_AFTER_SAVE_ENTRY_TYPE` => `CraftCms\Cms\Entry\Events\EntryTypeSaved`
- Removed `craft\controllers\EntriesController`. The following controllers now implement this functionality:
  - `CraftCms\Cms\Http\Controllers\Entries\CreateEntryController`
  - `CraftCms\Cms\Http\Controllers\Entries\EntriesIndexController`
  - `CraftCms\Cms\Http\Controllers\Entries\MoveEntryToSectionController`
  - `CraftCms\Cms\Http\Controllers\Entries\StoreEntryController`
- Removed `craft\controllers\EntryTypesController` in favor of `CraftCms\Cms\Http\Controllers\Settings\EntryTypesController`
- Removed `craft\console\controllers\EntryTypesController` in favor of:
  - `CraftCms\Cms\Entry\Commands\MergeEntryTypesCommand`

#### Fields
- Added `CraftCms\Cms\Field\Contracts\FieldInterface::uiErrors()`, which fields that show nested elements’ fields, such as Matrix and Content Block fields, can use to show the nested elements’ validation errors on those fields in the element editor. ([#20522](https://github.com/craftcms/cms/pull/20522))
- Updated field index pagination to return Laravel-style pagination metadata and use the configured `pageTrigger` query parameter.
- Added `CraftCms\Cms\Field\Concerns\ProvidesAssetSettings`, which gives fields that select or upload assets, such as rich text editors, the Markdown field’s “Available Volumes”, “Show unpermitted volumes”, “Selectable Assets Condition”, and “Upload Volume” settings, and resolves them into the asset sources, selection condition, and upload folder for the field’s input. ([#20521](https://github.com/craftcms/cms/pull/20521))
- Removed `craft\controllers\FieldsController` in favor of `CraftCms\Cms\Http\Controllers\FieldsController`.
- Removed `craft\controllers\MatrixController`. `CraftCms\Cms\Http\Controllers\MatrixController` should be used instead.
- Removed `craft\controllers\RelationalFieldsController`. `CraftCms\Cms\Http\Controllers\RelationalFieldsController` should be used instead.
- Deprecated `craft\errors\InvalidFieldException`. `CraftCms\Cms\Field\Exceptions\InvalidFieldException` should be used instead.
- Deprecated `craft\fields\data\ColorData`. `CraftCms\Cms\Field\Data\ColorData` should be used instead.
- Deprecated `craft\fields\data\IconData`. `CraftCms\Cms\Field\Data\IconData` should be used instead.
- Deprecated `craft\fields\data\JsonData`. `CraftCms\Cms\Field\Data\JsonData` should be used instead.
- Deprecated `craft\fields\data\LinkData`. `CraftCms\Cms\Field\Data\LinkData` should be used instead.
- Deprecated `craft\fields\data\MultiOptionsFieldData`. `CraftCms\Cms\Field\Data\MultiOptionsFieldData` should be used instead.
- Deprecated `craft\fields\data\OptionData`. `CraftCms\Cms\Field\Data\OptionData` should be used instead.
- Deprecated `craft\fields\data\SingleOptionFieldData`. `CraftCms\Cms\Field\Data\SingleOptionFieldData` should be used instead.
- Deprecated `craft\fields\linktypes\Asset`. `CraftCms\Cms\Field\LinkTypes\Asset` should be used instead.
- Deprecated `craft\fields\linktypes\BaseElementLinkType`. `CraftCms\Cms\Field\LinkTypes\BaseElementLinkType` should be used instead.
- Deprecated `craft\fields\linktypes\BaseLinkType`. `CraftCms\Cms\Field\LinkTypes\BaseLinkType` should be used instead.
- Deprecated `craft\fields\linktypes\BaseTextLinkType`. `CraftCms\Cms\Field\LinkTypes\BaseTextLinkType` should be used instead.
- Deprecated `craft\fields\linktypes\Category`, which is now provided by the Yii adapter. Categories should be converted to entries with `php craft entrify/categories`.
- Deprecated `craft\fields\linktypes\Email`. `CraftCms\Cms\Field\LinkTypes\Email` should be used instead.
- Deprecated `craft\fields\linktypes\Entry`. `CraftCms\Cms\Field\LinkTypes\Entry` should be used instead.
- Deprecated `craft\fields\linktypes\Phone`. `CraftCms\Cms\Field\LinkTypes\Phone` should be used instead.
- Deprecated `craft\fields\linktypes\Sms`. `CraftCms\Cms\Field\LinkTypes\Sms` should be used instead.
- Deprecated `craft\fields\linktypes\Url`. `CraftCms\Cms\Field\LinkTypes\Url` should be used instead.
- Deprecated `craft\fields\Addresses`. `CraftCms\Cms\Field\Addresses` should be used instead.
- Deprecated `craft\fields\Assets`. `CraftCms\Cms\Field\Assets` should be used instead.
- Deprecated `craft\fields\BaseOptionsField`. `CraftCms\Cms\Field\BaseOptionsField` should be used instead.
- Deprecated `craft\fields\BaseRelationField`. `CraftCms\Cms\Field\BaseRelationField` should be used instead.
- Deprecated `craft\fields\ButtonGroup`. `CraftCms\Cms\Field\ButtonGroup` should be used instead.
- Deprecated `craft\fields\Categories`, which is now provided by the Yii adapter. `php craft entrify/categories` converts category groups to sections, and Categories fields to Entries fields.
- Deprecated `craft\fields\Checkboxes`. `CraftCms\Cms\Field\Checkboxes` should be used instead.
- Deprecated `craft\fields\Color`. `CraftCms\Cms\Field\Color` should be used instead.
- Deprecated `craft\fields\ContentBlock`. `CraftCms\Cms\Field\ContentBlock` should be used instead.
- Deprecated `craft\fields\Country`. `CraftCms\Cms\Field\Country` should be used instead.
- Deprecated `craft\fields\Date`. `CraftCms\Cms\Field\Date` should be used instead.
- Deprecated `craft\fields\Dropdown`. `CraftCms\Cms\Field\Dropdown` should be used instead.
- Deprecated `craft\fields\Email`. `CraftCms\Cms\Field\Email` should be used instead.
- Deprecated `craft\fields\Entries`. `CraftCms\Cms\Field\Entries` should be used instead.
- Deprecated `craft\fields\Icon`. `CraftCms\Cms\Field\Icon` should be used instead.
- Deprecated `craft\fields\Json`. `CraftCms\Cms\Field\Json` should be used instead.
- Deprecated `craft\fields\Lightswitch`. `CraftCms\Cms\Field\Lightswitch` should be used instead.
- Deprecated `craft\fields\Link`. `CraftCms\Cms\Field\Link` should be used instead.
- Deprecated `craft\fields\Matrix`. `CraftCms\Cms\Field\Matrix` should be used instead.
- Deprecated `craft\fields\MissingField`. `CraftCms\Cms\Field\MissingField` should be used instead.
- Deprecated `craft\fields\Money`. `CraftCms\Cms\Field\Money` should be used instead.
- Deprecated `craft\fields\MultiSelect`. `CraftCms\Cms\Field\MultiSelect` should be used instead.
- Deprecated `craft\fields\Number`. `CraftCms\Cms\Field\Number` should be used instead.
- Deprecated `craft\fields\PlainText`. `CraftCms\Cms\Field\PlainText` should be used instead.
- Deprecated `craft\fields\RadioButtons`. `CraftCms\Cms\Field\RadioButtons` should be used instead.
- Deprecated `craft\fields\Range`. `CraftCms\Cms\Field\Range` should be used instead.
- Deprecated `craft\fields\Table`. `CraftCms\Cms\Field\Table` should be used instead.
- Deprecated `craft\fields\Tags`, which is now provided by the Yii adapter. `php craft entrify/tags` converts tag groups to sections, and Tags fields to Entries fields.
- Deprecated `craft\fields\Time`. `CraftCms\Cms\Field\Time` should be used instead.
- Deprecated `craft\fields\Url`. `CraftCms\Cms\Field\Link` should be used instead.
- Deprecated `craft\fields\Users`. `CraftCms\Cms\Field\Users` should be used instead.
- Deprecated `craft\services\Fields`. `CraftCms\Cms\Field\Fields` should be used instead.
- Deprecated `craft\base\CrossSiteCopyableFieldInterface`, which no longer has any effect. Field values are copied between sites on the Compare screen, for fields whose UI controls implement `CraftCms\Cms\Ui\Contracts\ReadableValueControl` and `CraftCms\Cms\Ui\Contracts\WritableValueControl`. ([#20384](https://github.com/craftcms/cms/pull/20384))
- Craft’s field types, other than relation fields, no longer implement Craft 5’s `inputHtml()` methods, and link types no longer have an `inputHtml()` method. Built-in fields render through `uiControl()`, so calling `getInputHtml()` or `getInlineInputHtml()` on them through the Yii adapter no longer returns their input. Plugin fields that extend a built-in field type render its UI control in element edit forms, unless they implement their own `inputHtml()`, `getInputHtml()`, or `getInlineInputHtml()`. ([#20518](https://github.com/craftcms/cms/pull/20518))

#### GQL
- Deprecated `\craft\records\GqlSchema`. `\CraftCms\Cms\Gql\Models\GqlSchema` should be used instead.
- Deprecated `\craft\records\GqlToken`. `\CraftCms\Cms\Gql\Models\GqlToken` should be used instead.

#### HTTP
- Deprecated `craft\filters\BasicHttpAuthLogin`. Use the `auth.basic` middleware instead. (see https://laravel.com/docs/12.x/authentication#http-basic-authentication)
- Deprecated `craft\filters\BasicHttpAuthStatic`. Use the `auth.basic` middleware instead. (see https://laravel.com/docs/12.x/authentication#http-basic-authentication)
- Deprecated `craft\filters\BasicHttpAuthTrait`. Use the `auth.basic` middleware instead. (see https://laravel.com/docs/12.x/authentication#http-basic-authentication)
- Deprecated `craft\filters\Cors`. Use Laravel's CORS settings instead. (see https://laravel.com/docs/12.x/routing#cors)
- Deprecated `craft\filters\Headers`. Use Laravel middleware instead. (see https://laravel.com/docs/middleware)
- Deprecated `craft\filters\ConditionalFilterTrait`.
- Deprecated `craft\filters\SiteFilterTrait`.
- Deprecated `craft\filters\UtilityAccess`.
- Removed `craft\controllers\AppController::actionLicensingIssues()`. `CraftCms\Cms\Http\Middleware\EnforceLicenses` should be used instead.
- Removed `craft\controllers\AppController::actionHealthCheck()`. `CraftCms\Cms\Http\Controllers\App\HealthCheckController` should be used instead.
- Removed `craft\controllers\AppController::actionGetCpAlerts()` and `actionShunCpAlert()`. `CraftCms\Cms\Http\Controllers\App\CpAlertsController` should be used instead.
- Removed `craft\controllers\AppController::actionIconPickerOptions()`. Use `CraftCms\Cms\Http\Controllers\IconController::pickerOptions()` instead.
- Removed `craft\controllers\AppController::actionSetLicenseShunCookie()`. `CraftCms\Cms\Http\Controllers\App\LicensesController::setShunCookie()` should be used instead.
- Removed `craft\controllers\AppController::actionGetPluginLicenseInfo()` and `actionUpdatePluginLicense()`. `CraftCms\Cms\Http\Controllers\App\PluginsController` should be used instead.
- Removed `craft\controllers\AppController::actionBrokenImage()`. `CraftCms\Cms\Http\Middleware\ShowBrokenImage` should be used instead.
- Removed `craft\controllers\AppController::actionRenderElements()` and `actionRenderComponents()`. `CraftCms\Cms\Http\Controllers\App\RenderController` should be used instead.
- Removed `craft\controllers\NotFoundController`. Laravel's exception handling should be used instead.
- Removed the header-setting logic in `yii2-adapter\legacy\web\Application`. The new `\CraftCms\Cms\Http\Middleware\SetHeaders` middleware handles this functionality.
- Removed the licensing issues screen logic in `yii2-adapter\legacy\web\Application`. The new `\CraftCms\Cms\Http\Middleware\EnforceLicenses` middleware handles this functionality.
- Removed `craft\controllers\AppController::actionTryEdition()` and `actionSwitchToLicensedEdition()` in favor of `CraftCms\Cms\Http\Controllers\EditionController`.

#### Mail
- Added `CraftCms\Cms\Email\Commands\SendTestMailCommand`.
- Added `CraftCms\Cms\Email\Mailables\CraftMailable`, a base mailable class that automatically applies project config email settings (from, replyTo, mailer) with site-specific overrides.
- Added `CraftCms\Cms\SystemMessage\Mailables\SystemMessageMailable`.
- Deprecated `Craft::$app->getMailer()`. Laravel mailers/drivers and `CraftCms\Cms\SystemMessage\SystemMessages::mailable()` should be used instead.
- Deprecated `craft\mail\Mailer`. Laravel mailers/drivers and `CraftCms\Cms\SystemMessage\SystemMessages::mailable()` should be used instead.
- Deprecated `craft\helpers\MailerHelper`. Laravel mail configuration and drivers should be used instead.
- Deprecated `craft\mail\Mailer::$template`, `craft\mail\Mailer::$siteOverrides`, `craft\models\MailSettings::$template`, and `craft\models\MailSettings::$siteOverrides`. Laravel mailable views and environment-specific Laravel mailers should be used instead.

#### Migrations
- Deprecated `craft\db\Migration`. `CraftCms\Cms\Database\Migration` should be used instead.
- Deprecated `craft\db\MigrationManager`
- Removed `craft\helpers\MigrationHelper` as it was deprecated since 4.0.0.
- Removed `craft\console\controllers\InstallController` in favor of:
  - `CraftCms\Cms\Console\Commands\Install\InstallCommand`
  - `CraftCms\Cms\Console\Commands\Install\InstallCheckCommand`
- Removed `craft\console\controllers\MigrateController` in favor of:
  - `CraftCms\Cms\Database\Commands\MigrateCommand`
- Removed `craft\console\controllers\UpController` in favor of:
  - `CraftCms\Cms\Console\Commands\UpCommand`

#### Request
- Added `Request::isPreview()` macro for detecting preview requests via `x-craft-preview` or `x-craft-live-preview` parameters.
- Added `Request::isCpRequest()`, `Request::isSiteRequest()`, `Request::isActionRequest()`, `Request::actionSegments()`, `Request::actionSegmentsToRoute()`, `Request::duplicateWithUri()`, `Request::getToken()`, and `Request::getSigned()` macros.

#### Security
- Added `CraftCms\Cms\Support\Security`.
- Added `CraftCms\Cms\Support\Facades\Security`.
- Added `CraftCms\Cms\Http\Middleware\AddLogContext`.
- Deprecated `Craft::$app->getSecurity()` in favor of Laravel's Hash and Crypt facades, or `CraftCms\Cms\Support\Facades\Security`.

#### Updates
The `craft\services\Updates` internal service has been removed. `CraftCms\Cms\Update\Updates` should be used instead.

Moved the following controllers:
- `craft\controllers\ConfigSyncController` => `CraftCms\Cms\Http\Controllers\ConfigSyncController`
- `craft\controllers\InstallController` => `CraftCms\Cms\Http\Controllers\InstallController`
- `craft\controllers\MigrateController` => `CraftCms\Cms\Http\Controllers\MigrateController`
- `craft\controllers\PluginStoreController` => `CraftCms\Cms\Http\Controllers\PluginStore\PluginStoreController`
- `craft\controllers\PluginStore\InstallController` => `CraftCms\Cms\Http\Controllers\PluginStore\InstallController`
- `craft\controllers\PluginStore\RemoveController` => `CraftCms\Cms\Http\Controllers\PluginStore\RemoveController`
- `craft\controllers\UpdaterController` => `CraftCms\Cms\Http\Controllers\Updates\UpdaterController`
- `craft\controllers\UpdatesController` => `CraftCms\Cms\Http\Controllers\Updates\UpdatesController`
- `craft\console\controllers\UpdateController` in favor of these commands:
  - `CraftCms\Cms\Update\Commands\UpdateCommand`
  - `CraftCms\Cms\Update\Commands\ComposerInstallCommand`
  - `CraftCms\Cms\Update\Commands\InfoCommand`

###### Deprecations & removals
- Deprecated `craft\helpers\Update`. The only method was `checkPhpConstraint` which is now available on `CraftCms\Cms\Support\PHP::checkConstraint()`
- Removed `craft\helpers\Install`. `CraftCms\Cms\Site\Concerns\SiteDefaults` should be used instead.
- Removed `craft\events\UpdateReleaseEvent` in favor of `CraftCms\Cms\Update\Events\CriticalUpdateReleased`
- Removed `craft\models\Update`. `CraftCms\Cms\Update\Data\Update` should be used instead.
- Removed `craft\models\UpdateRelease`. `CraftCms\Cms\Update\Data\UpdateRelease` should be used instead.
- Removed `craft\models\Updates`. `CraftCms\Cms\Update\Data\Updates` should be used instead.

##### Users
- Removed `craft\console\controllers\UsersController` in favor of the following commands (signatures are the same):
  - `CraftCms\Cms\User\Commands\ActivationUrlCommand`
  - `CraftCms\Cms\User\Commands\CreateCommand`
  - `CraftCms\Cms\User\Commands\DeleteCommand`
  - `CraftCms\Cms\User\Commands\ImpersonateCommand`
  - `CraftCms\Cms\User\Commands\ListAdminsCommand`
  - `CraftCms\Cms\User\Commands\LogoutAllCommand`
  - `CraftCms\Cms\User\Commands\PasswordResetUrlCommand`
  - `CraftCms\Cms\User\Commands\Remove2faCommand`
  - `CraftCms\Cms\User\Commands\SetPasswordCommand`
  - `CraftCms\Cms\User\Commands\UnlockCommand`

#### Project Config
- Deprecated `craft\services\ProjectConfig`. `CraftCms\Cms\ProjectConfig\ProjectConfig` should be used instead.
- Removed `craft\controllers\ProjectConfigController` in favor of `CraftCms\Cms\Http\Controllers\Utilities\ProjectConfigController`
- Removed `craft\console\controllers\PcController` & `craft\console\controllers\ProjectConfigController` in favor of the following commands:
  - `CraftCms\Cms\ProjectConfig\Commands\ApplyCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\DiffCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\ExportCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\GetCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\RebuildCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\RemoveCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\SetCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\TouchCommand`
  - `CraftCms\Cms\ProjectConfig\Commands\WriteCommand`
  - All commands can be called using either `php craft project-config` or `php craft pc`
- Deprecated `craft\events\ConfigEvent` in favor of the following events:
  - `CraftCms\Cms\ProjectConfig\Events\ProjectConfigItemAdding`
  - `CraftCms\Cms\ProjectConfig\Events\ItemAdded`
  - `CraftCms\Cms\ProjectConfig\Events\ProjectConfigItemUpdated`
  - `CraftCms\Cms\ProjectConfig\Events\ItemUpdated`
  - `CraftCms\Cms\ProjectConfig\Events\ProjectConfigItemRemoved`
  - `CraftCms\Cms\ProjectConfig\Events\ItemRemoved`
- Deprecated `craft\services\ProjectConfig::EVENT_AFTER_APPLY_CHANGES`
  - Added `CraftCms\Cms\ProjectConfig\Events\ChangesApplied`
- Deprecated `craft\services\ProjectConfig::EVENT_AFTER_WRITE_YAML_FILES`
- Added `CraftCms\Cms\ProjectConfig\Events\YamlFilesWritten`
- Deprecated `craft\services\ProjectConfig::EVENT_REBUILD`
  - Added `CraftCms\Cms\ProjectConfig\Events\ProjectConfigRebuilt`
- Removed `craft\errors\BusyResourceException` in favor of `CraftCms\Cms\ProjectConfig\Exceptions\BusyResourceException`
- Removed `craft\errors\StaleResourceException` in favor of `CraftCms\Cms\ProjectConfig\Exceptions\StaleResourceException`
- Added `CraftCms\Cms\ProjectConfig\Exceptions\ReadonlyException`
- Removed `craft\models\ProjectConfigData` in favor of `CraftCms\Cms\ProjectConfig\Data\ProjectConfigData`
- Removed `craft\models\ReadOnlyProjectConfigData` in favor of `CraftCms\Cms\ProjectConfig\Data\ReadOnlyProjectConfigData`
- Deprecated `craft\helpers\ProjectConfig`. `CraftCms\Cms\ProjectConfig\ProjectConfigHelper` should be used instead.

#### Revisions
- Deprecated `craft\services\Revisions`. `CraftCms\Cms\Element\Revisions` should be used instead.
- Deprecated `craft\events\RevisionEvent`. One of the events extending `CraftCms\Cms\Element\Events\RevisionEvent` should be used instead.
- Deprecated `craft\behaviors\RevisionBehavior`. `CraftCms\Cms\Element\Concerns\Revisionable` should be used instead.
- Removed `craft\records\Revision`. `CraftCms\Cms\Element\Models\Revision` should be used instead.

#### Routes
- Deprecated `craft\services\Routes`. `CraftCms\Cms\Route\Routes` should be used instead.
- Added `CraftCms\Cms\Route\RedirectRule` and `CraftCms\Cms\Route\Events\Redirecting`, the Laravel equivalents of `craft\web\RedirectRule` and `craft\web\ErrorHandler::EVENT_BEFORE_REDIRECT`, which still work. ([#20448](https://github.com/craftcms/cms/pull/20448))

#### Search
- Added `CraftCms\Cms\Support\Facades\Search`.
- Deprecated `craft\services\Search`. `CraftCms\Cms\Search\Search` should be used instead.
- Deprecated `Craft::$app->getSearch()`. `CraftCms\Cms\Support\Facades\Search` or `app(CraftCms\Cms\Search\Search::class)` should be used instead.
- Deprecated `craft\search\SearchQuery`. `CraftCms\Cms\Search\SearchQuery` should be used instead.
- Deprecated `craft\search\SearchQueryTerm`. `CraftCms\Cms\Search\SearchQueryTerm` should be used instead.
- Deprecated `craft\search\SearchQueryTermGroup`. `CraftCms\Cms\Search\SearchQueryTermGroup` should be used instead.
- Deprecated `craft\events\SearchEvent` in favor of the following new events:
  - `craft\services\Search::EVENT_BEFORE_SEARCH` => `CraftCms\Cms\Search\Events\SearchStarting`
  - `craft\services\Search::EVENT_AFTER_SEARCH` => `CraftCms\Cms\Search\Events\SearchScoresResolving` and `CraftCms\Cms\Search\Events\SearchPerformed`
  - `craft\services\Search::EVENT_BEFORE_SCORE_RESULTS` => `CraftCms\Cms\Search\Events\SearchResultsResolving` and `CraftCms\Cms\Search\Events\SearchScoresResolving`
- Deprecated `craft\events\IndexKeywordsEvent`. `CraftCms\Cms\Search\Events\KeywordsIndexing` should be used instead.

#### Sections
- Updated section index pagination to return Laravel-style pagination metadata and use the configured `pageTrigger` query parameter.
- Deprecated the section related methods in `craft\services\Entries`. `CraftCms\Cms\Section\Sections` should be used instead.
- Deprecated `craft\models\Section`. `CraftCms\Cms\Section\Data\Section` should be used instead.
- Deprecated `craft\records\Section`. `CraftCms\Cms\Section\Models\Section` should be used instead.
- Deprecated `craft\models\Section_SiteSettings`. `CraftCms\Cms\Section\Data\SectionSiteSettings` should be used instead.
- Deprecated `craft\records\Section_SiteSettings`. `CraftCms\Cms\Section\Models\SectionSiteSettings` should be used instead.
- Deprecated `craft\events\SectionEvent`. One of these should be used instead:
  - `craft\services\Entries::EVENT_BEFORE_DELETE_SECTION` => `CraftCms\Cms\Section\Events\SectionDeleting`
  - `craft\services\Entries::EVENT_BEFORE_APPLY_SECTION_DELETE` => `CraftCms\Cms\Section\Events\SectionDeletionApplying`
  - `craft\services\Entries::EVENT_AFTER_DELETE_SECTION` => `CraftCms\Cms\Section\Events\SectionDeleted`
  - `craft\services\Entries::EVENT_BEFORE_SAVE_SECTION` => `CraftCms\Cms\Section\Events\SectionSaving`
  - `craft\services\Entries::EVENT_AFTER_SAVE_SECTION` => `CraftCms\Cms\Section\Events\SectionSaved`
- Removed `craft\controllers\SectionsController` in favor of `CraftCms\Cms\Http\Controllers\Settings\SectionsController`
- Removed `craft\console\controllers\SectionsController` in favor of:
  - `CraftCms\Cms\Section\Commands\CreateCommand`
  - `CraftCms\Cms\Section\Commands\DeleteCommand`
- Added `CraftCms\Cms\Section\Enums\DefaultPlacement`
- Added `CraftCms\Cms\Section\Enums\SectionType`
- Deprecated `craft\errors\SectionNotFoundException`. `CraftCms\Cms\Section\Exceptions\SectionNotFoundException` should be used instead.

#### Sites
- Deprecated `craft\services\Sites`. `CraftCms\Cms\Site\Sites` should be used instead.
- Deprecated `craft\models\Site`. `CraftCms\Cms\Site\Data\Site` should be used instead.
- Deprecated `craft\models\SiteGroup`. `CraftCms\Cms\Site\Data\SiteGroup` should be used instead.
- Deprecated `craft\records\Site`. `CraftCms\Cms\Site\Models\Site` should be used instead.
- Deprecated `craft\records\SiteGroup`. `CraftCms\Cms\Site\Models\SiteGroup` should be used instead.
- Deprecated `craft\events\SiteEvent`. One of `CraftCms\Cms\Site\Events\*` should be used instead.
- Deprecated `craft\events\DeleteSiteEvent`. One of `CraftCms\Cms\Site\Events\SiteDeleting` or `CraftCms\Cms\Site\Events\SiteDeleted` should be used instead.
- Deprecated `craft\events\ReorderSitesEvent`. One of `CraftCms\Cms\Site\Events\SitesReordering` or `CraftCms\Cms\Site\Events\SitesReordered` should be used instead.
- Deprecated `craft\events\SiteGroupEvent`. One of `CraftCms\Cms\Site\Events\*` should be used instead.
- Deprecated `craft\errors\SiteNotFoundException`. `CraftCms\Cms\Site\Exceptions\SiteNotFoundException` should be used instead.
- Deprecated `craft\errors\SiteGroupNotFoundException`.
- Removed `craft\controllers\SitesController` in favor of:
  - `CraftCms\Cms\Http\Controllers\Settings\SitesController`
  - `CraftCms\Cms\Http\Controllers\Settings\SiteGroupsController`

#### Structures
- Deprecated `craft\services\Structures`. `CraftCms\Cms\Structure\Structures` should be used instead.
- Deprecated `craft\models\Structure`. `CraftCms\Cms\Structure\Data\Structure` should be used instead.
- Deprecated `craft\records\Structure`. `CraftCms\Cms\Structure\Models\Structure` should be used instead.
- Deprecated `craft\records\StructureElement`. `CraftCms\Cms\Structure\Models\StructureElement` should be used instead.
- Replaced `craft\controllers\StructuresController`. `CraftCms\Cms\Http\Controllers\StructuresController`.
- Replaced structure related commands in `craft\console\controllers\RepairController` with:
  - `CraftCms\Cms\Structure\Commands\RepairSectionStructureCommand`
  - `CraftCms\Yii2Adapter\Console\RepairCategoryGroupStructureCommand`, provided by the Yii adapter

#### System Messages
- Deprecated `craft\services\SystemMessages`. `CraftCms\Cms\SystemMessage\SystemMessages` should be used instead.
- Deprecated `craft\models\SystemMessage` and `craft\records\SystemMessage`. `CraftCms\Cms\SystemMessage\Models\SystemMessage` should be used instead.
- Replaced `craft\controllers\SystemMessagesController` with `CraftCms\Cms\Http\Controllers\Utilities\SystemMessagesController`
- System messages can now list the Twig variables they’re rendered with via a `variables` attribute, which the System Messages utility suggests while editing. Added `CraftCms\Cms\SystemMessage\SystemMessages::getTemplateVariables()`. ([#19946](https://github.com/craftcms/cms/pull/19946))

#### Tokens
- Deprecated `craft\services\Tokens`. `CraftCms\Cms\RouteToken\RouteTokens` should be used instead.
- Deprecated `craft\records\Token`. `CraftCms\Cms\RouteToken\Model\RouteToken` should be used instead.

#### Twig
- Added `CraftCms\Cms\Twig\Twig` service for managing Twig environments, replacing the Twig management logic previously in `craft\web\View`.
- Added `CraftCms\Cms\View\TemplateManager` and the `CraftCms\Cms\Support\Facades\Template` facade for rendering templates, replacing the rendering logic previously in `craft\web\View`.
- Added `CraftCms\Cms\View\PageLifecycle` for managing the page rendering lifecycle (head/body placeholder replacement), replacing the page lifecycle logic previously in `craft\web\View`.
- Added `CraftCms\Cms\Support\Facades\Twig` facade, resolving to `CraftCms\Cms\Twig\Twig`.
- Added `CraftCms\Cms\Twig\Environment`, moved from `craft\web\twig\Environment`.
- Added `CraftCms\Cms\View\TemplateResolver`.
- Added `CraftCms\Cms\Twig\TemplateLoader`.
- Added `CraftCms\Cms\Twig\Exceptions\TemplateLoaderException`.
- Added helper functions in the `CraftCms\Cms` namespace: `template()`, `sandboxedTemplate()`, `pageTemplate()`, `renderString()`, `renderSandboxedString()`, `renderObjectTemplate()`, `renderSandboxedObjectTemplate()`.
- Deprecated `craft\web\View::getTwig()`. `CraftCms\Cms\Twig\Twig::get()` should be used instead.
- Deprecated `craft\web\View::setTwig()`. `CraftCms\Cms\Twig\Twig::set()` should be used instead.
- Deprecated `craft\web\View::createTwig()`. `CraftCms\Cms\Twig\Twig::create()` should be used instead.
- Deprecated `craft\web\View::registerCpTwigExtension()`. `CraftCms\Cms\Twig\Twig::registerExtension()` should be used instead.
- Deprecated `craft\web\View::registerSiteTwigExtension()`. `CraftCms\Cms\Twig\Twig::registerExtension()` should be used instead.
- Deprecated `craft\web\View::registerTwigExtension()`. `CraftCms\Cms\Twig\Twig::registerExtension()` should be used instead.
- Deprecated `craft\web\View::renderTemplate()`. `CraftCms\Cms\View\TemplateManager::renderTemplate()` or the `template()` helper should be used instead.
- Deprecated `craft\web\View::renderSandboxedTemplate()`. `CraftCms\Cms\View\TemplateManager::renderSandboxedTemplate()` or the `sandboxedTemplate()` helper should be used instead.
- Deprecated `craft\web\View::renderPageTemplate()`. `CraftCms\Cms\View\TemplateManager::renderPageTemplate()` or the `pageTemplate()` helper should be used instead.
- Deprecated `craft\web\View::renderString()`. `CraftCms\Cms\View\TemplateManager::renderString()` or the `renderString()` helper should be used instead.
- Deprecated `craft\web\View::renderSandboxedString()`. `CraftCms\Cms\View\TemplateManager::renderSandboxedString()` or the `renderSandboxedString()` helper should be used instead.
- Deprecated `craft\web\View::renderObjectTemplate()`. `CraftCms\Cms\View\TemplateManager::renderObjectTemplate()` or the `renderObjectTemplate()` helper should be used instead.
- Deprecated `craft\web\View::renderSandboxedObjectTemplate()`. `CraftCms\Cms\View\TemplateManager::renderSandboxedObjectTemplate()` or the `renderSandboxedObjectTemplate()` helper should be used instead.
- Deprecated `craft\web\View::normalizeObjectTemplate()`. `CraftCms\Cms\View\TemplateManager::normalizeObjectTemplate()` should be used instead.
- Deprecated `craft\web\View::getIsRenderingTemplate()`. `CraftCms\Cms\View\TemplateManager::isRenderingTemplate` should be used instead.
- Deprecated `craft\web\View::getIsRenderingPageTemplate()`. `CraftCms\Cms\View\TemplateManager::isRenderingPageTemplate` should be used instead.
- Deprecated `craft\web\twig\Environment`. `CraftCms\Cms\Twig\Environment` should be used instead.
- Deprecated `craft\web\View::EVENT_AFTER_CREATE_TWIG`. `CraftCms\Cms\Twig\Events\TwigCreated` should be used instead.
- Deprecated `craft\web\View::doesTemplateExist()`. `CraftCms\Cms\View\TemplateResolver::doesTemplateExist()` should be used instead.
- Deprecated `craft\web\View::resolveTemplate()`. `CraftCms\Cms\View\TemplateResolver::resolveTemplate()` should be used instead.
- Deprecated `craft\web\twig\TemplateLoader`. `CraftCms\Cms\Twig\TemplateLoader` should be used instead.
- Deprecated `craft\web\twig\TemplateLoaderException`. `CraftCms\Cms\Twig\Exceptions\TemplateLoaderException` should be used instead.

##### Events
- Added `CraftCms\Cms\Twig\Events\TwigCreated`, dispatched when a Twig environment is created.
- Added `CraftCms\Cms\View\Events\TemplateRendering`, dispatched before a template is rendered. Supports cancellation via `ValidatableEvent`.
- Added `CraftCms\Cms\View\Events\TemplateRendered`, dispatched after a template is rendered. Has a mutable `output` property.
- Added `CraftCms\Cms\View\Events\PageTemplateRendering`, dispatched before a page template is rendered. Supports cancellation via `ValidatableEvent`.
- Added `CraftCms\Cms\View\Events\PageTemplateRendered`, dispatched after a page template is rendered. Has a mutable `output` property.
- Added `CraftCms\Cms\Twig\Events\PageStarting`, dispatched when page rendering begins.
- Added `CraftCms\Cms\Twig\Events\PageEnded`, dispatched when page rendering ends. Has nullable `headHtml`, `bodyBeginHtml`, and `bodyEndHtml` properties for overriding `HtmlStack` output.
- Deprecated `craft\web\View::EVENT_BEFORE_RENDER_TEMPLATE`. `CraftCms\Cms\View\Events\TemplateRendering` should be used instead.
- Deprecated `craft\web\View::EVENT_AFTER_RENDER_TEMPLATE`. `CraftCms\Cms\View\Events\TemplateRendered` should be used instead.
- Deprecated `craft\web\View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE`. `CraftCms\Cms\View\Events\PageTemplateRendering` should be used instead.
- Deprecated `craft\web\View::EVENT_AFTER_RENDER_PAGE_TEMPLATE`. `CraftCms\Cms\View\Events\PageTemplateRendered` should be used instead.

#### Translations
- Deprecated `craft\i18n\FormatConverter`. `CraftCms\Cms\Translation\FormatConverter` should be used instead.
- Deprecated `craft\i18n\Formatter`. `CraftCms\Cms\Translation\Formatter` should be used instead.
- Deprecated `craft\i18n\I18N`. `CraftCms\Cms\Translation\I18N` should be used instead.
- Deprecated `craft\i18n\Locale`. `CraftCms\Cms\Translation\Locale` should be used instead.
- Deprecated `craft\i18n\MessageFormatter`.
- Deprecated `craft\i18n\PhpMessageSource`.
- Deprecated `craft\i18n\Translation`. `CraftCms\Cms\Support\Facades\I18N` should be used instead.
- Deprecated `Craft::t`. `CraftCms\Cms\t` should be used instead.

#### Users
- `CraftCms\Cms\User\Elements\User` now implements `Illuminate\Contracts\Auth\Authenticatable`, `Illuminate\Contracts\Auth\Access\Authorizable`, `Illuminate\Contracts\Auth\CanResetPassword`, and `Illuminate\Contracts\Auth\MustVerifyEmail`.
- Added `CraftCms\Cms\User\Notifications\VerifyEmailNotification`.
- `Users::purgeExpiredPendingUsers()` now joins the `password_reset_tokens` table to find expired pending users.
- Removed `verificationCode` and `verificationCodeIssuedDate` columns on the `users` table in favor of the `password_reset_tokens` table.
- Deprecated `craft\services\Users::isVerificationCodeValidForUser()`. `Password::broker()->tokenExists($user, $code)` should be used instead.
- Removed `craft\controllers\UsersController` in favor of:
  - `CraftCms\Cms\Http\Controllers\Users\ActivateController`.
  - `CraftCms\Cms\Http\Controllers\Users\PasswordController`.
  - `CraftCms\Cms\Http\Controllers\Users\SaveUserController`.
- Removed `\craft\controllers\UserSettingsController` in favor of:
  - `CraftCms\Cms\Http\Controllers\Settings\Users\UserGroupsController`
  - `CraftCms\Cms\Http\Controllers\Settings\Users\UserSettingsController`
- Deprecated `UserGroupEvent` in favor of:
  - `CraftCms\Cms\User\Events\UserGroupSaving`
  - `CraftCms\Cms\User\Events\UserGroupSaved`
  - `CraftCms\Cms\User\Events\UserGroupDeletionApplying`
  - `CraftCms\Cms\User\Events\UserGroupDeleting`
  - `CraftCms\Cms\User\Events\UserGroupDeleted`
- Deprecated `craft\errors\UserGroupNotFoundException`.
- Deprecated `\craft\services\UserGroups`. `CraftCms\Cms\User\UserGroups` should be used instead.
- Deprecated `\craft\models\UserGroup`. `CraftCms\Cms\User\Data\UserGroup` should be used instead.
- Deprecated `\craft\records\User`. `\CraftCms\Cms\User\Models\User` should be used instead.
- Deprecated `\craft\records\UserGroup`. `\CraftCms\Cms\User\Models\UserGroup` should be used instead.
- Deprecated `\craft\records\UserPermission`. `\CraftCms\Cms\User\Models\UserPermission` should be used instead.
- Deprecated `craft\services\UserPermissions`. `CraftCms\Cms\User\UserPermissions` should be used instead.
- Deprecated `craft\events\DefineEditUserScreensEvent`. `CraftCms\Cms\User\Events\EditUserScreensResolving` should be used instead.
- Added `CraftCms\Cms\User\UserPermissions::actingAsGroup()`, which runs a callback with the current user’s permissions replaced by a user group’s. ([#20247](https://github.com/craftcms/cms/pull/20247))

#### View
- Added `CraftCms\Cms\View\TwigEngine`.
- Added `CraftCms\Cms\View\HtmlStack`.
- Added `CraftCms\Cms\Support\Facades\HtmlStack`.
- Added `CraftCms\Cms\View\Enums\Position` enum.
- Added `CraftCms\Cms\View\InputNamespace`.
- Added `CraftCms\Cms\Support\Facades\InputNamespace`.
- Added `CraftCms\Cms\View\TemplateHooks`.
- Added `CraftCms\Cms\Support\Facades\TemplateHooks`.
- Added `CraftCms\Cms\View\DeltaRegistry`.
- Added `CraftCms\Cms\Support\Facades\DeltaRegistry`.
- Added `CraftCms\Cms\View\TemplateMode` enum.
- Added `CraftCms\Cms\View\TemplateRoots`.
- Added `CraftCms\Cms\View\TemplateCaches`.
- Added `CraftCms\Cms\View\CacheCollectors\DependencyCollector`.
- Added `CraftCms\Cms\View\CacheCollectors\ResourceCollector`.
- Added `CraftCms\Cms\View\Contracts\CacheCollectorInterface`.
- Added `CraftCms\Cms\View\Data\TemplateCacheContext`.
- Added `CraftCms\Cms\View\TemplateCacheCollectors`.
- Deprecated `craft\services\TemplateCaches`. `CraftCms\Cms\View\TemplateCaches` should be used instead.
- Deprecated `craft\web\View::registerJs()`. `CraftCms\Cms\View\HtmlStack::js()` should be used instead.
- Deprecated `craft\web\View::registerJsWithVars()`. `CraftCms\Cms\View\HtmlStack::jsWithVars()` should be used instead.
- Deprecated `craft\web\View::registerJsFile()`. `CraftCms\Cms\View\HtmlStack::jsFile()` should be used instead.
- Deprecated `craft\web\View::registerCss()`. `CraftCms\Cms\View\HtmlStack::css()` should be used instead.
- Deprecated `craft\web\View::registerCssFile()`. `CraftCms\Cms\View\HtmlStack::cssFile()` should be used instead.
- Deprecated `craft\web\View::registerScript()`. `CraftCms\Cms\View\HtmlStack::script()` should be used instead.
- Deprecated `craft\web\View::registerScriptWithVars()`. `CraftCms\Cms\View\HtmlStack::scriptWithVars()` should be used instead.
- Deprecated `craft\web\View::registerHtml()`. `CraftCms\Cms\View\HtmlStack::html()` should be used instead.
- Deprecated `craft\web\View::registerMetaTag()`. `CraftCms\Cms\View\HtmlStack::metaTag()` should be used instead.
- Deprecated `craft\web\View::registerLinkTag()`. `CraftCms\Cms\View\HtmlStack::linkTag()` should be used instead.
- Deprecated `craft\web\View::registerTranslations()`. `CraftCms\Cms\View\HtmlStack::translations()` should be used instead.
- Deprecated `craft\web\View::registerJsImport()`. `CraftCms\Cms\View\HtmlStack::jsImport()` should be used instead.
- Deprecated `craft\web\View::registerIcons()`. `CraftCms\Cms\View\HtmlStack::icons()` should be used instead.
- Deprecated `craft\web\View::startJsBuffer()`. `CraftCms\Cms\View\HtmlStack::startJsBuffer()` should be used instead.
- Deprecated `craft\web\View::clearJsBuffer()`. `CraftCms\Cms\View\HtmlStack::clearJsBuffer()` should be used instead.
- Deprecated `craft\web\View::startScriptBuffer()`. `CraftCms\Cms\View\HtmlStack::startScriptBuffer()` should be used instead.
- Deprecated `craft\web\View::clearScriptBuffer()`. `CraftCms\Cms\View\HtmlStack::clearScriptBuffer()` should be used instead.
- Deprecated `craft\web\View::startCssBuffer()`. `CraftCms\Cms\View\HtmlStack::startCssBuffer()` should be used instead.
- Deprecated `craft\web\View::clearCssBuffer()`. `CraftCms\Cms\View\HtmlStack::clearCssBuffer()` should be used instead.
- Deprecated `craft\web\View::startCssFileBuffer()`. `CraftCms\Cms\View\HtmlStack::startCssFileBuffer()` should be used instead.
- Deprecated `craft\web\View::clearCssFileBuffer()`. `CraftCms\Cms\View\HtmlStack::clearCssFileBuffer()` should be used instead.
- Deprecated `craft\web\View::startJsFileBuffer()`. `CraftCms\Cms\View\HtmlStack::startJsFileBuffer()` should be used instead.
- Deprecated `craft\web\View::clearJsFileBuffer()`. `CraftCms\Cms\View\HtmlStack::clearJsFileBuffer()` should be used instead.
- Deprecated `craft\web\View::startHtmlBuffer()`. `CraftCms\Cms\View\HtmlStack::startHtmlBuffer()` should be used instead.
- Deprecated `craft\web\View::clearHtmlBuffer()`. `CraftCms\Cms\View\HtmlStack::clearHtmlBuffer()` should be used instead.
- Deprecated `craft\web\View::startMetaTagBuffer()`. `CraftCms\Cms\View\HtmlStack::startMetaTagBuffer()` should be used instead.
- Deprecated `craft\web\View::clearMetaTagBuffer()`. `CraftCms\Cms\View\HtmlStack::clearMetaTagBuffer()` should be used instead.
- Deprecated `craft\web\View::startJsImportBuffer()`. `CraftCms\Cms\View\HtmlStack::startJsImportBuffer()` should be used instead.
- Deprecated `craft\web\View::clearJsImportBuffer()`. `CraftCms\Cms\View\HtmlStack::clearJsImportBuffer()` should be used instead.
- Deprecated `craft\web\View::getNamespace()`. `CraftCms\Cms\View\InputNamespace::get()` should be used instead.
- Deprecated `craft\web\View::setNamespace()`. `CraftCms\Cms\View\InputNamespace::set()` should be used instead.
- Deprecated `craft\web\View::namespaceInputs()`. `CraftCms\Cms\View\InputNamespace::namespaceInputs()` should be used instead.
- Deprecated `craft\web\View::namespaceInputName()`. `CraftCms\Cms\View\InputNamespace::namespaceInputName()` should be used instead.
- Deprecated `craft\web\View::namespaceInputId()`. `CraftCms\Cms\View\InputNamespace::namespaceInputId()` should be used instead.
- Deprecated `craft\web\View::TEMPLATE_MODE_CP`. `CraftCms\Cms\View\TemplateMode::Cp` should be used instead.
- Deprecated `craft\web\View::TEMPLATE_MODE_SITE`. `CraftCms\Cms\View\TemplateMode::Site` should be used instead.
- Deprecated `craft\web\View::getTemplateMode()`. `CraftCms\Cms\View\TemplateMode::get()` should be used instead.
- Deprecated `craft\web\View::setTemplateMode()`. `CraftCms\Cms\View\TemplateMode::set()` should be used instead.
- Deprecated `craft\web\View::getTemplatesPath()`. `CraftCms\Cms\View\TemplateMode::templatesPath()` should be used instead.
- Deprecated `craft\web\View::getCpTemplateRoots()`. `CraftCms\Cms\View\TemplateMode::templateRoots()` should be used instead.
- Deprecated `craft\web\View::getSiteTemplateRoots()`. `CraftCms\Cms\View\TemplateMode::templateRoots()` should be used instead.
- Deprecated `craft\web\View::EVENT_REGISTER_CP_TEMPLATE_ROOTS`. `CraftCms\Cms\View\TemplateRoots::register()` should be used instead.
- Deprecated `craft\web\View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS`. `CraftCms\Cms\View\TemplateRoots::register()` should be used instead.
- Deprecated `craft\web\View::registerDeltaName()`. `CraftCms\Cms\View\DeltaRegistry::registerName()` should be used instead.
- Deprecated `craft\web\View::getDeltaNames()`. `CraftCms\Cms\View\DeltaRegistry::getNames()` should be used instead.
- Deprecated `craft\web\View::getModifiedDeltaNames()`. `CraftCms\Cms\View\DeltaRegistry::getModifiedNames()` should be used instead.
- Deprecated `craft\web\View::setInitialDeltaValue()`. `CraftCms\Cms\View\DeltaRegistry::setInitialValue()` should be used instead.
- Deprecated `craft\web\View::getInitialDeltaValues()`. `CraftCms\Cms\View\DeltaRegistry::getInitialValues()` should be used instead.
- Deprecated `craft\web\View::getIsDeltaRegistrationActive()`. `CraftCms\Cms\View\DeltaRegistry::isActive()` should be used instead.
- Deprecated `craft\web\View::setIsDeltaRegistrationActive()`. `CraftCms\Cms\View\DeltaRegistry::setActive()` should be used instead.
- Deprecated `craft\web\View::hook()`. `CraftCms\Cms\View\TemplateHooks::register()` should be used instead.
- Deprecated `craft\web\View::invokeHook()`. `CraftCms\Cms\View\TemplateHooks::invoke()` should be used instead.
