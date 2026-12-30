<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\web\assets\graphiql;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use Override;

/**
 * GraphiQL asset bundle.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.3.0
 * @deprecated 6.0.0
 */
class GraphiqlAsset extends AssetBundle
{
    #[Override]
    public $sourcePath = __DIR__ . '/dist';

    #[Override]
    public $depends = [
        CpAsset::class,
    ];

    #[Override]
    public $js = [
        'graphiql.js',
    ];
}
