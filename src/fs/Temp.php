<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\fs;

use Craft;

/**
 * Temp represents a temporary filesystem.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class Temp extends Local
{
    /**
     */
    public bool $hasUrls = false;

    /**
     */
    public static function displayName(): string
    {
        return 'Temp';
    }

    /**
     */
    public function __construct($config = [])
    {
        // Config normalization
        $config['path'] ??= Craft::$app->getPath()->getTempAssetUploadsPath();
        $config['name'] ??= Craft::t('app', 'Temporary Uploads');

        parent::__construct($config);
    }

    /**
     */
    public function getSettingsHtml(): ?string
    {
        return null;
    }
}
