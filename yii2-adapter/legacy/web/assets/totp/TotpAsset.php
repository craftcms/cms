<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\web\assets\totp;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use Override;

/**
 * TOTP asset bundle
 * @deprecated in 6.0
 */
class TotpAsset extends AssetBundle
{
    #[Override]
    public $sourcePath = __DIR__ . '/dist';

    #[Override]
    public $depends = [
        CpAsset::class,
    ];

    #[Override]
    public $js = [
        'totp.js',
    ];
}
