<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\web\assets\deprecationerrors;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

/**
 * Asset bundle for the Deprecation Warnings utility
 */
class DeprecationErrorsAsset extends AssetBundle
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
    public $css = [
        'css/deprecator.css',
    ];

    /**
     */
    public $js = [
        'deprecator.js',
    ];
}
