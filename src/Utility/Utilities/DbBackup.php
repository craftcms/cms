<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility\Utilities;

use CraftCms\Cms\Http\Controllers\Utilities\DbBackupController;
use CraftCms\Cms\Ui\Controls\Checkbox;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\Utility;
use CraftCms\Cms\Utility\UtilityForm;
use Override;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class DbBackup extends Utility
{
    #[Override]
    public static function displayName(): string
    {
        return t('Database Backup');
    }

    #[Override]
    public static function id(): string
    {
        return 'db-backup';
    }

    #[Override]
    public static function icon(): string
    {
        return 'database';
    }

    #[Override]
    public static function ui(): Ui
    {
        return Ui::make([
            Field::make(null, Checkbox::make('downloadBackup')->label(t('Download backup'))->value(true)),
        ]);
    }

    #[Override]
    public static function form(): UtilityForm
    {
        return UtilityForm::make(action(DbBackupController::class), t('Backup'));
    }
}
