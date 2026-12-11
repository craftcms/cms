<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility\Utilities;

use CraftCms\Cms\Http\Controllers\Utilities\FindAndReplaceController;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\Utility;
use CraftCms\Cms\Utility\UtilityForm;
use Override;

use function CraftCms\Cms\t;

/**
 * Finds and replaces text across all content.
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
    public static function ui(): Ui
    {
        return Ui::make([
            Field::make(t('Find Text'), Text::make('find'))->required(),
            Field::make(t('Replace Text'), Text::make('replace'))->required(),
        ]);
    }

    #[Override]
    public static function form(): UtilityForm
    {
        return UtilityForm::make(
            action(FindAndReplaceController::class),
            t('Find and Replace'),
            resetOnSuccess: true,
        );
    }
}
