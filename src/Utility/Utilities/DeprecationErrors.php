<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility\Utilities;

use CraftCms\Cms\Deprecator\Models\DeprecationError;
use CraftCms\Cms\Http\Controllers\Utilities\DeprecationErrorsController;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\Utility;
use Illuminate\Support\Facades\Date;
use Override;

use function CraftCms\Cms\t;

/**
 * Lists the deprecation warnings Craft has logged.
 *
 * @since 6.0.0
 */
class DeprecationErrors extends Utility
{
    #[Override]
    public static function displayName(): string
    {
        return t('Deprecation Warnings');
    }

    #[Override]
    public static function id(): string
    {
        return 'deprecation-errors';
    }

    #[Override]
    public static function icon(): string
    {
        return 'bug';
    }

    #[Override]
    public static function badgeCount(): int
    {
        return Deprecator::getTotalLogs();
    }

    #[Override]
    public static function toolbarHtml(): string
    {
        return Html::tag('DeprecationErrorsToolbar', attributes: [
            ':disabled' => Deprecator::getTotalLogs() === 0,
        ]);
    }

    #[Override]
    public static function ui(): Ui
    {
        return Ui::make([
            Table::make('deprecation-errors')
                ->columns([
                    ['key' => 'message', 'label' => t('Message'), 'wrap' => true],
                    ['key' => 'origin', 'label' => t('Origin'), 'wrap' => true],
                    ['key' => 'lastOccurrence', 'label' => t('Last Occurrence'), 'thin' => true],
                    ['key' => 'stackTrace', 'label' => t('Stack Trace'), 'thin' => true, 'headerSrOnly' => true],
                ])
                ->rows(array_map(fn (DeprecationError $log): array => [
                    'id' => $log->id,
                    'message' => ['html' => $log->jsonSerialize()['message']],
                    'origin' => ['html' => Html::tag('code', $log->getOriginHtml())],
                    'lastOccurrence' => ['date' => Date::parse($log->lastOccurrence)->toIso8601String()],
                    'stackTrace' => [
                        'label' => t('Stack Trace'),
                        'url' => action([DeprecationErrorsController::class, 'show'], ['logId' => $log->id]),
                        'slideout' => true,
                    ],
                    '_deleteUrl' => action([DeprecationErrorsController::class, 'destroy'], ['logId' => $log->id]),
                    '_deleteLabel' => t('Delete log'),
                ], Deprecator::getLogs()))
                ->deletable(confirmMessage: t('Are you sure you want to delete this deprecation warning?'))
                ->emptyMessage(t('No deprecation warnings to report!')),
        ]);
    }
}
