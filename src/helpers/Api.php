<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\helpers;

use Craft;
use craft\db\MigrationManager;
use craft\enums\LicenseKeyStatus;
use craft\errors\InvalidLicenseKeyException;
use craft\queue\Queue;
use ErrorException;
use Imagick;
use Throwable;

/**
 * Craftnet API helper.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.3.16
 * @internal
 */
abstract class Api
{
    /**
     * Returns the headers that should be sent with API requests.
     *
     * @return array
     */
    public static function headers(): array
    {
        $request = Craft::$app->getRequest();
        $user = Craft::$app->getUser()->getIdentity();
        $allowAdminChanges = Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
        $pluginsService = Craft::$app->getPlugins();

        $headers = [
            'Accept' => 'application/json',
            'X-Craft-Env' => Craft::$app->env,
            'X-Craft-System' => sprintf('craft:%s;%s', Craft::$app->getVersion(), Craft::$app->edition->handle()),
        ];

        // platform
        $platform = [];
        foreach (self::platformVersions() as $name => $version) {
            $platform[] = "$name:$version";
        }
        $headers['X-Craft-Platform'] = implode(',', $platform);

        // install info
        if (Craft::$app->getIsInstalled()) {
            try {
                if ($systemUid = Craft::$app->getSystemUid()) {
                    $headers['X-Craft-System-Uid'] = $systemUid;
                }
                if ($primarySiteUrl = self::absoluteUrl(Craft::$app->getSites()->getPrimarySite()->getBaseUrl())) {
                    $headers['X-Craft-Primary-Site-Url'] = $primarySiteUrl;
                }
                // Leave out the site param that cpUrl() adds for the current control panel site
                if ($cpUrl = self::absoluteUrl(UrlHelper::removeParam(UrlHelper::cpUrl(), 'site'))) {
                    $headers['X-Craft-Cp-Url'] = $cpUrl;
                }
                $headers['X-Craft-Health'] = self::health();
            } catch (Throwable $e) {
                // These shouldn't keep the API request from going out
                Craft::warning("Couldn’t get install info for the Craft API: {$e->getMessage()}", __METHOD__);
            }
        }

        // request info
        if (!$request->getIsConsoleRequest()) {
            if (($host = $request->getHostInfo()) !== null) {
                $headers['X-Craft-Host'] = $host;
            }
            if (($ip = $request->getUserIP(FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) !== null) {
                $headers['X-Craft-User-Ip'] = $ip;
            }
        } elseif ($baseCpUrl = self::absoluteUrl(Craft::$app->getConfig()->getGeneral()->baseCpUrl)) {
            // baseCpUrl is the only reliable control panel host for console requests
            $headers['X-Craft-Host'] = UrlHelper::hostInfo($baseCpUrl);
        }

        // email
        if ($user) {
            $headers['X-Craft-User-Email'] = $user->email;
        }

        // Craft license
        if ($licenseKey = App::licenseKey()) {
            $headers['X-Craft-License'] = $licenseKey;
        } elseif (defined('CRAFT_LICENSE_KEY')) {
            $headers['X-Craft-License'] = '__INVALID__';
        } elseif ($user && $allowAdminChanges) {
            $headers['X-Craft-License'] = '__REQUEST__';
        }

        // plugin info
        $pluginLicenses = [];
        foreach ($pluginsService->getAllPluginInfo() as $pluginHandle => $pluginInfo) {
            if ($pluginInfo['isInstalled'] && !$pluginInfo['private']) {
                $headers['X-Craft-System'] .= ",plugin-$pluginHandle:{$pluginInfo['version']};{$pluginInfo['edition']}";
                try {
                    $licenseKey = $pluginsService->getPluginLicenseKey($pluginHandle);
                } catch (InvalidLicenseKeyException) {
                    $licenseKey = '__INVALID__';
                }
                if ($licenseKey || ($licenseKey !== false && $allowAdminChanges)) {
                    $pluginLicenses[] = "$pluginHandle:" . ($licenseKey ?? '__REQUEST__');
                }
            }
        }
        if (!empty($pluginLicenses)) {
            $headers['X-Craft-Plugin-Licenses'] = implode(',', $pluginLicenses);
        }

        // Craft Cloud
        $craftCloudProjectId = App::env('CRAFT_CLOUD_PROJECT_ID');
        if ($craftCloudProjectId) {
            $headers['X-Craft-Cloud-Project-Id'] = $craftCloudProjectId;
        }

        return $headers;
    }

    /**
     * Returns the `X-Craft-Health` header value.
     *
     * Values that can’t be determined are left out.
     *
     * @return string
     */
    private static function health(): string
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $health = [
            'devMode' => (int)$generalConfig->devMode,
            'allowAdminChanges' => (int)$generalConfig->allowAdminChanges,
            'securityKey' => $generalConfig->securityKey === '' ? 'missing' : 'ok',
        ];

        // Count the unapplied migrations across the Craft, plugin, and content tracks
        $migrators = [Craft::$app->getMigrator(), Craft::$app->getContentMigrator()];
        foreach (Craft::$app->getPlugins()->getAllPlugins() as $plugin) {
            $migrators[] = $plugin->getMigrator();
        }
        $health['pendingMigrations'] = array_sum(array_map(fn(MigrationManager $migrator) => count($migrator->getNewMigrations()), $migrators));

        $health['pendingProjectConfig'] = (int)Craft::$app->getProjectConfig()->areChangesPending();

        $queue = Craft::$app->getQueue();
        if ($queue instanceof Queue) {
            $health['failedJobs'] = $queue->getTotalFailed();
        }

        $pairs = [];
        foreach ($health as $name => $value) {
            $pairs[] = "$name:$value";
        }
        return implode(',', $pairs);
    }

