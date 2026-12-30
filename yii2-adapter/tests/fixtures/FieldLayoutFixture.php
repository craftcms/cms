<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\fixtures;

use craft\test\fixtures\FieldLayoutFixture as BaseFieldLayoutFixture;
use CraftCms\Cms\Support\Facades\Fields;
use Override;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class FieldLayoutFixture extends BaseFieldLayoutFixture
{
    #[Override]
    public $dataFile = __DIR__ . '/data/field-layout.php';

    #[Override]
    public $depends = [EntryTypeFixture::class, SectionsFixture::class];

    public function afterLoad(): void
    {
        Fields::refreshFields();
    }

    public function afterUnload(): void
    {
        Fields::refreshFields();
    }
}
