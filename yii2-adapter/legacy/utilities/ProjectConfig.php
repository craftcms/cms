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
 * ProjectConfig represents a ProjectConfig utility.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.5.0
 * @deprecated in 6.0.0. [[\CraftCms\Cms\Utility\Utilities\ProjectConfig]] should be used instead.
 */
class ProjectConfig extends Utility
{
    public static function displayName(): string
    {
        return \CraftCms\Cms\Utility\Utilities\ProjectConfig::displayName();
    }

    public static function id(): string
    {
        return \CraftCms\Cms\Utility\Utilities\ProjectConfig::id();
    }

    public static function icon(): ?string
    {
        return \CraftCms\Cms\Utility\Utilities\ProjectConfig::icon();
    }

    public static function ui(): ?Ui
    {
        return \CraftCms\Cms\Utility\Utilities\ProjectConfig::ui();
    }

    public static function contentHtml(): string
    {
        return \CraftCms\Cms\Utility\Utilities\ProjectConfig::contentHtml();
    }
}
