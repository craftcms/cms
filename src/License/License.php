<?php

declare(strict_types=1);

namespace CraftCms\Cms\License;

use Carbon\CarbonInterface;
use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Edition;
use CraftCms\Cms\License\Data\LicenseData;
use CraftCms\Cms\Plugin\Exceptions\InvalidPluginException;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Shared\Enums\LicenseKeyStatus;
use CraftCms\Cms\Support\Api;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json as JsonHelper;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Update\Updates;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Uri;
use Throwable;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @internal
 *
 * @phpstan-type Resolution array{type: string, plugin?: string, licenseId: string|int|null, edition?: string}
 * @phpstan-type Issue array{0: string, 1: string, 2: Resolution|null, 3?: list<array{label: string, url: string}>}
 * @phpstan-type LicenseInfo array{id: string|int|null, edition: string|null, status: string|LicenseKeyStatus, timestamp?: int|null}
 *
 * @since 6.0.0
 */
#[Singleton]
readonly class License
{
    public const string CACHE_KEY_LICENSE_INFO = 'licenseInfo';

    public const string CACHE_KEY_LICENSE_INFO_HOST = 'licenseInfoHost';

    public function __construct(
        private GeneralConfig $generalConfig,
        private Plugins $plugins,
    ) {}

    public function key(): ?string
    {
        $licenseKey = $this->environmentKey();

        if ($licenseKey === null) {
            $path = $this->keyPath();

            // Check to see if the key exists
            if (! is_file($path)) {
                return null;
            }

            $licenseKey = file_get_contents($path);
        }

        $licenseKey = trim((string) preg_replace('/[\r\n]+/', '', (string) $licenseKey));

        if (strlen($licenseKey) !== 250) {
            return null;
        }

        return $licenseKey;
    }

    /**
     * Returns the license key set by the `CRAFT_LICENSE_KEY` environment variable or PHP constant, if any.
     */
    public function environmentKey(): ?string
    {
        $licenseKey = defined('CRAFT_LICENSE_KEY') ? CRAFT_LICENSE_KEY : Env::get('CRAFT_LICENSE_KEY');

        return is_string($licenseKey) && $licenseKey !== '' ? $licenseKey : null;
    }

    /**
     * Returns the path to the license key file.
     */
    public function keyPath(): string
    {
        return Env::get('CRAFT_LICENSE_KEY_PATH') ?: config_path('craft/license.key');
    }

    /**
     * Returns the license_shun cookie name.
     */
    public function shunCookieName(): string
    {
        return sprintf('%s_license_shun', md5('Craft.'.User::class.'.'.config('app.name')));
    }

    /**
     * Returns the data in the request’s license_shun cookie, or `null` if the request has none or it’s malformed.
     *
     * @return array{hash: string, timestamp: CarbonInterface, count: int}|null
     */
    public function shunCookieData(Request $request): ?array
    {
        $data = JsonHelper::decodeIfJson($request->cookie($this->shunCookieName()));

        if (
            ! is_array($data) ||
            ! is_string($data['hash'] ?? null) ||
            ! is_string($data['timestamp'] ?? null) ||
            ! is_int($data['count'] ?? null)
        ) {
            return null;
        }

        try {
            $timestamp = Date::parse($data['timestamp']);
        } catch (Throwable) {
            return null;
        }

        return [
            'hash' => $data['hash'],
            'timestamp' => $timestamp,
            'count' => $data['count'],
        ];
    }

    /**
     * Returns a hash of the given licensing issues.
     *
     * @param  array<Issue|string>  $issues
     */
    public function issuesHash(array $issues): string
    {
        $resolveItems = array_map(fn (array|string $issue): string|false => JsonHelper::encode($issue[2]), $issues);

        sort($resolveItems);

        return md5(implode('', $resolveItems));
    }

    /**
     * Returns info about the active trials of Craft and plugins, from their licensing issues: a message naming them,
     * and the URL of a Craft Console cart to buy them with. Returns null if there are none.
     *
     * Issues are only known once license info has been fetched, so this returns null until then.
     *
     * @return array{message: string, cartUrl: string}|null
     */
    public function trialInfo(): ?array
    {
        $issues = collect($this->issues([
            LicenseKeyStatus::Trial->value,
            LicenseKeyStatus::Astray->value,
            'wrong_edition',
        ]));

        if ($issues->isEmpty()) {
            return null;
        }

        $cmsIssues = $issues->filter(fn ($issue): bool => in_array($issue[2]['type'], ['cms-edition', 'cms-renewal']));
        $pluginEditionIssues = $issues->filter(fn ($issue): bool => $issue[2]['type'] === 'plugin-edition');
        $pluginRenewalIssues = $issues->filter(fn ($issue): bool => $issue[2]['type'] === 'plugin-renewal');

        $names = $cmsIssues->map(fn ($issue): string => $issue[0])->all();
        foreach ([$pluginEditionIssues, $pluginRenewalIssues] as $group) {
            $count = $group->count();
            if ($count === 1) {
                $names[] = $group->first()[0];
            } elseif ($count !== 0) {
                if ($group->first()[2]['type'] === 'plugin-edition') {
                    $name = t('{count, spellout} {count, plural, =1{plugin} other{plugins}}', [
                        'count' => $count,
                    ]);
                } else {
                    $name = t('{count, spellout} plugin {count, plural, =1{update} other{updates}}', [
                        'count' => $count,
                    ]);
                }
                if (empty($names)) {
                    $name = ucfirst($name);
                }
                $names[] = $name;
            }
        }

        $message = t('{names} {total, plural, =1{is installed as a trial} other{are installed as trials}}.', [
            'names' => collect($names)->sentence(),
            'total' => $issues->count(),
        ]);

        $consoleUrl = rtrim(Api::craftIdEndpoint(), '/');
        $cartUrl = Uri::of("$consoleUrl/cart/new")
            ->withQuery(['items' => $issues->map(fn ($issue): ?array => $issue[2])->all()])
            ->value();

        return [
            'message' => $message,
            'cartUrl' => $cartUrl,
        ];
    }

    /**
     * Returns all known licensing issues.
     *
     *
     * @param  list<string>|bool|null  $only
     * @return list<Issue>
     */
    public function issues(array|bool|null $only = null, bool $fetch = false): array
    {
        // maintain BC support for $withUnresolvables
        // todo: remove support for true/false
        if (is_bool($only)) {
            if ($only) {
                $only = null;
            } else {
                $only = [
                    LicenseKeyStatus::Trial->value,
                    LicenseKeyStatus::Astray->value,
                    'wrong_edition',
                ];
            }
        }

        $only ??= [
            LicenseKeyStatus::Invalid->value,
            LicenseKeyStatus::Trial->value,
            LicenseKeyStatus::Mismatched->value,
            LicenseKeyStatus::Astray->value,
            'wrong_edition',
        ];

        $isInfoCached = Cache::has(self::CACHE_KEY_LICENSE_INFO) && app(Updates::class)->isUpdateInfoCached();

        if (! $isInfoCached) {
            if (! $fetch) {
                return [];
            }

            app(Updates::class)->getUpdates(true);
        }

        $issues = [];

        $allLicenseInfo = Cache::get(self::CACHE_KEY_LICENSE_INFO, []);

        foreach ($allLicenseInfo as $handle => $licenseInfo) {
            $licenseData = $this->getLicenseData($handle, $licenseInfo);

            if (! $licenseData) {
                continue;
            }

            $issues[] = match (true) {
                $licenseData->status === LicenseKeyStatus::Invalid => $this->statusIssueInvalid($licenseData, $only),
                $licenseData->status === LicenseKeyStatus::Trial => $this->statusIssueTrial($licenseData, $only),
                $licenseData->status === LicenseKeyStatus::Mismatched => $this->statusIssueMismatched($licenseData, $only),
                $licenseData->status === LicenseKeyStatus::Astray => $this->statusIssueAstray($licenseData, $only),
                $licenseData->licenseEdition !== $licenseData->currentEdition => $this->issueWrongEdition($licenseData, $only),
                default => [],
            };

            $issues = array_filter($issues);
        }

        return $issues;
    }

    /**
     * @param  LicenseInfo  $licenseInfo
     */
    private function getLicenseData(string $handle, array $licenseInfo): ?LicenseData
    {
        if ($handle === 'craft') {
            $licenseEdition = isset($licenseInfo['edition'])
                ? Edition::fromHandle($licenseInfo['edition'])
                : Edition::Solo;

            return new LicenseData(
                isCraft: true,
                id: $licenseInfo['id'],
                handle: $handle,
                name: 'Craft',
                editions: array_map(fn (Edition $edition): string => $edition->handle(), Edition::cases()),
                currentEdition: Edition::get()->handle(),
                currentEditionName: Edition::get()->name,
                licenseEdition: $licenseInfo['edition'],
                licenseEditionName: $licenseEdition->name,
                version: Cms::VERSION,
                status: $licenseInfo['status'],
            );
        }

        if (! str_starts_with($handle, 'plugin-')) {
            return null;
        }

        $handle = Str::chopStart($handle, 'plugin-');

        try {
            $pluginInfo = $this->plugins->getPluginInfo($handle);
        } catch (InvalidPluginException) {
            return null;
        }

        if (! $plugin = $this->plugins->getPlugin($handle)) {
            return null;
        }

        return new LicenseData(
            isCraft: false,
            id: $licenseInfo['id'],
            handle: $handle,
            name: $plugin->name,
            editions: $plugin::editions(),
            currentEdition: $pluginInfo['edition'],
            currentEditionName: ucfirst((string) $pluginInfo['edition']),
            licenseEdition: $licenseInfo['edition'],
            licenseEditionName: Html::encode(ucfirst($licenseInfo['edition'] ?? 'standard')),
            version: $pluginInfo['version'],
            status: $licenseInfo['status'],
        );
    }

    /**
     * @param  list<string>  $only
     * @return Issue|array{}
     */
    private function statusIssueInvalid(LicenseData $licenseData, array $only): array
    {
        if (! in_array(LicenseKeyStatus::Invalid->value, $only)) {
            return [];
        }

        // invalid license
        return [
            $licenseData->name,
            t('The {name} license is invalid.', ['name' => $licenseData->name]),
            null,
        ];
    }

    /**
     * @param  list<string>  $only
     * @return Issue|array{}
     */
    private function statusIssueTrial(LicenseData $licenseData, array $only): array
    {
        if (! in_array(LicenseKeyStatus::Trial->value, $only)) {
            return [];
        }

        // trial license
        return [
            $licenseData->isMultiEdition() ? sprintf('%s %s', $licenseData->name, $licenseData->currentEditionName) : $licenseData->name,
            t('{name} requires purchase.', ['name' => $licenseData->name]),
            array_filter([
                'type' => $licenseData->isCraft ? 'cms-edition' : 'plugin-edition',
                'plugin' => ! $licenseData->isCraft ? $licenseData->handle : null,
                'licenseId' => $licenseData->id,
                'edition' => $licenseData->currentEdition,
            ]),
        ];
    }

    /**
     * @param  list<string>  $only
     * @return Issue|array{}
     */
    private function statusIssueMismatched(LicenseData $licenseData, array $only): array
    {
        if (! in_array(LicenseKeyStatus::Mismatched->value, $only)) {
            return [];
        }

        $consoleUrl = rtrim(Api::craftIdEndpoint(), '/');

        if (! $licenseData->isCraft) {
            // wrong Craft install
            return [
                $licenseData->name,
                t(
                    'The {name} license is attached to a different Craft CMS license. You can <a class="go" href="{detachUrl}">detach it in Craft Console</a> or <a class="go" href="{buyUrl}">buy a new license</a>.',
                    [
                        'name' => $licenseData->name,
                        'detachUrl' => "$consoleUrl/licenses/plugins/".(int) $licenseData->id,
                        'buyUrl' => currentUser()?->isAdmin() && $this->generalConfig->allowAdminChanges
                            ? Url::cpUrl("plugin-store/buy/$licenseData->handle/$licenseData->currentEdition")
                            : "https://plugins.craftcms.com/$licenseData->handle",
                    ]),
                null,
            ];
        }

        // wrong domain. ignore if the cache wasn't saved from the same host name we're currently on
        if (! $licenseInfoHost = Cache::get(self::CACHE_KEY_LICENSE_INFO_HOST)) {
            return [];
        }

        if (app()->runningInConsole()) {
            return [];
        }

        if (request()->getHost() !== $licenseInfoHost) {
            return [];
        }

        $licensedDomain = Cache::get('licensedDomain');
        $domainLink = Html::a(Html::encode($licensedDomain), "http://$licensedDomain", [
            'rel' => 'noopener',
            'target' => '_blank',
        ]);

        if ($this->environmentKey() !== null) {
            $message = t('The Craft CMS license key in use belongs to {domain}', [
                'domain' => $domainLink,
            ]);
        } else {
            $keyPath = File::normalizePath($this->keyPath(), '/');

            // If the license key path starts with the root project path, trim the project path off
            $rootPath = File::normalizePath(Aliases::get('@root'), '/');
            if (str_starts_with($keyPath, $rootPath.'/')) {
                $keyPath = substr($keyPath, strlen($rootPath) + 1);
            }

            $message = t('The Craft CMS license located at {file} belongs to {domain}.', [
                'file' => $keyPath,
                'domain' => $domainLink,
            ]);
        }

        return [
            $licenseData->name,
            $message,
            null,
            [['label' => t('Learn more'), 'url' => 'https://craftcms.com/support/resolving-mismatched-licenses']],
        ];
    }

    /**
     * @param  list<string>  $only
     * @return Issue|array{}
     */
    private function statusIssueAstray(LicenseData $licenseData, array $only): array
    {
        if (! in_array(LicenseKeyStatus::Astray->value, $only)) {
            return [];
        }

        // updated too far
        return [
            sprintf('%s %s', $licenseData->name, $licenseData->version),
            t('{name} isn’t licensed to run version {version}.', [
                'name' => $licenseData->name,
                'version' => $licenseData->version,
            ]),
            array_filter([
                'type' => $licenseData->isCraft ? 'cms-renewal' : 'plugin-renewal',
                'plugin' => ! $licenseData->isCraft ? $licenseData->handle : null,
                'licenseId' => $licenseData->id,
            ]),
        ];
    }

    /**
     * @param  list<string>  $only
     * @return Issue|array{}
     */
    private function issueWrongEdition(LicenseData $licenseData, array $only): array
    {
        if (! in_array('wrong_edition', $only)) {
            return [];
        }

        // wrong edition
        $message = t(
            '{name} is licensed for the {licenseEdition} edition, but the {currentEdition} edition is installed.',
            [
                'name' => $licenseData->name,
                'licenseEdition' => $licenseData->licenseEditionName,
                'currentEdition' => $licenseData->currentEditionName,
            ]);

        $currentEditionIdx = array_search($licenseData->currentEdition, $licenseData->editions);
        $licenseEditionIdx = array_search($licenseData->licenseEdition, $licenseData->editions);

        if ($currentEditionIdx !== false && $licenseEditionIdx !== false && $currentEditionIdx > $licenseEditionIdx) {
            return [
                $licenseData->isMultiEdition() ? sprintf('%s %s', $licenseData->name, $licenseData->currentEditionName) : $licenseData->name,
                $message,
                [
                    'type' => $licenseData->isCraft ? 'cms-edition' : 'plugin-edition',
                    'edition' => $licenseData->currentEdition,
                    'licenseId' => $licenseData->id,
                ],
            ];
        }

        return [];
    }
}
