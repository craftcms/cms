<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\utilities;

use craft\base\Utility;

/**
 * Migrations represents a Migrations utility.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 * @deprecated in 6.0.0. [[\CraftCms\Cms\Utility\Utilities\Migrations]] should be used instead.
 */
class Migrations extends Utility
{
    /**
     * @inheritdoc
     */
    public static function displayName(): string
    {
        return \CraftCms\Cms\Utility\Utilities\Migrations::displayName();
    }

    /**
     * @inheritdoc
     */
    public static function id(): string
    {
        return \CraftCms\Cms\Utility\Utilities\Migrations::id();
    }

    /**
     * @inheritdoc
     */
    public static function icon(): ?string
    {
        return \CraftCms\Cms\Utility\Utilities\Migrations::icon();
    }

    /**
     * @inheritdoc
     */
    public static function badgeCount(): int
    {
        return \CraftCms\Cms\Utility\Utilities\Migrations::badgeCount();
    }

    /**
     * @inheritdoc
     */
    public static function ui(): ?\CraftCms\Cms\Ui\Ui
    {
        return \CraftCms\Cms\Utility\Utilities\Migrations::ui();
    }

    /**
     * @inheritdoc
     */
    public static function form(): ?\CraftCms\Cms\Utility\UtilityForm
    {
        return \CraftCms\Cms\Utility\Utilities\Migrations::form();
    }

    /**
     * @inheritdoc
     */
    public static function contentHtml(): string
    {
        return \CraftCms\Cms\Utility\Utilities\Migrations::contentHtml();
    }
}
