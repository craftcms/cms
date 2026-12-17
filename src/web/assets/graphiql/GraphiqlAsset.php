<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\web\assets\graphiql;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use craft\web\View;

/**
 * GraphiQL asset bundle.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.3.0
 */
class GraphiqlAsset extends AssetBundle
{
    /** */
    public $depends = [
        CpAsset::class,
    ];

    /** */
    public $sourcePath = __DIR__ . '/dist';

    /** */
    public $js = [
        'graphiql.js',
    ];

    /** */
    public $css = [
        'css/graphiql.css',
    ];

    /**
     */
    public function registerAssetFiles($view): void
    {
        parent::registerAssetFiles($view);

        if ($view instanceof View) {
            $view->registerTranslations('app', [
                'Explore the GraphQL API',
                'Explorer',
                'History',
                'Prettify query',
                'Prettify',
                'Share query',
                'Share',
                'Toggle explorer',
                'Toggle history',
            ]);
        }
    }
}
