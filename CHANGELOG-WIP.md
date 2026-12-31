# Release Notes for Craft CMS 5.13 (WIP)

### Addresses

- United Kingdom administrative areas (counties) now come from `commerceguys/addressing`, and are stored by their ISO codes rather than their names. Existing UK addresses are migrated automatically, and Administrative Area condition rules that reference county names are normalized to the new codes. ([#19488](https://github.com/craftcms/cms/pull/19488))
- `craft\services\Addresses::getUsedFields()` and `getUsedSubdivisionFields()` now remove duplicate fields added by event handlers. ([#19488](https://github.com/craftcms/cms/pull/19488))

### Administration

- Craft no longer bundles Composer. Installing, updating, and removing Composer packages now requires Composer 2.2 or later to be installed and available in the PHP process’s `PATH` environment variable. Control panel package installation and updating are disabled when Composer is unavailable; update information and management of already-downloaded plugins remain available.
- Number fields now have a “Show Unit” setting, which lets authors choose a unit along with the number. ([#2884](https://github.com/craftcms/cms/issues/2884), [#22318](https://github.com/craftcms/cms/pull/22318))
- Terminal commands shown in the control panel and console output for the current environment now use `ddev craft` and `ddev composer` when Craft is running in DDEV, including the Plugin Store’s installation instructions and the OAuth signing key instructions on the **Settings** → **MCP** and **My Account** → **Tokens** screens. The Plugin Store no longer shows separate “Shell” and “DDEV” tabs. ([#20487](https://github.com/craftcms/cms/pull/20487))
- Commands suggested by the `entrify/*`, `entry-types/merge`, `fields/merge`, `fields/auto-merge`, `setup`, `setup/welcome`, and `update` console commands now use `ddev craft` when Craft is running in DDEV, and `php craft` otherwise. ([#20702](https://github.com/craftcms/cms/pull/20702))
- Added the “HTML Purifier caches” option to the Caches utility and the `clear-caches/html-purifier` command. ([#20861](https://github.com/craftcms/cms/pull/20861))
- Added the “Access the authenticated MCP server” and “Access the authenticated GraphQL API” user permissions, which non-admin users now need to use those APIs. Existing user groups get both; users who aren’t in a group need them assigned directly. ([#21274](https://github.com/craftcms/cms/discussions/21274), [#21344](https://github.com/craftcms/cms/pull/21344))
- Users are now sent an email when their account gets locked due to too many failed login attempts. ([#21594](https://github.com/craftcms/cms/discussions/21594), [#21628](https://github.com/craftcms/cms/pull/21628))
- Resetting a password now unlocks the account, even when `cooldownDuration` is `0`. ([#21594](https://github.com/craftcms/cms/discussions/21594), [#21628](https://github.com/craftcms/cms/pull/21628))

### Assets

- Assets can now be uploaded straight to filesystems that accept direct uploads, such as Craft Cloud’s, so files don’t pass through Craft’s request handling or its request size limits. Uploads are started with the `uploads/start` action, sent to the returned URL, and completed with `uploads/complete`.
- The `assets_upload_url` MCP tool now accepts an optional `size` argument, and returns `headers` that must be sent with the upload. Its upload URLs send files straight to the temporary asset upload filesystem when it accepts direct uploads.
- Asset indexes, Assets fields and the “Replace file” action upload files this way for volumes whose filesystem implements `craft\base\TemporaryUploadUrlInterface`.
- Front-end forms can upload files the same way by registering the `craft\web\assets\uploads\UploadsAsset` asset bundle and adding a `data-upload-session` attribute to file inputs. Chosen files are uploaded right away and replaced with hidden inputs holding the new asset IDs.
- Guests can upload assets when a `craft\services\Uploads::EVENT_AUTHORIZE_UPLOAD` event handler allows them. Guests can start 60 uploads per minute per IP address, unless the `defaultRateLimit` config setting is disabled.
- Asset indexes’ “Search in subfolders” checkbox is now shown when filters are applied, so filters can include files in subfolders. ([#12875](https://github.com/craftcms/cms/issues/12875), [#22328](https://github.com/craftcms/cms/pull/22328))
- PNG image transforms now get the highest compression level when GD is used and the `optimizeImageFilesize` config setting is enabled, like they do with Imagick. ([#22315](https://github.com/craftcms/cms/pull/22315))
- Uploaded images now keep their EXIF orientation when `preserveExifData` is enabled and `rotateImagesOnUploadByExifData` is disabled. ([#6947](https://github.com/craftcms/cms/issues/6947))

### Control Panel

- Element editors’ Sites panes now have “Enable for all sites” and “Disable for all sites” actions. ([#21486](https://github.com/craftcms/cms/discussions/21486), [#21492](https://github.com/craftcms/cms/pull/21492))
- Radio Buttons fields now select their default option for existing elements without a valid value, like Dropdown fields. ([#13689](https://github.com/craftcms/cms/issues/13689))
- Text condition rules now have a “does not contain” operator. ([#21940](https://github.com/craftcms/cms/discussions/21940), [#21943](https://github.com/craftcms/cms/pull/21943))
- Text condition rules now have “does not begin with” and “does not end with” operators. ([#16276](https://github.com/craftcms/cms/pull/16276), [#22263](https://github.com/craftcms/cms/pull/22263))
- Condition rules’ operator menus are now only as wide as the selected operator. ([#22263](https://github.com/craftcms/cms/pull/22263))
- Deleting configuration in the control panel now lists where it’s used and what the deletion affects. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Filesystems can no longer be deleted from the control panel while a volume uses them. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Plugins can now show deletion blockers for any configuration deleted in the control panel. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Soft-deleting elements no longer asks for a second confirmation after the deletion blockers modal. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Craft Support widgets are now a list of links to the documentation, Knowledge Base, Craft Support, GitHub bug reports and feature requests, Discord, and Craft Partners. ([#21368](https://github.com/craftcms/cms/pull/21368))
- Feed widgets, such as Craft News, now show each item’s summary and image. ([#21368](https://github.com/craftcms/cms/pull/21368))
- Element indexes now add a browser history entry when switching sources or opening asset folders, so the browser’s Back and Forward buttons return to the previous source or folder. ([#12826](https://github.com/craftcms/cms/discussions/12826))
- The control panel is now available in Croatian, and its Indonesian, Kyrgyz, and Welsh translations are now complete. Previously, most of their strings were shown in English.
- Fixed a bug where fields’ “Used by” lists didn’t have a consistent order. ([#21260](https://github.com/craftcms/cms/pull/21260))

### Development

- Front-end forms no longer need CSRF tokens. Requests that browsers mark with a `Sec-Fetch-Site: same-origin` header, or without `Sec-Fetch-Site` and with an `Origin` header matching the site’s scheme and host, are accepted without one. ([#21020](https://github.com/craftcms/cms/pull/21020))
- Added the `csrfOriginOnly` config setting. When enabled, CSRF tokens are never checked and `csrfInput()` outputs nothing, so pages that call it can be cached. ([#21020](https://github.com/craftcms/cms/pull/21020))
- The control panel’s login page now opens its “Forgot password” form when the URL has a `resetPassword` query param. ([#21594](https://github.com/craftcms/cms/discussions/21594), [#21628](https://github.com/craftcms/cms/pull/21628))
- Added the `craftCommand()` Twig function. ([#20487](https://github.com/craftcms/cms/pull/20487))
- Added the `output` argument to the `@formatDateTime` GraphQL directive. It can be set to `date` or `time` to output only the date or time, using the locale’s date or time format for `short`, `medium`, `long`, and `full`. ([#21084](https://github.com/craftcms/cms/pull/21084))
- GraphQL API requests can now pass a GraphQL token via an `X-Craft-Gql-Token` header. When the `Authorization` header also contains a user’s OAuth access token or personal access token, the GraphQL token determines the schema, and the user is logged in for the request, so queries with `withProvisionalDrafts` swap in their provisional drafts. ([#20587](https://github.com/craftcms/cms/issues/20587))
- GraphQL queries are no longer validated more strictly when `devMode` is enabled, so fields defined by an interface’s implementing types can be selected without inline fragments in both modes. ([#7165](https://github.com/craftcms/cms/issues/7165))
- The authenticated MCP server now supports HTTP basic auth. When a `craft\filters\BasicHttpAuthLogin` filter applies to it, either site-wide or via `filters` in `config/mcp.php`, clients authenticate with a username and password instead of an access token. ([#20844](https://github.com/craftcms/cms/issues/20844))
- OAuth clients, such as MCP clients, can now register as confidential clients, which authenticate with a client secret. ([#21723](https://github.com/craftcms/cms/discussions/21723), [#21759](https://github.com/craftcms/cms/pull/21759))
- Added the `serverInstructions` MCP config setting, for short instructions the authenticated and stdio MCP servers send every client when it connects. ([#21175](https://github.com/craftcms/cms/discussions/21175), [#21270](https://github.com/craftcms/cms/pull/21270))
- Added the `element_sources_get` and `element_sources_save` MCP tools, for reading and saving element index sidebars. ([#21112](https://github.com/craftcms/cms/pull/21112))
- Added the `assets_view` and `assets_download_url` MCP tools, for viewing image assets and downloading assets’ original files. ([#21174](https://github.com/craftcms/cms/discussions/21174), [#21252](https://github.com/craftcms/cms/pull/21252))
- Added the `elements_preview_url` MCP tool, which returns tokenized preview URLs for elements and drafts, like the Share button in element editors. ([#21786](https://github.com/craftcms/cms/pull/21786))
- Added the `condition_schema` MCP tool, which lists the rules a condition accepts for custom sources, field layout visibility, and relation field selection. ([#21112](https://github.com/craftcms/cms/pull/21112))
- MCP tools now reject condition rules that Craft would otherwise drop when saving field layouts and relation fields. ([#21112](https://github.com/craftcms/cms/pull/21112))
- MCP tools now return field settings as plain objects, and accept field layouts in the shape `configuration_get` returns them. ([#21112](https://github.com/craftcms/cms/pull/21112))
- Plugins can now add configuration types to the `configuration_*` MCP tools. ([#21184](https://github.com/craftcms/cms/discussions/21184), [#21228](https://github.com/craftcms/cms/pull/21228))
- The `configuration_*` MCP tools now accept a `scope` argument, for configuration types whose records belong to something else, such as a store. ([#21184](https://github.com/craftcms/cms/discussions/21184), [#21228](https://github.com/craftcms/cms/pull/21228))
- MCP element adapters that extend `craft\mcp\elements\BaseElementAdapter` now support drafts for element types that have them. ([#21184](https://github.com/craftcms/cms/discussions/21184), [#21228](https://github.com/craftcms/cms/pull/21228))
- The `configuration_delete` and `elements_delete` MCP tools now return deletion blockers, and only delete once they’re acknowledged. ([#21230](https://github.com/craftcms/cms/pull/21230))
- Added the `transferContentTo` and `replaceRelationsWith` arguments to the `elements_delete` MCP tool. ([#21230](https://github.com/craftcms/cms/pull/21230))
- The `configuration_update` MCP tool now warns about conditions that will still refer to fields removed from field layouts. ([#21230](https://github.com/craftcms/cms/pull/21230))
- `craft.app.request.isPreview` is now `true` for any request with a preview token, including action requests made from preview pages, such as Sprig component renders. ([#21672](https://github.com/craftcms/cms/pull/21672))
- Added the `save_Address` and `deleteAddress` GraphQL mutations, which let authenticated users add, update, and delete their own addresses, as well as the addresses of users they can edit. ([#20390](https://github.com/craftcms/cms/pull/20390))
- Link fields can now be eager-loaded. ([#20150](https://github.com/craftcms/cms/issues/20150), [#20842](https://github.com/craftcms/cms/pull/20842))
- Added the `statefulDomains` config setting, which lets first-party front ends authenticate GraphQL API requests with Craft’s session. ([#21627](https://github.com/craftcms/cms/pull/21627))

### Extensibility

- Added `craft\services\Composer::MIN_VERSION`, `getIsAvailable()`, `getIsAvailableForUi()`, and `getUnavailableReason()`.
- Added `craft\gql\mutations\Address`. ([#20390](https://github.com/craftcms/cms/pull/20390))
- Added `craft\enums\UnitType`. ([#2884](https://github.com/craftcms/cms/issues/2884), [#22318](https://github.com/craftcms/cms/pull/22318))
- Added `craft\fields\Number::$fullGraphqlData`, `$showUnit`, `$unitType`, and `$units`. ([#2884](https://github.com/craftcms/cms/issues/2884), [#22318](https://github.com/craftcms/cms/pull/22318))
- Added `craft\fields\data\NumberData`. ([#2884](https://github.com/craftcms/cms/issues/2884), [#22318](https://github.com/craftcms/cms/pull/22318))
- Added `craft\gql\types\NumberData`, `craft\gql\types\generators\NumberDataType`, and `craft\gql\types\input\NumberData`. ([#2884](https://github.com/craftcms/cms/issues/2884), [#22318](https://github.com/craftcms/cms/pull/22318))
- Added `craft\config\GeneralConfig::$statefulDomains` and `statefulDomains()`. ([#21627](https://github.com/craftcms/cms/pull/21627))
- Added `craft\models\GqlSchema::$session`. ([#21627](https://github.com/craftcms/cms/pull/21627))
- Added `craft\web\Request::getIsFromStatefulDomain()`. ([#21627](https://github.com/craftcms/cms/pull/21627))
- Added `craft\web\Controller::authenticateStatefulRequest()`, which lets plugin actions authenticate requests from domains listed in the `statefulDomains` config setting with the session. ([#22327](https://github.com/craftcms/cms/pull/22327))
- Added `craft\gql\resolvers\mutations\Address`. ([#20390](https://github.com/craftcms/cms/pull/20390))
- Added `craft\helpers\App::composerCommand()`. ([#20487](https://github.com/craftcms/cms/pull/20487))
- Added `craft\helpers\App::craftCommand()`. ([#20487](https://github.com/craftcms/cms/pull/20487))
- Added `craft\helpers\App::isDdev()`. ([#20487](https://github.com/craftcms/cms/pull/20487))
- Added `craft\helpers\ElementHelper::getProvisionalDraftUser()`. ([#20587](https://github.com/craftcms/cms/issues/20587))
- Added `craft\db\pgsql\Schema::ensureTrigramExtension()`. ([#21609](https://github.com/craftcms/cms/pull/21609))
- Added `craft\db\pgsql\Schema::getTrigramExtensionSchema()`. ([#21609](https://github.com/craftcms/cms/pull/21609))
- Added `craft\helpers\HtmlPurifier::enableDefinitionCache()`. ([#20861](https://github.com/craftcms/cms/pull/20861))
- Added `craft\oauth\Client::verifySecret()`. ([#21723](https://github.com/craftcms/cms/discussions/21723), [#21759](https://github.com/craftcms/cms/pull/21759))
- Added `craft\services\OAuth::getTokenEndpointAuthMethods()`. ([#21723](https://github.com/craftcms/cms/discussions/21723), [#21759](https://github.com/craftcms/cms/pull/21759))
- Added `craft\services\Path::getHtmlPurifierCachePath()`. ([#20861](https://github.com/craftcms/cms/pull/20861))
- Added `craft\services\Users::sendAccountLockedEmail()`. ([#21594](https://github.com/craftcms/cms/discussions/21594), [#21628](https://github.com/craftcms/cms/pull/21628))
- Added `craft\elements\deletionblockers\BaseResolvableDeletionBlocker`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\elements\deletionblockers\ConditionReferencesBlocker`. ([#21229](https://github.com/craftcms/cms/pull/21229))
- Added `craft\elements\deletionblockers\EntryTypeUsageBlocker`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\elements\deletionblockers\FieldUsageBlocker`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\elements\deletionblockers\FilesystemUsageBlocker`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\queue\jobs\ReplaceRelations::create()`. ([#21230](https://github.com/craftcms/cms/pull/21230))
- Added `craft\elements\deletionblockers\ReplaceableDeletionBlockerInterface`. ([#21363](https://github.com/craftcms/cms/discussions/21363), [#21455](https://github.com/craftcms/cms/pull/21455))
- Added `craft\elements\deletionblockers\ResolvableDeletionBlockerInterface`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\elements\deletionblockers\SiteSectionsBlocker`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\elements\deletionblockers\SourceUsageBlocker`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\elements\deletionblockers\TrashedElementsBlocker`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\elements\deletionblockers\UserGroupUsageBlocker`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\elements\deletionblockers\UserPhotoVolumeBlocker`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\base\ApplicationTrait::getDeletionBlockers()`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\controllers\DeletionBlockersController`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\events\DefineDeletionBlockersEvent`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\events\RegisterDeletionSubjectTypesEvent`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\services\DeletionBlockers`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- `craft\controllers\DeleteElementsController::actionDeletionBlockers()` now gets blockers via `craft\services\DeletionBlockers::getElementBlockers()`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\services\Fields::countElementsWithValues()`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `Craft.DeletionBlockersModal`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `Craft.BaseElementIndex::addHistoryEntry()`. ([#12826](https://github.com/craftcms/cms/discussions/12826))
- `Craft.ElementDeletionManager` now extends `Craft.DeletionBlockersModal`, and `Craft.ElementDeletionManager.Blocker` is now an alias of `Craft.DeletionBlockersModal.Blocker`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Fixed a bug where deletion blocker actions that post to a controller action didn’t send the deletion params. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added the `deletionBlockers` option to `Craft.submitForm()`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added the `deletionBlockerType` setting to `Craft.AdminTable`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- `Craft.EntryMover` now accepts a `settings` argument, and its `elementIndex` argument can be `null`. ([#21104](https://github.com/craftcms/cms/pull/21104))
- `Craft.VueAdminTable`’s `beforeDelete` setting can now resolve to `{confirmed: true}` to continue without showing the confirmation message. ([#21104](https://github.com/craftcms/cms/pull/21104))
- Added `craft\base\ApplicationTrait::getUploads()`.
- Added `craft\base\TemporaryUploadUrlInterface`.
- Added `craft\controllers\UploadsController`.
- Added `craft\events\AuthorizeUploadEvent`.
- Added `craft\console\controllers\EntrifyController::EVENT_ENTRIFY_CATEGORIES`, `EVENT_ENTRIFY_GLOBAL_SET`, and `EVENT_ENTRIFY_TAGS`. ([#13391](https://github.com/craftcms/cms/pull/13391))
- Added `craft\events\EntrifyCategoriesEvent`, `EntrifyGlobalSetEvent`, and `EntrifyTagsEvent`. ([#13391](https://github.com/craftcms/cms/pull/13391))
- Added `craft\services\Uploads`.
- Added `craft\uploads\AssetUploadHandler`.
- Added `craft\uploads\StagedUpload`.
- Added `craft\uploads\TemporaryUploadHandler`.
- Added `craft\uploads\UploadHandlerInterface`.
- Added `craft\web\assets\uploads\UploadsAsset`.
- Added `Craft.UploadSessionUploader` and `Craft.Uploads.FileUpload`.
- `Craft.createUploader()` now returns a `Craft.UploadSessionUploader` for filesystems that implement `craft\base\TemporaryUploadUrlInterface`.
- Added `craft\mcp\configuration\ConfigurationTypeInterface`. ([#21184](https://github.com/craftcms/cms/discussions/21184), [#21228](https://github.com/craftcms/cms/pull/21228))
- Added `craft\mcp\configuration\ConfigurationTypeRegistry`. ([#21184](https://github.com/craftcms/cms/discussions/21184), [#21228](https://github.com/craftcms/cms/pull/21228))
- Added `craft\mcp\elements\BaseElementAdapter::savedDraftResult()` and `saveExistingDraft()`. ([#21184](https://github.com/craftcms/cms/discussions/21184), [#21228](https://github.com/craftcms/cms/pull/21228))
- Added `craft\mcp\enums\ConfigurationType::acquireLock()`, `deletionSubject()`, `fieldLayoutElementTypes()`, `handle()`, `lookupParameters()`, `releaseLock()`, `revisionData()`, and `scopeParameters()`. ([#21184](https://github.com/craftcms/cms/discussions/21184), [#21228](https://github.com/craftcms/cms/pull/21228), [#21363](https://github.com/craftcms/cms/discussions/21363), [#21455](https://github.com/craftcms/cms/pull/21455))
- Added `craft\mcp\events\RegisteringConfigurationTypes`. ([#21184](https://github.com/craftcms/cms/discussions/21184), [#21228](https://github.com/craftcms/cms/pull/21228))
- Added `craft\services\Mcp::getConfigurationTypeRegistry()`. ([#21184](https://github.com/craftcms/cms/discussions/21184), [#21228](https://github.com/craftcms/cms/pull/21228))
- `craft\elements\deletionblockers\RelationDeletionBlocker` now implements `craft\elements\deletionblockers\ReplaceableDeletionBlockerInterface`. ([#21363](https://github.com/craftcms/cms/discussions/21363), [#21455](https://github.com/craftcms/cms/pull/21455))
- `craft\mcp\enums\ConfigurationType` now implements `craft\mcp\configuration\ConfigurationTypeInterface`. ([#21184](https://github.com/craftcms/cms/discussions/21184), [#21228](https://github.com/craftcms/cms/pull/21228))
- Removed the `mcp/upload` action. MCP upload URLs now use `uploads/transfer`.
- Deprecated `craft\models\CraftSupport`, `craft\web\assets\craftsupport\CraftSupportAsset`, and the `dashboard/send-support-request` action. ([#21368](https://github.com/craftcms/cms/pull/21368))
- Added `craft\queue\BaseBatchedJob::stopped()`. ([#21224](https://github.com/craftcms/cms/pull/21224))
- `craft\services\Elements::EVENT_AFTER_BULK_OP` is now triggered when a batched element job is released or fails partway through. ([#21224](https://github.com/craftcms/cms/pull/21224))
- `craft\fields\Link` now implements `craft\base\EagerLoadingFieldInterface`. ([#20842](https://github.com/craftcms/cms/pull/20842))
- Added `craft\fields\linktypes\BaseElementLinkType::eagerLoadingMaps()`. ([#20842](https://github.com/craftcms/cms/pull/20842))
- Added `craft\fields\linktypes\BaseElementLinkType::parseReference()`. ([#20842](https://github.com/craftcms/cms/pull/20842))
- Added `craft\fields\linktypes\BaseElementLinkType::referencedElementsCriteria()`. ([#20842](https://github.com/craftcms/cms/pull/20842))
- `craft\errors\ElementException` and `craft\errors\InvalidElementException` now accept a `$previous` argument. ([#22168](https://github.com/craftcms/cms/pull/22168))
- Added `craft\base\conditions\BaseCondition::resolveSelectableConditionRuleTypes()`. ([#22028](https://github.com/craftcms/cms/pull/22028))
- Added `craft\base\conditions\BaseCondition::selectableConditionRuleTypesFor()`. ([#22028](https://github.com/craftcms/cms/pull/22028))
- `craft\elements\db\ElementQuery::criteriaAttributes()` and `getCriteria()` no longer include custom field handles that match the query’s own properties. ([#19640](https://github.com/craftcms/cms/pull/19640))
- Control panel forms can now have a `data-allow-resubmit` attribute, which lets them be submitted again while a previous submission is loading, such as forms that download a file. ([#1972](https://github.com/craftcms/cms/issues/1972))

### Performance

- Improved the performance of Plain Text and Table fields with long text values. ([#22055](https://github.com/craftcms/cms/issues/22055), [#22171](https://github.com/craftcms/cms/pull/22171))
- Craft no longer writes to the `resourcepaths` table for every published asset bundle on each request. ([#9847](https://github.com/craftcms/cms/issues/9847), [#21992](https://github.com/craftcms/cms/pull/21992))
- Improved the performance of image transform URLs. ([#17653](https://github.com/craftcms/cms/issues/17653), [#21975](https://github.com/craftcms/cms/pull/21975))
- Improved the performance of the `svg()` Twig function and `craft\helpers\Html::svg()` for file paths. ([#22347](https://github.com/craftcms/cms/issues/22347))
- Improved the performance of element queries that use `relatedTo()`. ([#22234](https://github.com/craftcms/cms/pull/22234))
- Improved the performance of creating revisions for elements with many nested elements. ([#22349](https://github.com/craftcms/cms/issues/22349))
- Improved the performance of address queries filtered by owner on PostgreSQL. ([#20834](https://github.com/craftcms/cms/issues/20834))
- Improved the performance of element queries that use `unique()` on PostgreSQL. ([#20675](https://github.com/craftcms/cms/pull/20675))
- Improved the performance of wildcard, exact, and excluded search terms on PostgreSQL. Craft now adds a trigram index to the search index when the `pg_trgm` extension is installed or can be installed, database backups include the extension, and database restores install it first. ([#21609](https://github.com/craftcms/cms/pull/21609))
- Requests now read only the parts of the project config they use from the cache, rather than the whole config, which cuts cache traffic on sites with a networked cache such as Redis or Valkey. After a project config change, only one request rewrites the cached config. ([#20809](https://github.com/craftcms/cms/pull/20809))
- Improved the performance of registering and resolving aliases that share a root alias, such as the `@appicons/*` aliases that are registered on every request. ([#22345](https://github.com/craftcms/cms/issues/22345))
- `craft\helpers\HtmlPurifier::process()` now caches HTML Purifier’s HTML definition when it’s passed a config array or no config, rather than rebuilding it on every call. HTML Purifier’s definition caches are now stored in `storage/runtime/htmlpurifier/`. ([#20847](https://github.com/craftcms/cms/issues/20847))
- Link fields now fetch the linked elements for all elements in a query at once. ([#20150](https://github.com/craftcms/cms/issues/20150), [#20842](https://github.com/craftcms/cms/pull/20842))
- `craft\services\UserGroups::getAllGroups()` now only queries the user groups once per request, for Craft Pro and Enterprise. ([#21993](https://github.com/craftcms/cms/pull/21993))
- Improved the performance of setting condition rules on projects with many custom fields. ([#22028](https://github.com/craftcms/cms/pull/22028))

### System

- When `preventUserEnumeration` is enabled, failed logins and password reset requests now take a random 1–2 seconds in total, regardless of whether an email was sent. ([#21594](https://github.com/craftcms/cms/discussions/21594), [#21628](https://github.com/craftcms/cms/pull/21628))
- Site tokens now expire after the `defaultTokenDuration` config setting’s duration. ([#21283](https://github.com/craftcms/cms/issues/21283), [#21342](https://github.com/craftcms/cms/pull/21342))
- The `preview/create-token` action now only redirects to URLs that include the preview token, and only accepts pre-generated preview tokens from the current user’s element editor. ([#21326](https://github.com/craftcms/cms/issues/21326), [#21358](https://github.com/craftcms/cms/pull/21358))
- `x-craft-preview` and `x-craft-live-preview` query params now only take effect alongside a valid token, so leaked preview URLs no longer prevent static caching once their token expires. ([#21672](https://github.com/craftcms/cms/pull/21672))
- GET requests with an `x-craft-preview` or `x-craft-live-preview` query param but no token are now redirected to the same URL without the param. ([#21672](https://github.com/craftcms/cms/pull/21672))
- Requests with a token or site token now always respond with no-cache headers. ([#21672](https://github.com/craftcms/cms/pull/21672))
- Element editors’ View links no longer include an `x-craft-preview` query param. Decoupled front ends that check for `x-craft-preview` or `X-Craft-Preview-Token` to detect previews should check for the token param (`token` by default) instead. ([#21672](https://github.com/craftcms/cms/pull/21672))
- URLs generated during preview requests no longer include `x-craft-preview` params, and action URLs no longer include `x-craft-live-preview` params. ([#21672](https://github.com/craftcms/cms/pull/21672))
- Fixed a bug where batched element jobs didn’t end their bulk operation when they were released or failed. ([#21224](https://github.com/craftcms/cms/pull/21224))
- Fixed a bug where eager-loading maps that covered more than one element type, or were returned as a list of maps, only loaded the elements from one of them.

### Dependencies

- Updated `commerceguys/addressing` to v2.3. ([#19488](https://github.com/craftcms/cms/pull/19488))
- Updated `mcp/sdk` to 0.10. Its classes have moved to the `Mcp\Server`, `Mcp\Client`, and `Mcp\Schema` namespaces, and plugins’ MCP capabilities should update their imports, such as `Mcp\Server\Capability\Attribute\McpTool` and `Mcp\Server\Exception\ToolCallException`. Most 0.9 class names still work, but are deprecated. `Mcp\JsonRpc\MessageFactory` has no alias, and the aliased base exceptions, such as `Mcp\Exception\RuntimeException`, now only match server errors. The MCP server no longer accepts JSON-RPC batches, including from clients using protocol version `2025-03-26`. Tool parameters that aren’t typed `array` now receive JSON objects as `stdClass`. ([#21878](https://github.com/craftcms/cms/pull/21878))
- Updated `pragmarx/google2fa` to v9. ([#21844](https://github.com/craftcms/cms/pull/21844))
- `phpdocumentor/reflection-docblock` 6 is now allowed. ([#21878](https://github.com/craftcms/cms/pull/21878))
- Updated `yiisoft/yii2-debug` to 2.1.29. ([#21822](https://github.com/craftcms/cms/pull/21822))
- Updated `web-auth/webauthn-lib` to 5.4. ([#22045](https://github.com/craftcms/cms/pull/22045))

### Bug Fixes

- Fixed a bug where permanently deleting a user didn’t delete their photo. ([#3417](https://github.com/craftcms/cms/issues/3417))
- Fixed a bug where eager-loading a field handle used by multiple field layouts only loaded the first field’s elements. ([#20842](https://github.com/craftcms/cms/pull/20842))
- Fixed a bug where `{% cache %}` tags didn’t include Link fields’ elements that were already fetched during the request. ([#20842](https://github.com/craftcms/cms/pull/20842))
- Fixed a bug where control panel resources’ source paths weren’t stored if `craft\web\AssetManager::$hashCallback` was set. ([#21992](https://github.com/craftcms/cms/pull/21992))
- Fixed a bug where condition rules for fields missing from the condition’s field layouts could exclude elements or cause errors. ([#22028](https://github.com/craftcms/cms/pull/22028))
- Fixed a bug where only the last chart on a control panel page redrew when the window was resized. ([#4457](https://github.com/craftcms/cms/issues/4457))
- Fixed a bug where choosing a suggestion in an autosuggest field didn’t fire `input` or `change` events. ([#14633](https://github.com/craftcms/cms/issues/14633), [#22272](https://github.com/craftcms/cms/pull/22272))
- Fixed a bug where the `camel` and `snake` Twig filters weren’t removing punctuation. They now also keep acronyms together (`XMLHttpRequest` → `xml_http_request`), and `snake` replaces hyphens with underscores. ([#5870](https://github.com/craftcms/cms/issues/5870), [#7173](https://github.com/craftcms/cms/issues/7173))
- Fixed a bug where nested entries weren’t deleted after their Matrix field was changed to another field type. Garbage collection now permanently deletes them, including ones left behind before this fix. ([#4736](https://github.com/craftcms/cms/issues/4736), [#22267](https://github.com/craftcms/cms/pull/22267))
- Fixed a bug where Queue Manager job links couldn’t be opened in a new tab, and job links and Release buttons couldn’t be focused with the keyboard. ([#5731](https://github.com/craftcms/cms/issues/5731))
- Fixed a bug where elements could get the wrong site’s content for translatable fields when they were first saved to another site. ([#6455](https://github.com/craftcms/cms/issues/6455))
- Fixed a bug where the control panel didn’t detect changes to values set by form-associated custom elements. ([#13124](https://github.com/craftcms/cms/issues/13124), [#22284](https://github.com/craftcms/cms/pull/22284))
- Fixed a bug where GraphQL variables within list arguments were ignored for nested fields and directives. ([#21641](https://github.com/craftcms/cms/issues/21641), [#22285](https://github.com/craftcms/cms/pull/22285))
- Fixed a bug where transforms and thumbnails of SVGs with a width or height attribute, but not both, were broken. ([#3191](https://github.com/craftcms/cms/issues/3191))
- Fixed a bug where JavaScript and CSS registered by templates could be output twice when `head()` or `endBody()` was called from an included template. ([#11533](https://github.com/craftcms/cms/issues/11533))
- Fixed a bug where indexing remote images left temporary files behind, and downloaded TIFF files in full to read their dimensions. ([#6784](https://github.com/craftcms/cms/issues/6784), [#7212](https://github.com/craftcms/cms/issues/7212), [#22270](https://github.com/craftcms/cms/pull/22270))
- Fixed a bug where asset folders and files couldn’t be renamed when only the case of their name changed. ([#2641](https://github.com/craftcms/cms/issues/2641), [#22282](https://github.com/craftcms/cms/pull/22282))
- Fixed a bug where control panel forms could be submitted again while the previous submission was still loading. ([#1972](https://github.com/craftcms/cms/issues/1972))
