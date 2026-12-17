<?php

declare(strict_types=1);

namespace CraftCms\Cms\SystemMessage\Export;

use CraftCms\Cms\Export\Sources\ModelExportSource;
use CraftCms\Cms\SystemMessage\Models\SystemMessage;
use Override;

use function CraftCms\Cms\t;

/**
 * Exports the system messages that have been customized, in the shape `SystemMessageImporter` reads.
 *
 * @since 6.0.0
 */
class SystemMessageExportSource extends ModelExportSource
{
    #[Override]
    public static function targetClass(): string
    {
        return SystemMessage::class;
    }

    #[Override]
    public static function displayName(): string
    {
        return t('System Messages');
    }

    #[Override]
    protected function defineColumns(): array
    {
        return self::attributeColumns([
            'key' => t('Key'),
            'language' => t('Language'),
            'subject' => t('Subject'),
            'body' => t('Body'),
        ]);
    }
}
