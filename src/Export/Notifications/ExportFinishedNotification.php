<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Notifications;

use CraftCms\Cms\Cp\Data\NotificationButtonData;
use CraftCms\Cms\Cp\Notifications\CpNotification;
use CraftCms\Cms\Export\Enums\ExportRunStatus;
use CraftCms\Cms\Export\ExportRuns;
use CraftCms\Cms\Export\Models\ExportRun;

use function CraftCms\Cms\t;

/**
 * Tells the person who started an export run that its file is ready to download, or that it failed.
 *
 * @since 6.0.0
 */
class ExportFinishedNotification extends CpNotification
{
    public function __construct(ExportRun $run)
    {
        if ($run->status === ExportRunStatus::Successful) {
            $url = ExportRuns::downloadUrl($run);

            parent::__construct(t('The “{name}” export is ready to download. It’s kept for {days, number} days.', [
                'name' => $run->name,
                'days' => ExportRuns::FILE_LIFETIME_DAYS,
            ]));

            $this
                ->kind('export-finished')
                ->title(t('Export ready'))
                ->icon('arrow-down-to-bracket')
                ->url($url)
                ->buttons([new NotificationButtonData(
                    label: t('Download {filename}', ['filename' => $run->filename]),
                    url: $url,
                    icon: 'download',
                )]);

            return;
        }

        parent::__construct(t('The “{name}” export failed. {error}', [
            'name' => $run->name,
            'error' => (string) $run->error,
        ]));

        $this
            ->kind('export-failed')
            ->title(t('Export failed'))
            ->url($run->planHandle !== null ? route('craft.cp.export.index') : null);
    }
}