    /**
     * Returns the given URL if it’s absolute and safe to send in a header.
     *
     * @param string|null $url
     * @return string|null
     */
    private static function absoluteUrl(?string $url): ?string
    {
        if ($url === null || !preg_match('/^https?:\/\/[\x21-\x7E]+$/i', $url)) {
            return null;
        }
        return $url;
    }

    /**
     * Returns platform info.
     *
     * @param bool $useComposerOverrides Whether to factor in any `config.platform` overrides
     * @return array
     */
    public static function platformVersions(bool $useComposerOverrides = false): array
    {
        $versions = [
            'php' => App::phpVersion(),
        ];

        // loosely based on Composer\Repository\PlatformRepository::initialize()
        foreach (get_loaded_extensions() as $name) {
            if (in_array($name, ['standard', 'Core'])) {
                continue;
            }

            $extName = sprintf('ext-%s', str_replace(' ', '-', strtolower($name)));
            $extVersion = phpversion($name);
            $versions[$extName] = App::normalizeVersion(is_string($extVersion) ? $extVersion : '0');

            switch ($name) {
                case 'curl':
                    $versions["lib-$name"] = App::normalizeVersion(curl_version()['version']);
                    break;
                case 'gd':
                    $versions["lib-$name"] = App::normalizeVersion(GD_VERSION);
                    break;
                case 'iconv':
                    $versions["lib-$name"] = App::normalizeVersion(ICONV_VERSION);
                    break;
                case 'intl':
                    $versions['lib-icu'] = App::normalizeVersion(INTL_ICU_VERSION);
                    break;
                case 'imagick':
                    $versions["lib-$name-imagemagick"] = App::normalizeVersion((new Imagick())->getVersion()['versionString']);
                    break;
            }
        }

        // Also include the Composer PHP requirement
        $composerConfig = Craft::$app->getComposer()->getConfig();
        if (isset($composerConfig['config']['platform']['php'])) {
            $versions['composer-php'] = $composerConfig['config']['platform']['php'];
        }

        // Also include the DB driver/version
        $db = Craft::$app->getDb();
        $versions[$db->getDriverName()] = App::normalizeVersion($db->getSchema()->getServerVersion());

        return $versions;
    }

