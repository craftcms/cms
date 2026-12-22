<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\utilities;

use craft\base\Utility;

/**
 * Updates represents a Updates dashboard widget.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 * @deprecated in 6.0.0. [[\CraftCms\Cms\Utility\Utilities\Updates]] should be used instead.
 */
class Updates extends Utility
{
    public static function displayName(): string
    {
        return \CraftCms\Cms\Utility\Utilities\Updates::displayName();
    }

    public static function id(): string
    {
        return \CraftCms\Cms\Utility\Utilities\Updates::id();
    }

    public static function icon(): ?string
    {
        return \CraftCms\Cms\Utility\Utilities\Updates::icon();
    }

    public static function badgeCount(): int
    {
        return \CraftCms\Cms\Utility\Utilities\Updates::badgeCount();
    }

    public static function contentHtml(): string
    {
        return \CraftCms\Cms\Utility\Utilities\Updates::contentHtml();
    }
}
