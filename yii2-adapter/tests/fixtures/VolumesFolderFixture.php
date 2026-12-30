<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\fixtures;

use craft\records\VolumeFolder;
use craft\test\ActiveFixture;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Yii2Adapter\Filesystem\LegacyFilesystems;
use Override;

/**
 * Class VolumeFolderFixture.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class VolumesFolderFixture extends ActiveFixture
{
    #[Override]
    public $modelClass = VolumeFolder::class;

    #[Override]
    public $dataFile = __DIR__ . '/data/volumefolder.php';

    #[Override]
    public $depends = [VolumesFixture::class];

    public function load(): void
    {
        parent::load();

        Volumes::reset();
        app(LegacyFilesystems::class)->syncDisks();
    }
}
