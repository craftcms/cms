<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility\Utilities;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\QueueController;
use CraftCms\Cms\Http\Controllers\Utilities\UtilitiesController;
use CraftCms\Cms\Queue\Enums\JobStatus;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Queue\Models\JobProgress as JobProgressModel;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Ui\Enums\Spacing;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\QueueTracker;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Nodes\TemplateContent;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\Utility;
use Override;

use function CraftCms\Cms\t;

/**
 * Queue manager is a utility used for managing jobs in the Queue.
 *
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 *
 * @since 6.0.0
 */
class QueueManager extends Utility
{
    private const int PER_PAGE = 50;

    #[Override]
    public static function displayName(): string
    {
        return t('Queue Manager');
    }

    #[Override]
    public static function id(): string
    {
        return 'queue-manager';
    }

    #[Override]
    public static function icon(): string
    {
        return 'play';
    }

    #[Override]
    public static function subpageTitle(): ?string
    {
        $job = self::getActiveJob(app(JobProgress::class));

        return $job ? t($job->description) : null;
    }

    #[Override]
    public static function toolbarHtml(): string
    {
        $progressService = app(JobProgress::class);

        if ($job = self::getActiveJob($progressService)) {
            // Only what the buttons read, so the toolbar's HTML changes only with the job's status.
            return Html::tag('QueueJobToolbar', attributes: [
                ':job' => [
                    'uid' => $job->uid,
                    'description' => t($job->description),
                    'status' => $job->status,
                ],
            ]);
        }

        return Html::tag('QueueManagerToolbar', attributes: [
            ':hasJobs' => $progressService->jobsQuery()->exists(),
        ]);
    }

    #[Override]
    public static function footerHtml(): string
    {
        return '';
    }

    #[Override]
    public static function ui(): Ui
    {
        $progressService = app(JobProgress::class);
        $tracker = QueueTracker::make('tracker', $progressService->hasReservedJobs(), $progressService->hasPendingJobs());
        $job = self::getActiveJob($progressService);

        return $job ? self::jobUi($tracker, $job) : self::indexUi($tracker, $progressService);
    }

    private static function indexUi(QueueTracker $tracker, JobProgress $progressService): Ui
    {
        $request = request();
        $pageParam = Cms::config()->routing->getPageTriggerParam();
        $jobs = $progressService->jobsQuery()->paginate(
            $request->integer('per_page', self::PER_PAGE),
            pageName: $pageParam,
            page: $request->integer($pageParam, 1),
        )->appends($request->except($pageParam));

        return Ui::make([
            $tracker,
            Table::make('jobs')
                ->columns([
                    ['key' => 'description', 'label' => t('Name'), 'wrap' => true],
                    ['key' => 'status', 'label' => t('Status'), 'thin' => true],
                    ['key' => 'progress', 'label' => t('Progress')],
                    ['key' => 'actions', 'label' => t('Actions'), 'thin' => true, 'headerSrOnly' => true],
                ])
                ->rows(array_map(fn (JobProgressModel $job): array => [
                    'id' => $job->uid,
                    'description' => [
                        'label' => t($job->description),
                        'url' => action([UtilitiesController::class, 'show'], ['id' => self::id(), 'extra' => $job->uid]),
                    ],
                    'status' => ['html' => self::statusBadge($job->status)],
                    'progress' => $job->progress > 0 ? self::progress($job) : '',
                    'actions' => ['actions' => self::jobActions($job)],
                ], $jobs->items()))
                ->perPage($jobs->perPage())
                ->pagination(Arr::only($jobs->toArray(), [
                    'total', 'per_page', 'current_page', 'last_page',
                    'next_page_url', 'prev_page_url', 'from', 'to',
                ]))
                ->emptyMessage(t('There are no jobs in the queue')),
        ]);
    }

