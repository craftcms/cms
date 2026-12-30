<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\events;

use craft\base\Event;
use CraftCms\Cms\Element\Contracts\ElementInterface;

/**
 * DefineFieldActionsEvent event class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.9.0
 * @deprecated 6.0.0 Use {@see \CraftCms\Cms\FieldLayout\Events\FieldLayoutComponentActionMenuItemsResolving} instead.
 */
class DefineFieldActionsEvent extends DefineMenuItemsEvent
{
    /**
     * @var ElementInterface|null $element The element the form is being rendered for
     */
    public ?ElementInterface $element = null;

    /**
     * @var bool $static Whether the form should be static (non-interactive)
     */
    public bool $static;
}
