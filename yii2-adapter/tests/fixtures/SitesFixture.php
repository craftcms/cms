<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\fixtures;

use craft\records\Site;
use craft\test\ActiveFixture;
use CraftCms\Cms\Support\Facades\Sites;
use Override;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class SitesFixture extends ActiveFixture
{
    #[Override]
    public $modelClass = Site::class;

    #[Override]
    public $dataFile = __DIR__ . '/data/sites.php';

    public function load(): void
    {
        parent::load();
        Sites::refreshSites();
    }

    public function unload(): void
    {
        parent::unload();
        Sites::refreshSites();
    }
}
