<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support;

use Composer\InstalledVersions;
use RuntimeException;

use function Illuminate\Filesystem\join_paths;

/**
 * @since 6.0.0
 */
class CmsAssets
{
    private const string PACKAGE = 'craftcms/cms-assets';

    private static ?string $packagePath = null;

    public static function packagePath(string $path = ''): string
    {
        // Craft CMS Canary builds replace the package and bundle the assets in their own cms-assets folder
        self::$packagePath ??= InstalledVersions::getInstallPath(self::PACKAGE)
            ?? (is_dir($bundledPath = dirname(__DIR__, 2).'/cms-assets') ? $bundledPath : null);

        if (self::$packagePath === null) {
            throw new RuntimeException(sprintf('Unable to locate the %s package.', self::PACKAGE));
        }

        return self::path(self::$packagePath, $path);
    }

    public static function resourcesPath(string $path = ''): string
    {
        return self::packagePath(self::path('resources', $path));
    }

    private static function path(string $basePath, string $path = ''): string
    {
        return $path === '' ? $basePath : File::normalizePath(join_paths($basePath, $path));
    }
}
