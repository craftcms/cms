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
 * DeprecationErrors represents a DeprecationErrors dashboard widget.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 * @deprecated in 6.0.0. [[\CraftCms\Cms\Utility\Utilities\DeprecationErrors]] should be used instead.
 */
class DeprecationErrors extends Utility
{
    public static function displayName(): string
    {
        return \CraftCms\Cms\Utility\Utilities\DeprecationErrors::displayName();
    }

    public static function id(): string
    {
        return \CraftCms\Cms\Utility\Utilities\DeprecationErrors::id();
    }

    public static function icon(): ?string
    {
        return \CraftCms\Cms\Utility\Utilities\DeprecationErrors::icon();
    }

    public static function badgeCount(): int
    {
        return \CraftCms\Cms\Utility\Utilities\DeprecationErrors::badgeCount();
    }

    public static function ui(): ?Ui
    {
        return \CraftCms\Cms\Utility\Utilities\DeprecationErrors::ui();
    }

    public static function contentHtml(): string
    {
        return \CraftCms\Cms\Utility\Utilities\DeprecationErrors::contentHtml();
    }
}
