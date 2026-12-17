<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\fixtures;

use Craft;
use craft\records\Site;
use craft\test\ActiveFixture;

/**
 * Class SitesFixture
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class SitesFixture extends ActiveFixture
{
    /**
     */
    public $modelClass = Site::class;

    /**
     */
    public $dataFile = __DIR__ . '/data/sites.php';

    /**
     */
    public function load(): void
    {
        parent::load();
        Craft::$app->getSites()->refreshSites();
    }

    /**
     */
    public function unload(): void
    {
        parent::unload();
        Craft::$app->getSites()->refreshSites();
    }
}
