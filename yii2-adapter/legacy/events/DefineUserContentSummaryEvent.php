<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\events;

use craft\base\Event;

/**
 * DefineUserContentSummaryEvent class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 * @deprecated 6.0.0 use {@see \CraftCms\Cms\User\Events\UserContentSummaryResolving} instead.
 */
class DefineUserContentSummaryEvent extends Event
{
    /**
     * @var int|int[] The user ID(s) associated with the event
     */
    public int|array $userId;

    /**
     * @var string[] Summary of content that is owned by the user(s)
     */
    public array $contentSummary = [];
}
