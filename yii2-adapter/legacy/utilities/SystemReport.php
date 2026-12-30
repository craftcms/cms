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
 * SystemReport represents a SystemReport dashboard widget.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 * @deprecated in 6.0.0. [[\CraftCms\Cms\Utility\Utilities\SystemReport]] should be used instead.
 */
class SystemReport extends Utility
{
    public static function displayName(): string
    {
        return \CraftCms\Cms\Utility\Utilities\SystemReport::displayName();
    }

    public static function id(): string
    {
        return \CraftCms\Cms\Utility\Utilities\SystemReport::id();
    }

    public static function icon(): ?string
    {
        return \CraftCms\Cms\Utility\Utilities\SystemReport::icon();
    }

    public static function ui(): ?Ui
    {
        return \CraftCms\Cms\Utility\Utilities\SystemReport::ui();
    }

    public static function contentHtml(): string
    {
        return \CraftCms\Cms\Utility\Utilities\SystemReport::contentHtml();
    }
}