    /**
     * Processes an API response’s headers.
     *
     * @param string[][]|string[] $headers The response headers
     */
    public static function processResponseHeaders(array $headers): void
    {
        // Normalize the headers
        $headers = self::_normalizeHeaders(($headers));

        // cache license info from the response
        $cache = Craft::$app->getCache();
        $duration = 31536000;
        if (isset($headers['x-craft-allow-trials'])) {
            $cacheKey = sprintf('editionTestableDomain@%s', Craft::$app->getRequest()->getHostName());
            $cache->set($cacheKey, (int)reset($headers['x-craft-allow-trials']), $duration);
        }

        // did we just get a new license key?
        if (isset($headers['x-craft-license'])) {
            $license = reset($headers['x-craft-license']);
            $path = Craft::$app->getPath()->getLicenseKeyPath();

            //  just in case there's some race condition where two licenses were requested simultaneously...
            if (App::licenseKey() !== null) {
                $i = 0;
                do {
                    $newPath = "$path." . ++$i;
                } while (file_exists($newPath));
                $path = $newPath;
                Craft::warning("A new license key was issued, but we already had one. Writing it to $path instead.", __METHOD__);
            }

            try {
                FileHelper::writeToFile($path, chunk_split($license, 50));
            } catch (ErrorException $err) {
                // log and keep going
                Craft::error("Could not write new license key to $path: {$err->getMessage()}\nLicense key: $license", __METHOD__);
                Craft::$app->getErrorHandler()->logException($err);
            }
        }

        if (isset($headers['x-craft-license-domain'])) {
            $licensedDomain = reset($headers['x-craft-license-domain']);
            if (is_string($licensedDomain) && filter_var($licensedDomain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                $cache->set('licensedDomain', $licensedDomain, $duration);
            }
        }

        // did we just get any new plugin license keys?
        $pluginsService = Craft::$app->getPlugins();
        if (isset($headers['x-craft-plugin-licenses'])) {
            $pluginLicenseKeys = explode(',', reset($headers['x-craft-plugin-licenses']));
            foreach ($pluginLicenseKeys as $key) {
                [$pluginHandle, $key] = explode(':', $key);
                $pluginsService->setPluginLicenseKey($pluginHandle, $key);
            }
        }

        // license info
        if (isset($headers['x-craft-license-info'])) {
            $oldLicenseInfo = $cache->get(App::CACHE_KEY_LICENSE_INFO) ?: [];
            $licenseInfo = [];
            $allCombinedInfo = array_filter(explode(',', reset($headers['x-craft-license-info'])));
            foreach ($allCombinedInfo as $combinedInfo) {
                $parts = explode(':', $combinedInfo, 2);
                if (count($parts) !== 2) {
                    continue;
                }
                [$handle, $combinedValues] = $parts;
                if ($handle !== 'craft' && !preg_match('/^plugin-[a-z0-9\-_]+$/i', $handle)) {
                    continue;
                }
                if ($combinedValues === LicenseKeyStatus::Invalid->value) {
                    // invalid license
                    $licenseStatus = LicenseKeyStatus::Invalid->value;
                    $licenseId = $licenseEdition = $timestamp = null;
                } else {
                    $values = explode(';', $combinedValues, 3);
                    if (count($values) !== 3) {
                        continue;
                    }
                    [$licenseId, $licenseEdition, $licenseStatus] = $values;
                    if (
                        ($licenseId !== '' && !ctype_digit($licenseId)) ||
                        !preg_match('/^[a-z0-9\-_]*$/i', $licenseEdition) ||
                        LicenseKeyStatus::tryFrom($licenseStatus) === null
                    ) {
                        continue;
                    }
                    if (
                        isset($oldLicenseInfo[$handle]) &&
                        $licenseId == $oldLicenseInfo[$handle]['id'] &&
                        $licenseEdition === $oldLicenseInfo[$handle]['edition'] &&
                        $licenseStatus === $oldLicenseInfo[$handle]['status']
                    ) {
                        $timestamp = $oldLicenseInfo[$handle]['timestamp'];
                    } else {
                        $timestamp = DateTimeHelper::currentTimeStamp();
                    }
                }
                $licenseInfo[$handle] = [
                    'id' => $licenseId,
                    'edition' => $licenseEdition,
                    'status' => $licenseStatus,
                    'timestamp' => $timestamp,
                ];
            }

            $cache->set(App::CACHE_KEY_LICENSE_INFO, $licenseInfo, $duration);
            $request = Craft::$app->getRequest();
            if ($request->getIsWebRequest()) {
                $cache->set(App::CACHE_KEY_LICENSE_INFO_HOST, $request->getHostName(), $duration);
            } elseif (
                ($baseCpUrl = self::absoluteUrl(Craft::$app->getConfig()->getGeneral()->baseCpUrl)) &&
                ($host = parse_url($baseCpUrl, PHP_URL_HOST))
            ) {
                // Console requests sent X-Craft-Host from baseCpUrl, so the license info applies to its host
                $cache->set(App::CACHE_KEY_LICENSE_INFO_HOST, $host, $duration);
            } else {
                $cache->delete(App::CACHE_KEY_LICENSE_INFO_HOST);
            }
        }
    }

    /**
     * Normalizes the header names by converting them to lowercase and ensuring their values are arrays
     *
     * @param string[][]|string[] $headers
     * @return string[][]
     */
    private static function _normalizeHeaders(array $headers): array
    {
        $normalizedHeaders = [];
        foreach ($headers as $name => $value) {
            $normalizedHeaders[strtolower($name)] = (array)$value;
        }
        return $normalizedHeaders;
    }
}
