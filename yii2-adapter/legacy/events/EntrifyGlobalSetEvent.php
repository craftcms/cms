<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\events;

use craft\base\Event;
use craft\elements\GlobalSet;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Section\Data\Section;

/**
 * Entrify global set event class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 * @deprecated in 6.0.0
 */
class EntrifyGlobalSetEvent extends Event
{
    /**
     * @var GlobalSet The global set that was converted
     */
    public GlobalSet $globalSet;

    /**
     * @var Section The Single section the global set was converted to
     */
    public Section $section;

    /**
     * @var EntryType The entry type the global set’s entry was given
     */
    public EntryType $entryType;
}
