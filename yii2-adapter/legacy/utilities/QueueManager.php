<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\utilities;

use craft\base\Utility;
use CraftCms\Cms\Ui\Ui;

/**
 * Queue manager is a utility used for managing jobs in the Queue.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.4.0
 * @deprecated in 6.0.0. [[\CraftCms\Cms\Utility\Utilities\QueueManager]] should be used instead.
 */
class QueueManager extends Utility
{
    public static function displayName(): string
    {
        return \CraftCms\Cms\Utility\Utilities\QueueManager::displayName();
    }

    public static function id(): string
    {
        return \CraftCms\Cms\Utility\Utilities\QueueManager::id();
    }

    public static function icon(): ?string
    {
        return \CraftCms\Cms\Utility\Utilities\QueueManager::icon();
    }

    public static function toolbarHtml(): string
    {
        return \CraftCms\Cms\Utility\Utilities\QueueManager::toolbarHtml();
    }

    public static function footerHtml(): string
    {
        return \CraftCms\Cms\Utility\Utilities\QueueManager::footerHtml();
    }

    public static function ui(): ?Ui
    {
        return \CraftCms\Cms\Utility\Utilities\QueueManager::ui();
    }

    public static function contentHtml(): string
    {
        return \CraftCms\Cms\Utility\Utilities\QueueManager::contentHtml();
    }
}
