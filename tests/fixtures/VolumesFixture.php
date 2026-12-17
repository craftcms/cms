<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\fixtures;

use craft\records\Volume;
use craft\test\ActiveFixture;

/**
 * Class VolumesFixture.
 *
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class VolumesFixture extends ActiveFixture
{
    /**
     */
    public $modelClass = Volume::class;

    /**
     */
    public $dataFile = __DIR__ . '/data/volumes.php';

    /**
     */
    public $depends = [FieldLayoutFixture::class, FsFixture::class];
}
