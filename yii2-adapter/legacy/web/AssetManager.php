<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

declare(strict_types=1);

namespace craft\web;

use Craft;
use craft\config\GeneralConfig;
use craft\errors\DbConnectException;
use craft\helpers\FileHelper;
use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\Url;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use yii\base\Event as YiiEvent;
use yii\db\Exception as DbException;
use yii\web\Response as YiiResponse;

use function CraftCms\Cms\craftAsset;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class AssetManager extends \yii\web\AssetManager
{
    /**
     * @var bool Whether asset source paths should be cached for subsequent requests.
     * @see hash()
     * @since 4.5.10
     */
    public bool $cacheSourcePaths = true;

    private const CACHE_TAG = 'assetmanager';

    /**
     * @var array<string,string> Source paths that haven’t been stored yet, indexed by hash
     * @see storeSourcePathLater()
     * @see storeSourcePaths()
     */
    private array $_sourcePaths = [];

    public function init(): void
    {
        $basePath = Aliases::get($this->basePath);
        parent::init();
        // Yii resolves basePath with realpath(), which is false until publish() creates the directory
        $this->basePath = $this->basePath ?: FileHelper::normalizePath($basePath);
    }

    public function publish($path, $options = []): array
    {
        FileHelper::createDirectory($this->basePath, $this->dirMode);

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
        if (FileHelper::normalizePath(Aliases::get($path)) === FileHelper::normalizePath(__DIR__ . '/assets/installer/dist')) {
            $assetPath = 'legacy/installer/dist';

            if ($filePath !== null) {
                $assetPath .= '/' . ltrim($filePath, '/');
            }

            return $this->_addBuildIdParam(craftAsset($assetPath));
        }

        if ($publish === true) {
            [, $url] = $this->publish($path);
        } else {
            $url = parent::getPublishedUrl($path);
        }

        if ($filePath !== null) {
            $url .= '/' . $filePath;

            // Should we append a timestamp?
            if ($this->appendTimestamp) {
                $fullPath = FileHelper::normalizePath(Aliases::get($path) . DIRECTORY_SEPARATOR . $filePath);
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
        $dir = is_file($path) ? dirname($path) : $path;
        $alias = Craft::alias($dir);

        if (is_callable($this->hashCallback)) {
            $hash = call_user_func($this->hashCallback, $path);
        } else {
            $hash = sprintf('%x', crc32($alias . '|' . FileHelper::lastModifiedTime($path) . '|' . $this->linkAssets));
        }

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

        // Legacy control panel templates are rendered while the response is being prepared, so wait for that to finish.
        // Anything that gets published even later is stored once the response has been sent.
        // (These are class-level handlers because actions can return their own response object.)
        $handler = function () use (&$handler): void {
            YiiEvent::off(YiiResponse::class, YiiResponse::EVENT_AFTER_PREPARE, $handler);
            YiiEvent::off(YiiResponse::class, YiiResponse::EVENT_AFTER_SEND, $handler);
            $this->storeSourcePaths();
        };
        YiiEvent::on(YiiResponse::class, YiiResponse::EVENT_AFTER_PREPARE, $handler);
        YiiEvent::on(YiiResponse::class, YiiResponse::EVENT_AFTER_SEND, $handler);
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
            // Read from the primary, as a replica could still have rows that were just deleted from it
            $storedPaths = DB::table(Table::RESOURCEPATHS)
                ->useWritePdo()
                // Hashes without any letters become integers when they’re used as array keys
                ->whereIn('hash', array_map(strval(...), array_keys($paths)))
                ->pluck('path', 'hash')
                ->all();
        } catch (DbException|DbConnectException|QueryException) {
            $storedPaths = [];
        }

        foreach ($paths as $hash => $path) {
            if (($storedPaths[$hash] ?? null) === $path) {
                continue;
            }

            try {
                DB::table(Table::RESOURCEPATHS)
                    ->upsert([
                        'hash' => (string)$hash,
                        'path' => $path,
                    ], ['hash']);
            } catch (DbException|DbConnectException|QueryException) {
                // Craft is either not installed or not updated to 3.0.3+ yet,
                // so cache the source path instead
                DependencyCache::put(
                    key: $this->getCacheKeyForPathHash((string)$hash),
                    value: $path,
                    dependency: new TagDependency(self::CACHE_TAG),
                );
            }
        }
    }

    /**
     * Get the cache key for a given asset hash
     *
     * @param string $hash
     * @return string
     */
    public function getCacheKeyForPathHash(string $hash): string
    {
        return implode(':', [self::CACHE_TAG, $hash]);
    }

    protected function publishDirectory($src, $options): array
    {
        [$dir, $url] = parent::publishDirectory($src, $options);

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
        $generalConfig = GeneralConfig::current();
        if ($generalConfig->buildId) {
            return Url::urlWithParams($url, ['buildId' => $generalConfig->buildId]);
        }

        return $url;
    }
}
