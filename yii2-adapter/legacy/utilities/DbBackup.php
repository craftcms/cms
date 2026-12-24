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
 * DbBackup represents a DbBackup dashboard widget.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 * @deprecated in 6.0.0. [[\CraftCms\Cms\Utility\Utilities\DbBackup]] should be used instead.
 */
class DbBackup extends Utility
{
    public static function displayName(): string
    {
        return \CraftCms\Cms\Utility\Utilities\DbBackup::displayName();
    }

    public static function id(): string
    {
        return \CraftCms\Cms\Utility\Utilities\DbBackup::id();
    }

    public static function icon(): ?string
    {
        return \CraftCms\Cms\Utility\Utilities\DbBackup::icon();
    }

    public static function ui(): ?Ui
    {
        return \CraftCms\Cms\Utility\Utilities\DbBackup::ui();
    }

    public static function form(): ?UtilityForm
    {
        return \CraftCms\Cms\Utility\Utilities\DbBackup::form();
    }

    public static function contentHtml(): string
    {
        return \CraftCms\Cms\Utility\Utilities\DbBackup::contentHtml();
    }
}
