<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\events;

use craft\base\Event;
use craft\models\CategoryGroup;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Section\Data\Section;

/**
 * Entrify categories event class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 * @deprecated in 6.0.0
 */
class EntrifyCategoriesEvent extends Event
{
    /**
     * @var CategoryGroup The category group that was converted
     */
    public CategoryGroup $categoryGroup;

    /**
     * @var Section The section the categories were converted to
     */
    public Section $section;

    /**
     * @var EntryType The entry type the categories were given
     */
    public EntryType $entryType;

    /**
     * @var array[] The Categories fields that were converted to Entries fields, as `[$path, $config]` pairs
     * of each field’s project config path and its config before it was converted
     */
    public array $fields = [];
}
