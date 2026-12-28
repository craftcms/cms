<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\fixtures;

use craft\test\fixtures\elements\EntryFixture as BaseEntryFixture;

/**
 * An entry in the NEM test section with a 2-level-nested Matrix entry.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class NemEntryFixture extends BaseEntryFixture
{
    public $dataFile = __DIR__ . '/data/nem-entries.php';

    public $depends = [NemFieldLayoutFixture::class, NemSectionFixture::class];
}
