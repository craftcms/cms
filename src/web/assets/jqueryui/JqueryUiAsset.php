<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\web\assets\jqueryui;

use craft\web\AssetBundle;
use yii\web\JqueryAsset;

/**
 * jQuery UI asset bundle.
 */
class JqueryUiAsset extends AssetBundle
{
    /**
     */
    public $sourcePath = __DIR__ . '/dist';

    /**
     */
    public $depends = [
        JqueryAsset::class,
    ];

    /**
     */
    public $js = [
        'jquery-ui.js',
    ];
}
