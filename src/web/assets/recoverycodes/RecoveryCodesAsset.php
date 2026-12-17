<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\web\assets\recoverycodes;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

/**
 * TOTP asset bundle
 */
class RecoveryCodesAsset extends AssetBundle
{
    /**
     */
    public $sourcePath = __DIR__ . '/dist';

    /**
     */
    public $depends = [
        CpAsset::class,
    ];

    /**
     */
    public $js = [
        'recoverycodes.js',
    ];
}
