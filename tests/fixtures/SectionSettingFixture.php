<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\fixtures;

use craft\records\Section_SiteSettings;
use craft\test\ActiveFixture;

/**
 * Class SectionSettingFixture
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class SectionSettingFixture extends ActiveFixture
{
    /**
     */
    public $dataFile = __DIR__ . '/data/section-settings.php';

    /**
     */
    public $modelClass = Section_SiteSettings::class;

    /**
     */
    public $depends = [SitesFixture::class];
}
