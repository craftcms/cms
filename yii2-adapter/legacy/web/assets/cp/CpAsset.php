<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\web\assets\cp;

use craft\web\AssetBundle;
use craft\web\View;
use CraftCms\Cms\Cp\Cp;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\View\LegacyAssets\InternalAssetRegistry;
use CraftCms\Yii2Adapter\View\LegacyAssets\CraftJsAsset;

/**
 * Asset bundle for the control panel
 * @deprecated 6.0.0
 */
class CpAsset extends AssetBundle
{
    public function registerAssetFiles($view): void
    {
        $registry = app(InternalAssetRegistry::class);
        $registry->register(\CraftCms\Cms\View\LegacyAssets\CpAsset::class);
        $registry->register(CraftJsAsset::class);
        $registry->flush();

        // Control panel documents write the config themselves, from their layout.
        if (!request()->isCpRequest()) {
            $view->registerJs(
                sprintf('window.Craft = Object.assign(window.Craft || {}, %s);', Json::encode(Cp::config())),
                View::POS_HEAD,
                self::class,
            );
        }
    }
}
