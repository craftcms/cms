<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\fixtures;

use craft\test\fixtures\elements\AssetFixture as BaseAssetFixture;
use Override;

/**
 * Class AssetsFixture.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class AssetFixture extends BaseAssetFixture
{
    #[Override]
    public $dataFile = __DIR__ . '/data/assets.php';

    #[Override]
    public $depends = [VolumesFixture::class, VolumesFolderFixture::class];
}
