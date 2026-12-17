<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\web\assets\plugins;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use craft\web\View;

/**
 * Asset bundle for the Plugins page
 */
class PluginsAsset extends AssetBundle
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
        'css/PluginManager.css',
    ];

    /**
     */
    public $js = [
        'PluginManager.js',
    ];

    /**
     */
    public function registerAssetFiles($view): void
    {
        parent::registerAssetFiles($view);

        if ($view instanceof View) {
            $view->registerTranslations('app', [
                '<a>Renew now</a> for another year of updates.',
                'A license key is required.',
                'Action',
                'Copy package name',
                'Copy plugin handle',
                'Documentation',
                'Install',
                'Missing',
                'Package Name',
                'Plugin Handle',
                'Plugin trials are not allowed on this domain.',
                'Status',
                'Switch',
                'This license is for the {name} edition.',
                'This license is tied to another Craft install. Visit {accountLink} to detach it, or <a href="{buyUrl}">buy a new license</a>',
                'This license isn’t allowed to run version {version}.',
                'Trial',
                'Your license key is invalid.',
            ]);
        }
    }
}
