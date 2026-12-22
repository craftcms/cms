<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\web;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\errors\DbConnectException;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\UrlHelper;
use yii\base\Event;
use yii\caching\TagDependency;
use yii\db\Exception as DbException;
use yii\web\Response as YiiResponse;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class AssetManager extends \yii\web\AssetManager
{
    private const CACHE_TAG = 'assetmanager';

    /**
     * @var bool Whether asset source paths should be cached for subsequent requests.
     * @see hash()
     * @since 4.5.10
     */
    public bool $cacheSourcePaths = true;

    /**
     * @var array<string,string> Source paths that haven’t been stored yet, indexed by hash
     * @see storeSourcePathLater()
     * @see storeSourcePaths()
     */
    private array $_sourcePaths = [];

    public function publish($path, $options = []): array
    {
        if (App::isEphemeral()) {
            return [$path, $this->getPublishedUrl($path)];
        }

        return parent::publish($path, $options);
    }

    /**
     * Returns the URL of a published file/directory path.
     *
     * @param string $path directory or file path being published
     * @param bool $publish whether the directory or file should be published, if not already
     * @param string|null $filePath A file path, relative to $sourcePath if $sourcePath is a directory, that should be appended to the returned URL.
     * @return string|false the published URL for the file or directory, or false if $publish is false and the file or directory does not exist
     */
    public function getPublishedUrl($path, bool $publish = false, ?string $filePath = null): string|false
    {
        if ($publish && !App::isEphemeral()) {
            [, $url] = $this->publish($path);
        } else {
            $url = parent::getPublishedUrl($path);
        }

        if ($filePath !== null) {
            $url .= '/' . $filePath;

            // Should we append a timestamp?
            if ($this->appendTimestamp) {
                $fullPath = FileHelper::normalizePath(Craft::getAlias($path) . DIRECTORY_SEPARATOR . $filePath);
                if (($timestamp = @filemtime($fullPath)) > 0) {
                    $url .= '?v=' . $timestamp;
                }
            }

            $url = $this->_addBuildIdParam($url);
        }

        return $url;
    }

    protected function hash($path): string
    {
        $hash = $this->hashInternal($path, $alias);

        if ($this->cacheSourcePaths) {
            $this->storeSourcePathLater($hash, $alias);
        }

        return $hash;
    }

    /**
     * Remembers a source path, so it can be stored along with others from the same request.
     */
    private function storeSourcePathLater(string $hash, string $path): void
    {
        $isFirst = $this->_sourcePaths === [];
        $this->_sourcePaths[$hash] = $path;

        if (!Craft::$app instanceof Application || Craft::$app->state !== Application::STATE_SENDING_RESPONSE) {
            // The first callback stores all of them
            Craft::$app->onAfterRequest(fn () => $this->storeSourcePaths());
            return;
        }

        if (!$isFirst) {
            // Already waiting for the response
            return;
        }

        // Control panel templates are rendered while the response is being prepared, so wait for that to finish.
        // Anything that gets published even later is stored once the response has been sent.
        // (These are class-level handlers because actions can return their own response object.)
        $handler = function () use (&$handler): void {
            Event::off(YiiResponse::class, YiiResponse::EVENT_AFTER_PREPARE, $handler);
            Event::off(YiiResponse::class, YiiResponse::EVENT_AFTER_SEND, $handler);
            $this->storeSourcePaths();
        };
        Event::on(YiiResponse::class, YiiResponse::EVENT_AFTER_PREPARE, $handler);
        Event::on(YiiResponse::class, YiiResponse::EVENT_AFTER_SEND, $handler);
    }

    /**
     * Stores the source paths that aren’t in the `resourcepaths` table yet.
     */
    private function storeSourcePaths(): void
    {
        $paths = $this->_sourcePaths;
        $this->_sourcePaths = [];

        if ($paths === []) {
            return;
        }

        try {
            // A replica could still have rows that were just deleted from the primary
            $storedPaths = Craft::$app->getDb()->usePrimary(fn () => (new Query())
                ->select(['hash', 'path'])
                ->from([Table::RESOURCEPATHS])
                // Hashes without any letters become integers when they’re used as array keys
                ->where(['hash' => array_map(strval(...), array_keys($paths))])
                ->pairs());
        } catch (DbException|DbConnectException) {
            $storedPaths = [];
        }

        foreach ($paths as $hash => $path) {
            if (($storedPaths[$hash] ?? null) === $path) {
                continue;
            }

            try {
                Db::upsert(Table::RESOURCEPATHS, [
                    'hash' => (string)$hash,
                    'path' => $path,
                ]);
            } catch (DbException|DbConnectException) {
                // Craft is either not installed or not updated to 3.0.3+ yet,
                // so cache the source path instead
                Craft::$app->getCache()->set(
                    $this->getCacheKeyForPathHash((string)$hash),
                    $path,
                    dependency: new TagDependency(['tags' => [self::CACHE_TAG]]),
                );
            }
        }
    }

    /**
     * @param-out string $alias
     */
    private function hashInternal(string $path, ?string &$alias = null): string
    {
        $dir = is_file($path) ? dirname($path) : $path;
        $alias = Craft::alias($dir);

        if (is_callable($this->hashCallback)) {
            return call_user_func($this->hashCallback, $path);
        }

        return sprintf('%x', crc32(sprintf('%s|%s|%s', $alias, FileHelper::lastModifiedTime($path), $this->linkAssets)));
    }

    /**
     * Get the cache key for a given asset hash
     */
    public function getCacheKeyForPathHash(string $hash): string
    {
        return implode(':', [self::CACHE_TAG, $hash]);
    }

    protected function publishDirectory($src, $options): array
    {
        // If we're not publishing assets as symlinks, get a mutex lock to guard against
        // a concurrent request clearing published assets
        // (see https://github.com/craftcms/cms/issues/19477)
        if (!$this->linkAssets) {
            $mutex = Craft::$app->getMutex();
            $lockName = sprintf('asset-bundle:%s', $this->hashInternal($src));
            $acquiredLock = $mutex->acquire($lockName, 5);

            if (!$acquiredLock) {
                Craft::warning('Unable to acquire lock for publishing assets.', __METHOD__);
            }
        }

        try {
            [$dir, $url] = parent::publishDirectory($src, $options);
        } finally {
            if (!$this->linkAssets && $acquiredLock) {
                $mutex->release($lockName);
            }
        }

        // A backslash can cause issues on Windows here.
        $url = str_replace('\\', '/', $url);

        return [$dir, $url];
    }

    protected function publishFile($src): array
    {
        [$file, $url] = parent::publishFile($src);

        // A backslash can cause issues on Windows here.
        $url = str_replace('\\', '/', $url);

        if ($this->appendTimestamp && !str_contains($url, '?') && ($timestamp = @filemtime($src)) > 0) {
            $url .= '?v=' . $timestamp;
        }

        return [$file, $this->_addBuildIdParam($url)];
    }

    public function getAssetUrl($bundle, $asset, $appendTimestamp = null): string
    {
        return $this->_addBuildIdParam(
            parent::getAssetUrl($bundle, $asset, $appendTimestamp),
        );
    }

    private function _addBuildIdParam($url): string
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        if ($generalConfig->buildId) {
            return UrlHelper::urlWithParams($url, [
                'buildId' => $generalConfig->buildId,
            ]);
        }
        return $url;
    }
}
