<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility\Utilities;

use CraftCms\Cms\Health\Contracts\HealthCheckInterface;
use CraftCms\Cms\Health\Enums\HealthCheckStatus;
use CraftCms\Cms\Health\HealthChecks;
use CraftCms\Cms\Health\HealthCheckSchedule;
use CraftCms\Cms\Health\HealthCheckTypes;
use CraftCms\Cms\Notification\Settings as NotificationSettings;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Markdown;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Utility\Utility;
use DateTimeInterface;
use Override;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * Lists the health checks with their latest results, and runs them on demand.
 *
 * @since 6.0.0
 */
class Health extends Utility
{
    #[Override]
    public static function displayName(): string
    {
        return t('Health');
    }

    #[Override]
    public static function id(): string
    {
        return 'health';
    }

    #[Override]
    public static function icon(): string
    {
        return 'heart-pulse';
    }

    #[Override]
    public static function badgeCount(): int
    {
        $handles = app(HealthCheckTypes::class)->typesByHandle()->keys()->all();

        return app(HealthChecks::class)->results()
            ->only($handles)
            ->where('status', HealthCheckStatus::Failed->value)
            ->count();
    }

    /**
     * Returns the notification a check sends when it fails, along with the URL where administrators edit it.
     *
     * @param  class-string<HealthCheckInterface>  $check
     * @return array{label: string, enabled: bool, editUrl: string|null}|null
     */
    private static function notificationData(string $check, bool $editable): ?array
    {
        $type = $check::notificationType();

        if ($type === null) {
            return null;
        }

        return [
            'label' => $type::label(),
            'enabled' => app(NotificationSettings::class)->isEnabled($type),
            'editUrl' => $editable ? route('craft.cp.settings.notifications.edit', ['typeHandle' => $type::handle()]) : null,
        ];
    }

    /**
     * Returns each check with its latest result, for the utility’s list.
     *
     * `status` is `pending` for a check that hasn’t run yet.
     *
     * @return list<array{handle: string, label: string, status: string, statusLabel: string, messageHtml: string, dateChecked: string|null, nextCheck: string, actions: list<array<string, mixed>>, notification: array{label: string, enabled: bool, editUrl: string|null}|null}>
     */
    public static function checks(): array
    {
        $results = app(HealthChecks::class)->results();
        // The notification settings screens are only accessible to administrators
        $canEditNotifications = (bool) currentUser()?->isAdmin();

        return app(HealthCheckTypes::class)->types()->map(function (string $check) use ($results, $canEditNotifications): array {
            /** @var class-string<HealthCheckInterface> $check */
            $result = $results->get($check::handle());
            $status = HealthCheckStatus::tryFrom((string) ($result->status ?? ''));
            $dateChecked = $result !== null ? DateTimeHelper::toDateTime($result->dateChecked) : false;

            return [
                'handle' => $check::handle(),
                'label' => $check::label(),
                'status' => $status->value ?? 'pending',
                'statusLabel' => $status?->label() ?? t('Not checked yet'),
                'messageHtml' => Markdown::parse(Html::encode($result->message ?? $check::description() ?? '')),
                'dateChecked' => $dateChecked instanceof DateTimeInterface ? $dateChecked->format(DATE_ATOM) : null,
                'nextCheck' => HealthCheckSchedule::nextRun($check)->format(DATE_ATOM),
                'actions' => $result?->actions ? Json::decode($result->actions) : [],
                'notification' => self::notificationData($check, $canEditNotifications),
            ];
        })->values()->all();
    }

    /**
     * Returns a one-line summary of the checks’ latest results, such as “1 of 2 health checks failed.”
     */
    public static function summary(): string
    {
        $handles = app(HealthCheckTypes::class)->typesByHandle()->keys()->all();
        $statuses = app(HealthChecks::class)->results()->only($handles)->pluck('status');
        $total = count($handles);
        $failed = $statuses->filter(fn (string $status): bool => $status === HealthCheckStatus::Failed->value)->count();
        $unknown = $statuses->filter(fn (string $status): bool => $status === HealthCheckStatus::Unknown->value)->count();

        return match (true) {
            $total === 0 => t('No health checks are registered.'),
            $failed > 0 => t('{failed, number} of {total, number} health checks failed.', ['failed' => $failed, 'total' => $total]),
            $unknown > 0 => t('{count, number} {count, plural, =1{health check} other{health checks}} couldn’t run.', ['count' => $unknown]),
            $statuses->count() < $total => t('Some health checks haven’t run yet.'),
            default => t('{total, plural, =1{The health check} other{All # health checks}} passed.', ['total' => $total]),
        };
    }

    #[Override]
    public static function contentMaxWidth(): bool
    {
        return true;
    }

    #[Override]
    public static function toolbarHtml(): string
    {
        return Html::tag('HealthToolbar', attributes: [
            'action' => route('craft.cp.utilities.health.run'),
        ]);
    }

    #[Override]
    public static function contentHtml(): string
    {
        return Html::tag('HealthChecks', attributes: [
            ':checks' => self::checks(),
            'run-action' => route('craft.cp.utilities.health.run'),
        ]);
    }
}
