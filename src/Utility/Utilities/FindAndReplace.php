<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility\Utilities;

use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Utility\Utility;
use Override;

use function CraftCms\Cms\t;

/**
 * FindAndReplace represents a FindAndReplace dashboard widget.
 *
 * @since 6.0.0
 */
class FindAndReplace extends Utility
{
    #[Override]
    public static function displayName(): string
    {
        return t('Find and Replace');
    }

    #[Override]
    public static function id(): string
    {
        return 'find-replace';
    }

    #[Override]
    public static function icon(): string
    {
        return 'magnifying-glass-arrows-rotate';
    }

    #[Override]
    public static function contentHtml(): string
    {
        return Html::tag('FindReplace');
    }
}
