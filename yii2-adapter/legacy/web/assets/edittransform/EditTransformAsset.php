<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\web\assets\edittransform;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use Override;

/**
 * Asset bundle for the Edit Transform page
 * @deprecated 6.0.0
 */
class EditTransformAsset extends AssetBundle
{
    #[Override]
    public $sourcePath = '@cmsAssets/resources/legacy/edittransform/dist';

    #[Override]
    public $depends = [
        CpAsset::class,
    ];

    #[Override]
    public $css = [
        'css/transforms.css',
    ];
}
