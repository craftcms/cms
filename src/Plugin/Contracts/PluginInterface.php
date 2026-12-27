<?php

declare(strict_types=1);

namespace CraftCms\Cms\Plugin\Contracts;

use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\Cp\Navigation;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Plugin\PluginSettings;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Validation\Contracts\Validatable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * PluginInterface defines the common interface to be implemented by plugin classes.
 */
interface PluginInterface
{
    /**
     * @var string The plugin's handle
     */
    public string $handle { get; set; }

    /**
     * @var string|null The plugin’s package name
     */
    public ?string $packageName { get; set; }

    /**
     * @var string|null The plugin’s display name
     */
    public ?string $name { get; set; }

    /**
     * @var string The plugin’s schema version number.
     *
     * Craft detects the plugin’s pending migrations from its migration files, so plugins don’t need to change this.
     * Raising it still makes Craft run the plugin’s update.
     *
     * @deprecated in 6.0.0. Craft detects pending migrations from the plugin’s migration files.
     */
    public string $schemaVersion { get; set; }

    /**
     * @var string|null The plugin’s description
     */
    public ?string $description { get; set; }

    /**
     * @var string|null The plugin developer’s name
     */
    public ?string $developer { get; set; }

    /**
     * @var string|null The plugin developer’s website URL
     */
    public ?string $developerUrl { get; set; }

    /**
     * @var string|null The plugin developer’s support email
     */
    public ?string $developerEmail { get; set; }

    /**
     * @var string|null The plugin’s documentation URL
     */
    public ?string $documentationUrl { get; set; }

    /**
     * @var string|null The plugin’s changelog URL.
     *
     * The URL should begin with `https://` and point to a plain text Markdown-formatted changelog.
     * Version headers must follow the general format:
     *
     * ```
     * ## X.Y.Z - YYYY-MM-DD
     * ```
     *
     * with the following possible deviations:
     *
     * - other text can come before the version number, like the plugin’s name
     * - a 4th version number is allowed (e.g. `1.2.3.4`)
     * - pre-release versions are allowed (e.g. `1.0.0-alpha.1`)
     * - the version can start with `v` (e.g. `v1.2.3`)
     * - the version can be hyperlinked (e.g. `[1.2.3]`)
     * - dates can use dots as separators, rather than hyphens (e.g. `YYYY.MM.DD`)
     * - a `[CRITICAL]` flag can be appended after the date to indicate a critical release
     *
     * More notes:
     *
     * - Releases should be listed in descending order (newest on top). Craft will stop parsing the changelog as soon as it hits a version that is older than or equal to the installed version.
     * - Any content that does not follow a version header line will be ignored.
     * - For consistency and clarity, release notes should follow [keepachangelog.com](http://keepachangelog.com/), but it’s not enforced.
     * - Release notes can contain notes using the format `> {note} Some note`. `{warning}` and `{tip}` are also supported.
     */
    public ?string $changelogUrl { get; set; }

    /**
     * @var string|null The plugin’s download URL
     */
    public ?string $downloadUrl { get; set; }

    /**
     * @var string|null The translation category that this plugin’s translation messages should use. Defaults to the lowercased plugin handle.
     */
    public ?string $t9nCategory { get; set; }

    /**
     * @var bool Whether the plugin has a settings page in the control panel
     */
    public bool $hasCpSettings { get; set; }

    /**
     * @var bool Whether the plugin supports a read-only settings page in the control panel, which
     *           can be shown when admin changes are disallowed.
     */
    public bool $hasReadOnlyCpSettings { get; set; }

    /**
     * @var bool Whether the plugin has its own section in the control panel
     */
    public bool $hasCpSection { get; set; }

    /**
     * @var bool Whether the plugin is currently installed. (Will only be false when a plugin is currently being installed.)
     */
    public bool $isInstalled { get; set; }

    /**
     * @var string The current version of the plugin.
     */
    public string $version { get; set; }

    /**
     * @var string The minimum required version the plugin has to be so it can be updated.
     */
    public string $minVersionRequired { get; set; }

    /**
     * @var Edition The minimum required Craft CMS edition.
     */
    public Edition $minCmsEdition { get; set; }

    /**
     * @var string The active edition.
     */
    public string $edition { get; set; }

    /**
     * Returns supported plugin editions (lowest to highest).
     *
     * @return string[]
     */
    public static function editions(): array;

    public function install(): void;

    public function uninstall(): void;

    /** @internal */
    public function bootPlugin(Plugins $plugins): void;

    /** @internal */
    public function publishAssets(): void;

    /** @internal */
    public function registerPublishables(): void;

    /** @internal */
    public function removeAssets(): void;

    /**
     * @return Migrator The plugin’s migrator
     */
    public function getMigrator(): Migrator;

    /**
     * Returns the model that the plugin’s settings should be stored on, if the plugin has settings.
     *
     * @return ?Validatable The model that the plugin’s settings should be stored on, if the plugin has settings
     *
     * @internal
     */
    public function getSettings(): ?Validatable;