    /** @return list<array{label: string, url: string, icon: string, variant?: string, confirm: string, context: string}> */
    private static function jobActions(JobProgressModel $job): array
    {
        $description = t($job->description);
        $actions = [];

        if ($job->status === JobStatus::Failed) {
            $actions[] = [
                'label' => t('Retry'),
                'url' => action([QueueController::class, 'retry'], ['id' => $job->uid]),
                'icon' => 'play',
                'context' => $description,
                'confirm' => t('Are you sure you want to restart the job “{description}”? Any progress could be lost.', ['description' => $description]),
            ];
        }

        if ($job->status !== JobStatus::Done) {
            $actions[] = [
                'label' => t('Release'),
                'url' => action([QueueController::class, 'cancel'], ['id' => $job->uid]),
                'icon' => 'remove',
                'variant' => 'danger-plain',
                'context' => $description,
                'confirm' => t('Are you sure you want to release the job “{description}”?', ['description' => $description]),
            ];
        }

        return $actions;
    }

    private static function jobUi(QueueTracker $tracker, JobProgressModel $job): Ui
    {
        $hidden = ['delay', 'description', 'progressLabel', 'job'];
        $rows = [];

        foreach ($job->toArray() as $name => $value) {
            if ($value === null || in_array($name, $hidden, true)) {
                continue;
            }

            $html = match ($name) {
                'status' => self::statusBadge($job->status),
                'progress' => Html::encode(self::progress($job)),
                'ttr' => Html::encode(t('{num, number} {num, plural, =1{second} other{seconds}}', ['num' => $value])),
                'class' => Html::tag('code', Html::encode($value)),
                default => is_string($value) ? Html::encode($value) : Html::tag('code', Html::encode(Json::encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))),
            };

            $rows[] = [
                'name' => self::attributeName($name),
                'value' => ['html' => $name === 'error' ? Html::tag('span', $html, ['class' => 'text-red-600']) : $html],
            ];
        }

        $json = Json::encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return Ui::make([
            $tracker,
            Table::make('job')
                ->columns([
                    ['key' => 'name', 'label' => t('Attribute'), 'thin' => true],
                    ['key' => 'value', 'label' => t('Value'), 'wrap' => true],
                ])
                ->rows($rows),
            Group::make('job-data', [
                TemplateContent::make('job-data-json', Html::tag('craft-pane', Html::tag('pre', Html::tag('code', Html::encode($json), ['class' => 'language-json'])), [
                    'variant' => 'code',
                    'aria-label' => t('Job Data'),
                ]))->trusted(),
            ])->label(t('Job Data')),
        ])->gap(Spacing::XLarge);
    }

    private static function statusBadge(JobStatus $status): string
    {
        $fill = match ($status) {
            JobStatus::Reserved, JobStatus::Done => 'success',
            JobStatus::Failed => 'danger',
            JobStatus::Delayed => 'warning',
            default => 'gray',
        };

        return Html::tag('craft-badge', Html::encode($status->label()), ['fill' => $fill]);
    }

    private static function progress(JobProgressModel $job): string
    {
        $label = $job->progressLabel ? t($job->progressLabel) : null;

        return "{$job->progress}%".($label ? " ($label)" : '');
    }

    private static function attributeName(string $name): string
    {
        return match ($name) {
            'uid' => t('UID'),
            'class' => t('Class'),
            'status' => t('Status'),
            'progress' => t('Progress'),
            'label' => t('Label'),
            'dateCompleted' => t('Completed'),
            'dateFailed' => t('Failed'),
            'dateCreated' => t('Created'),
            'dateUpdated' => t('Updated'),
            'ttr' => t('Time to reserve'),
            'error' => t('Error'),
            default => $name,
        };
    }

    private static function getActiveJob(JobProgress $progressService): ?JobProgressModel
    {
        $jobId = request()->route('extra');

        if ($jobId) {
            return $progressService->jobsQuery()
                ->where('uid', $jobId)
                ->first();
        }

        return null;
    }
}
