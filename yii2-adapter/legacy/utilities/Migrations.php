<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\utilities;

use craft\base\Utility;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\UtilityForm;

/**
 * Migrations represents a Migrations utility.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 * @deprecated in 6.0.0. [[\CraftCms\Cms\Utility\Utilities\Migrations]] should be used instead.
 */
class Migrations extends Utility
{
    public static function displayName(): string
    {
        return \CraftCms\Cms\Utility\Utilities\Migrations::displayName();
    }

    public static function id(): string
    {
        return \CraftCms\Cms\Utility\Utilities\Migrations::id();
    }

    public static function icon(): ?string
    {
        return \CraftCms\Cms\Utility\Utilities\Migrations::icon();
    }

    public static function badgeCount(): int
    {
        return \CraftCms\Cms\Utility\Utilities\Migrations::badgeCount();
    }

    public static function ui(): ?Ui
    {
        return \CraftCms\Cms\Utility\Utilities\Migrations::ui();
    }

    public static function form(): ?UtilityForm
    {
        return \CraftCms\Cms\Utility\Utilities\Migrations::form();
    }

    public static function contentHtml(): string
    {
        return \CraftCms\Cms\Utility\Utilities\Migrations::contentHtml();
    }
}