    /**
     * Returns the request class used when saving plugin settings. Return a
     * custom FormRequest class when your plugin settings need request
     * level validation before the settings model is hydrated.
     *
     * The request will be resolved from the current control panel request, so you
     * can validate nested `settings.*` input just like in any other FormRequest.
     * After the request passes validation, Craft will continue saving the plugin
     * settings model as usual.
     *
     * Usage:
     *
     * ```php
     * use CraftCms\Cms\Plugin\Plugin;
     * use CraftCms\Cms\Plugin\PluginSettings;
     * use Illuminate\Foundation\Http\FormRequest;
     *
     * class MyPlugin extends Plugin
     * {
     *     protected static function createSettings(): ?PluginSettings
     *     {
     *         return new MyPluginSettings();
     *     }
     *
     *     public function getSettingsRequestClass(): ?string
     *     {
     *         return MyPluginSettingsRequest::class;
     *     }
     * }
     *
     * class MyPluginSettingsRequest extends FormRequest
     * {
     *     public function rules(): array
     *     {
     *         return [
     *             'settings.apiKey' => ['required', 'string'],
     *             'settings.endpoint' => ['nullable', 'url'],
     *         ];
     *     }
     * }
     * ```
     *
     * Return `null` to use the default behavior and rely only on the plugin
     * settings model's validation rules.
     *
     * @return class-string<FormRequest>|null
     */
    public function getSettingsRequestClass(): ?string;

    /**
     * Sets the plugin settings
     *
     * @param  array<string, mixed>  $settings  The plugin settings that should be set on the settings model
     */
    public function setSettings(array $settings): void;

    /**
     * Returns the settings page response.
     *
     * @return mixed The response returned by [[\CraftCms\Cms\Http\Controllers\PluginsController::editSettings()]]
     */
    public function getSettingsResponse(): mixed;

    /**
     * Returns a read-only version of the settings page response.
     *
     * This method is called when admin changes are disallowed, if [[$hasReadOnlyCpSettings]] is `true`.
     *
     * @return mixed The response returned by [[\CraftCms\Cms\Http\Controllers\PluginsController::editSettings()]]
     */
    public function getReadOnlySettingsResponse(): mixed;

    /**
     * Returns the plugin settings UI.
     */
    public function settingsUi(UiContext $context = new UiContext): ?Ui;

    /**
     * Returns the control panel nav item definition for this plugin, if it has a section in the control panel.
     *
     * The returned array should contain the following keys or be objects of NavItem:
     *
     * - `label` – The human-facing nav item label
     * - `url` – The URL the nav item should link to
     * - `id` – The HTML `id` attribute the nav item should have (optional)
     * - `icon` – The path to an SVG file that should be used as the nav item icon (optional)
     * - `fontIcon` – A character/ligature from Craft’s font icon set (optional)
     * - `badgeCount` – A number that should be displayed beside the nav item when unselected
     * - `subnav` – A sub-array of subnav items
     *
     * The subnav array should be associative, with identifiable keys set to sub-arrays with the following keys:
     *
     * - `label` – The human-facing subnav item label
     * - `url` – The URL the subnav item should link to
     *
     * For example:
     *
     * ```php
     * return new NavItem()
     *     ->label('Commerce')
     *     ->href('commerce')
     *     ->subnav([
     *         'orders' => new NavItem()
     *             ->label('Orders')
     *             ->href('commerce/orders'),
     *         'discounts' => new NavItem()
     *             ->label('Discounts')
     *             ->href('commerce/discounts'),
     *     ]);
     * ```
     *
     * The nav selects the subnav item whose URL best matches the current page’s path: the item itself, or a page beneath it,
     * such as `commerce/orders/123` for Orders. The subnav’s keys and the `selectedSubnavItem` variable don’t affect selection.
     *
     * @see PluginTrait::$hasCpSection
     * @see Navigation::getItems()
     */
    /** @return NavItem|array<string, mixed>|null */
    public function getCpNavItem(): NavItem|array|null;

    // Editions
    // -------------------------------------------------------------------------

    /**
     * Compares the active edition with the given edition.
     *
     * @param  string  $edition  The edition to compare the active edition against
     * @param  string  $operator  The comparison operator to use. `=` by default,
     *                            meaning the method will return `true` if the active edition is equal to
     *                            the passed-in edition.
     *
     * @throws InvalidArgumentException if `$edition` is an unsupported edition,
     *                                  or if `$operator` is an invalid operator.
     */
    public function is(string $edition, string $operator = '='): bool;

    // Events
    // -------------------------------------------------------------------------

    /**
     * Performs actions before the plugin’s settings are saved.
     *
     * @return bool Whether the plugin’s settings should be saved.
     */
    public function beforeSaveSettings(): bool;

    /**
     * Performs actions after the plugin’s settings are saved.
     */
    public function afterSaveSettings(): void;

    /**
     * Returns the root directory of the plugin.
     * It defaults to the directory containing the plugin class file.
     *
     * @return string the root directory of the plugin.
     */
    public function getBasePath(): string;

    /**
     * Returns the plugin’s resources directory.
     *
     * This is then used to register template roots and locate the plugin’s
     * icon. Developers may also use it to assemble paths to publishable
     * assets or other arbitrary files.
     */
    public function getResourcesPath(): string;

    /**
     * Returns the plugin migrations directory.
     *
     * Prefers the package root's `database/migrations` directory, and falls
     * back to the plugin class directory's `migrations`.
     */
    public function getMigrationsPath(): string;

    /**
     * Creates and returns a new plugin instance based on a passed config
     */
    /** @param array<string, mixed> $config */
    public static function create(array $config): self;

    /**
     * Get the instance of the plugin.
     */
    public static function getInstance(): self;
}
