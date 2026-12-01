<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health;

use Carbon\CarbonInterval;
use CraftCms\Cms\Health\Contracts\HealthCheckInterface;
use DateInterval;
use Illuminate\Console\Scheduling\CallbackEvent;

/**
 * Base class for health checks.
 *
 * ```php
 * class QueueRunningCheck extends HealthCheck
 * {
 *     public static function handle(): string
 *     {
 *         return 'my-plugin:queueRunning';
 *     }
 *
 *     public static function label(): string
 *     {
 *         return t('The queue is running', category: 'my-plugin');
 *     }
 *
 *     public static function notificationType(): ?string
 *     {
 *         return QueueStoppedNotificationType::class;
 *     }
 *
 *     public static function schedule(CallbackEvent $event): CallbackEvent
 *     {
 *         return $event->hourly();
 *     }
 *
 *     public function run(): HealthCheckResult
 *     {
 *         return $this->queueIsRunning()
 *             ? HealthCheckResult::passed()
 *             : HealthCheckResult::failed(t('No jobs have run for an hour.', category: 'my-plugin'));
 *     }
 * }
 * ```
 *
 * Register checks with {@see HealthCheckTypes}.
 *
 * @since 6.0.0
 */
abstract class HealthCheck implements HealthCheckInterface
{
    public static function description(): ?string
    {
        return null;
    }

    public static function notificationType(): ?string
    {
        return null;
    }

    public static function remindAfter(): ?DateInterval
    {
        return CarbonInterval::days(7);
    }

    public static function schedule(CallbackEvent $event): CallbackEvent
    {
        return $event->daily();
    }
}
