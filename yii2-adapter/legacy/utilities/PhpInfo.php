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
 * PhpInfo represents a PhpInfo dashboard widget.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 * @deprecated in 6.0.0. [[\CraftCms\Cms\Utility\Utilities\PhpInfo]] should be used instead.
 */
class PhpInfo extends Utility
{
    public static function displayName(): string
    {
        return \CraftCms\Cms\Utility\Utilities\PhpInfo::displayName();
    }

    public static function id(): string
    {
        return \CraftCms\Cms\Utility\Utilities\PhpInfo::id();
    }

    public static function isSelectable(): bool
    {
        return \CraftCms\Cms\Utility\Utilities\PhpInfo::isSelectable();
    }

    public static function icon(): ?string
    {
        return \CraftCms\Cms\Utility\Utilities\PhpInfo::icon();
    }

    public static function ui(): ?Ui
    {
        return \CraftCms\Cms\Utility\Utilities\PhpInfo::ui();
    }

    public static function contentHtml(): string
    {
        return \CraftCms\Cms\Utility\Utilities\PhpInfo::contentHtml();
    }
}
